<?php
/**
 * Storage for scan results, health results and settings.
 *
 * @package Compatwise
 */

defined( 'ABSPATH' ) || exit;

/**
 * Small wrapper around options so every key lives in one place.
 */
class Compatwise_Store {

	const RESULTS  = 'compatwise_results';
	const HEALTH   = 'compatwise_health';
	const SETTINGS = 'compatwise_settings';
	const RUNTIME  = 'compatwise_runtime';
	const JOB      = 'compatwise_job_';

	/**
	 * Most findings kept per plugin or theme, so the option never grows without bound.
	 */
	const MAX_FINDINGS = 300;

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function default_settings() {
		return array(
			'target_php' => Compatwise_Scanner::NEWEST_PHP,
			'runtime'    => false,
			'runtime_started' => 0,
			// Asking WordPress.org needs the user's yes first: null = not asked yet.
			'wporg'      => null,
		);
	}

	/**
	 * Current settings merged with defaults.
	 *
	 * @return array
	 */
	public static function settings() {
		$saved = get_option( self::SETTINGS, array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), self::default_settings() );
	}

	/**
	 * Whether the user agreed to ask WordPress.org about plugin status and the PHP version.
	 *
	 * @return bool
	 */
	public static function wporg_ok() {
		return true === self::settings()['wporg'];
	}

	/**
	 * Save settings after validation.
	 *
	 * @param array $input Raw input.
	 * @return array Saved settings.
	 */
	public static function save_settings( $input ) {
		$current = self::settings();
		if ( isset( $input['target_php'] ) && in_array( (string) $input['target_php'], Compatwise_Scanner::php_versions(), true ) ) {
			$current['target_php'] = (string) $input['target_php'];
		}
		if ( isset( $input['wporg'] ) ) {
			$current['wporg'] = (bool) $input['wporg'];
		}
		if ( isset( $input['runtime'] ) ) {
			$on = (bool) $input['runtime'];
			if ( $on && empty( $current['runtime'] ) ) {
				$current['runtime_started'] = time();
			}
			$current['runtime'] = $on;
		}
		update_option( self::SETTINGS, $current, false );
		return $current;
	}

	/**
	 * All stored scan results keyed by target id.
	 *
	 * @return array
	 */
	public static function results() {
		$r = get_option( self::RESULTS, array() );
		return is_array( $r ) ? $r : array();
	}

	/**
	 * Store the result of one target.
	 *
	 * @param string $id     Target id.
	 * @param array  $result Result.
	 */
	public static function put_result( $id, $result ) {
		$all        = self::results();
		$all[ $id ] = $result;
		update_option( self::RESULTS, $all, false );
	}

	/**
	 * All stored health records keyed by plugin slug.
	 *
	 * @return array
	 */
	public static function health() {
		$h = get_option( self::HEALTH, array() );
		return is_array( $h ) ? $h : array();
	}

	/**
	 * Store health records.
	 *
	 * @param array $records Records keyed by slug.
	 */
	public static function put_health( $records ) {
		update_option( self::HEALTH, $records, false );
	}

	/**
	 * Remove everything the plugin stored.
	 */
	public static function delete_all() {
		foreach ( array( self::RESULTS, self::HEALTH, self::SETTINGS, self::RUNTIME, 'compatwise_dismissed' ) as $key ) {
			delete_option( $key );
		}
	}
}
