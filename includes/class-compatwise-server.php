<?php
/**
 * Facts about the PHP version this server runs: security support, end of life and what to move to.
 *
 * @package Compatwise
 */

defined( 'ABSPATH' ) || exit;

/**
 * Server PHP facts.
 */
class Compatwise_Server {

	/**
	 * Last day of security fixes for each PHP branch, from php.net/supported-versions.
	 */
	const EOL = array(
		'7.4' => '2022-11-28',
		'8.0' => '2023-11-26',
		'8.1' => '2025-12-31',
		'8.2' => '2026-12-31',
		'8.3' => '2027-12-31',
		'8.4' => '2028-12-31',
		'8.5' => '2029-12-31',
		'8.6' => '2030-12-31',
	);

	/**
	 * Newest release of each branch when this Compatwise version was built (php.net/releases).
	 * Patch releases carry bug and security fixes; updating within a branch does not change how code runs.
	 */
	const LATEST = array(
		'8.1' => array( '8.1.34', '2025-12-18' ),
		'8.2' => array( '8.2.36', '2026-11-19' ),
		'8.3' => array( '8.3.37', '2026-11-19' ),
		'8.4' => array( '8.4.28', '2026-11-19' ),
		'8.5' => array( '8.5.13', '2026-11-19' ),
		'8.6' => array( '8.6.0', '2026-11-19' ),
	);

	/**
	 * Major.minor of a version string.
	 *
	 * @param string $version Full version.
	 * @return string
	 */
	public static function branch( $version ) {
		$p = explode( '.', (string) $version );
		return ( isset( $p[0], $p[1] ) ? (int) $p[0] . '.' . (int) $p[1] : (string) $version );
	}

	/**
	 * Everything the overview shows about this server.
	 *
	 * @param bool $live Allow a fresh lookup; otherwise only a cached answer is used.
	 * @return array
	 */
	public static function info( $live = false ) {
		$php    = PHP_VERSION;
		$branch = self::branch( $php );
		$eol    = isset( self::EOL[ $branch ] ) ? self::EOL[ $branch ] : '';
		$days   = $eol ? (int) floor( ( strtotime( $eol . ' 23:59:59 UTC' ) - time() ) / DAY_IN_SECONDS ) : null;

		$versions = array();
		foreach ( Compatwise_Scanner::php_versions() as $v ) {
			$versions[ $v ] = isset( self::EOL[ $v ] ) ? self::date( self::EOL[ $v ] ) : '';
		}

		// The next version up that still gets security fixes, as the safe target to plan for.
		$recommended = '';
		foreach ( array_keys( $versions ) as $v ) {
			if ( version_compare( $v, $branch, '>' ) && isset( self::EOL[ $v ] ) && strtotime( self::EOL[ $v ] ) > time() ) {
				$recommended = $v;
				break;
			}
		}

		$latest = '';
		if ( isset( self::LATEST[ $branch ] ) && version_compare( self::clean( $php ), self::LATEST[ $branch ][0], '<' ) ) {
			$latest = self::LATEST[ $branch ][0];
		}

		return array(
			'php'         => $php,
			'latest'      => $latest,
			'branch'      => $branch,
			'eol'         => $eol ? self::date( $eol ) : '',
			'eolDays'     => $days,
			'secure'      => self::secure( $live ),
			'recommended' => $recommended,
			'versions'    => $versions,
		);
	}

	/**
	 * Whether this exact PHP release has all security fixes, as WordPress itself reports it
	 * (the same WordPress.org check behind the "PHP update required" Dashboard notice).
	 *
	 * @param bool $live Allow a fresh lookup.
	 * @return bool|null Null when WordPress could not tell.
	 */
	private static function secure( $live ) {
		if ( ! Compatwise_Store::wporg_ok() ) {
			return null;
		}
		// Cached here too, so a slow or failed lookup is not repeated on every report request.
		$cached = get_transient( 'compatwise_php_secure' );
		if ( is_array( $cached ) && isset( $cached['php'] ) && PHP_VERSION === $cached['php'] ) {
			return $cached['secure'];
		}
		if ( ! $live ) {
			return null;
		}
		$secure = self::lookup();
		set_transient(
			'compatwise_php_secure',
			array(
				'php'    => PHP_VERSION,
				'secure' => $secure,
			),
			null === $secure ? HOUR_IN_SECONDS : 12 * HOUR_IN_SECONDS
		);
		return $secure;
	}

	/**
	 * Ask WordPress about this PHP release.
	 *
	 * @return bool|null
	 */
	private static function lookup() {
		if ( ! function_exists( 'wp_check_php_version' ) && is_readable( ABSPATH . 'wp-admin/includes/misc.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/misc.php';
		}
		if ( ! function_exists( 'wp_check_php_version' ) ) {
			return null;
		}
		$r = wp_check_php_version();
		return ( is_array( $r ) && isset( $r['is_secure'] ) ) ? (bool) $r['is_secure'] : null;
	}

	/**
	 * Version without a build suffix such as -1ubuntu or +deb.
	 *
	 * @param string $version Version.
	 * @return string
	 */
	private static function clean( $version ) {
		return preg_match( '/^\d+\.\d+\.\d+/', (string) $version, $m ) ? $m[0] : (string) $version;
	}

	/**
	 * Date in the site's format.
	 *
	 * @param string $ymd Y-m-d.
	 * @return string
	 */
	private static function date( $ymd ) {
		return wp_date( get_option( 'date_format' ), strtotime( $ymd . ' 12:00:00 UTC' ) );
	}
}
