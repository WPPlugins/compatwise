<?php
/**
 * Optional recorder of real PHP deprecation notices raised on this site.
 *
 * Off by default. When switched on it only listens for E_DEPRECATED and
 * E_USER_DEPRECATED, never changes how errors are shown or logged, and stops
 * by itself after seven days.
 *
 * @package Compatwise
 */

defined( 'ABSPATH' ) || exit;

/**
 * Deprecation recorder.
 */
class Compatwise_Runtime {

	const DAYS        = 7;
	const MAX_ENTRIES = 200;

	/**
	 * Previous error handler, called after ours so nothing changes for other tools.
	 *
	 * @var callable|null
	 */
	private static $previous = null;

	/**
	 * Entries collected during this request, keyed by hash.
	 *
	 * @var array
	 */
	private static $new = array();

	/**
	 * Hashes already stored, so each notice is written once.
	 *
	 * @var array|null
	 */
	private static $known = null;

	/**
	 * Start listening when the recorder is on.
	 */
	public static function init() {
		$s = Compatwise_Store::settings();
		if ( empty( $s['runtime'] ) ) {
			return;
		}
		if ( ! empty( $s['runtime_started'] ) && time() - (int) $s['runtime_started'] > self::DAYS * DAY_IN_SECONDS ) {
			$s['runtime'] = false;
			update_option( Compatwise_Store::SETTINGS, $s, false );
			return;
		}
		self::$previous = set_error_handler( array( __CLASS__, 'handle' ), E_DEPRECATED | E_USER_DEPRECATED ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- opt-in recorder, always passes the notice on.
		add_action( 'shutdown', array( __CLASS__, 'flush' ) );
	}

	/**
	 * Error handler.
	 *
	 * @param int    $errno   Level.
	 * @param string $errstr  Message.
	 * @param string $errfile File.
	 * @param int    $errline Line.
	 * @return bool
	 */
	public static function handle( $errno, $errstr, $errfile = '', $errline = 0 ) {
		$hash = md5( $errfile . ':' . $errline . ':' . $errstr );
		if ( ! isset( self::$new[ $hash ] ) ) {
			if ( null === self::$known ) {
				$stored      = get_option( Compatwise_Store::RUNTIME, array() );
				self::$known = is_array( $stored ) ? $stored : array();
			}
			if ( isset( self::$known[ $hash ] ) ) {
				// Refresh a known notice at most once an hour, so busy sites do not write on every request.
				if ( time() - (int) self::$known[ $hash ]['last'] > HOUR_IN_SECONDS ) {
					self::$known[ $hash ]['count'] = (int) self::$known[ $hash ]['count'] + 1;
					self::$known[ $hash ]['last']  = time();
					self::$new[ $hash ]            = 'bump';
				} else {
					self::$new[ $hash ] = 'skip';
				}
			} elseif ( count( self::$known ) + count( self::$new ) < self::MAX_ENTRIES ) {
				$owner = self::owner( $errfile );
				if ( null === $owner ) {
					$owner = self::owner_from_trace();
				}
				self::$new[ $hash ] = null === $owner ? 'skip' : array(
					'target'  => $owner['id'],
					'file'    => $owner['rel'],
					'line'    => (int) $errline,
					'message' => wp_strip_all_tags( (string) $errstr ),
					'php'     => PHP_VERSION,
					'count'   => 1,
					'first'   => time(),
					'last'    => time(),
				);
			}
		}
		if ( self::$previous ) {
			return (bool) call_user_func( self::$previous, $errno, $errstr, $errfile, $errline );
		}
		return false; // Let PHP handle it as usual.
	}

	/**
	 * Plugin or theme that owns a file.
	 *
	 * @param string $file Absolute path.
	 * @return array|null id and rel.
	 */
	public static function owner( $file ) {
		$file = wp_normalize_path( (string) $file );
		$self = wp_normalize_path( COMPATWISE_DIR );
		if ( '' === $file || 0 === strpos( $file, $self ) ) {
			return null;
		}
		$roots = array(
			'plugin' => wp_normalize_path( WP_PLUGIN_DIR ) . '/',
			'theme'  => wp_normalize_path( get_theme_root() ) . '/',
		);
		foreach ( $roots as $type => $root ) {
			if ( 0 === strpos( $file, $root ) ) {
				$rest  = substr( $file, strlen( $root ) );
				$parts = explode( '/', $rest, 2 );
				$slug  = isset( $parts[1] ) ? $parts[0] : basename( $parts[0], '.php' );
				return array(
					'id'  => $type . ':' . $slug,
					'rel' => isset( $parts[1] ) ? $parts[1] : $parts[0],
				);
			}
		}
		return null;
	}

	/**
	 * When core raises the notice, find the plugin or theme that called it.
	 *
	 * @return array|null
	 */
	private static function owner_from_trace() {
		$trace = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 15 ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- finds the calling plugin for an opt-in recorder.
		foreach ( $trace as $frame ) {
			if ( ! empty( $frame['file'] ) ) {
				$owner = self::owner( $frame['file'] );
				if ( $owner ) {
					$owner['rel'] .= ':' . ( isset( $frame['line'] ) ? (int) $frame['line'] : 0 );
					return $owner;
				}
			}
		}
		return null;
	}

	/**
	 * Save new entries once per request.
	 */
	public static function flush() {
		$changed = false;
		$stored  = null === self::$known ? get_option( Compatwise_Store::RUNTIME, array() ) : self::$known;
		$stored  = is_array( $stored ) ? $stored : array();
		foreach ( self::$new as $hash => $entry ) {
			if ( is_array( $entry ) ) {
				$stored[ $hash ] = $entry;
				$changed         = true;
			} elseif ( 'bump' === $entry ) {
				$changed = true;
			}
		}
		if ( $changed ) {
			update_option( Compatwise_Store::RUNTIME, array_slice( $stored, -self::MAX_ENTRIES, null, true ), false );
		}
	}

	/**
	 * Stored entries grouped by target id.
	 *
	 * @return array
	 */
	public static function by_target() {
		$stored = get_option( Compatwise_Store::RUNTIME, array() );
		$out    = array();
		foreach ( is_array( $stored ) ? $stored : array() as $entry ) {
			$out[ $entry['target'] ][] = $entry;
		}
		return $out;
	}
}
