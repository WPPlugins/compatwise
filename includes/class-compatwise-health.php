<?php
/**
 * Plugin health from the public WordPress.org plugin directory.
 *
 * The only outgoing request in Compatwise: plugins_api() from WordPress core,
 * which asks api.wordpress.org about each installed plugin by its slug.
 *
 * @package Compatwise
 */

defined( 'ABSPATH' ) || exit;

/**
 * Closed, abandoned, untested and too-new plugins.
 */
class Compatwise_Health {

	/**
	 * A plugin not updated for this many days counts as abandoned.
	 */
	const ABANDONED_DAYS = 730;

	/**
	 * Cached WordPress.org answers are reused for this long.
	 */
	const CACHE = 12 * HOUR_IN_SECONDS;

	/**
	 * Check one installed plugin.
	 *
	 * @param array $target Target from Compatwise_Targets.
	 * @param bool  $fresh  Ignore the cache.
	 * @return array Health record.
	 */
	public static function check( $target, $fresh = false ) {
		$slug   = isset( $target['wporg'] ) ? $target['wporg'] : $target['slug'];
		$record = array(
			'slug'         => $slug,
			'checked'      => time(),
			'source'       => 'unknown',
			'closed'       => false,
			'closed_date'  => '',
			'last_updated' => '',
			'days'         => null,
			'tested'       => '',
			'requires_php' => $target['requires_php'],
			'latest'       => '',
			'flags'        => array(),
		);

		$info = self::info( $slug, $fresh );

		if ( is_array( $info ) && ! empty( $info['closed'] ) ) {
			$record['source']      = 'wporg';
			$record['closed']      = true;
			$record['closed_date'] = isset( $info['closed_date'] ) ? (string) $info['closed_date'] : '';
			$record['flags'][]     = 'closed';
		} elseif ( is_array( $info ) && ! empty( $info['found'] ) ) {
			$record['source']       = 'wporg';
			$record['last_updated'] = (string) $info['last_updated'];
			$record['tested']       = (string) $info['tested'];
			$record['latest']       = (string) $info['version'];
			if ( ! $record['requires_php'] && ! empty( $info['requires_php'] ) ) {
				$record['requires_php'] = (string) $info['requires_php'];
			}
			$ts = $record['last_updated'] ? strtotime( $record['last_updated'] ) : false;
			if ( $ts ) {
				$record['days'] = (int) floor( ( time() - $ts ) / DAY_IN_SECONDS );
				if ( $record['days'] >= self::ABANDONED_DAYS ) {
					$record['flags'][] = 'abandoned';
				}
			}
			// Same rule as the WordPress.org directory: a warning once a plugin misses 3 major releases.
			if ( $record['tested'] && self::majors_behind( $record['tested'], get_bloginfo( 'version' ) ) >= 3 ) {
				$record['flags'][] = 'untested';
			}
			if ( $record['latest'] && $target['version'] && version_compare( $target['version'], $record['latest'], '<' ) ) {
				$record['flags'][] = 'outdated';
			}
		} elseif ( is_array( $info ) && empty( $info['found'] ) ) {
			$record['source'] = 'elsewhere';
		}

		if ( $record['requires_php'] && version_compare( PHP_VERSION, $record['requires_php'], '<' ) ) {
			$record['flags'][] = 'php-too-old';
		}
		return $record;
	}

	/**
	 * WordPress.org facts about a slug, cached.
	 *
	 * @param string $slug  Plugin slug.
	 * @param bool   $fresh Skip the cache.
	 * @return array|null Null when WordPress.org could not be reached.
	 */
	public static function info( $slug, $fresh = false ) {
		$key = 'compatwise_wporg_' . md5( $slug );
		if ( ! $fresh ) {
			$cached = get_transient( $key );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}
		if ( ! function_exists( 'plugins_api' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
		}
		$res = plugins_api(
			'plugin_information',
			array(
				'slug'   => $slug,
				'fields' => array(
					'sections'     => false,
					'description'  => false,
					'screenshots'  => false,
					'tags'         => false,
					'banners'      => false,
					'icons'        => false,
					'reviews'      => false,
					'contributors' => false,
					'versions'     => false,
					'donate_link'  => false,
					'ratings'      => false,
				),
			)
		);
		if ( is_wp_error( $res ) ) {
			$msg = strtolower( $res->get_error_message() );
			if ( false !== strpos( $msg, 'closed' ) ) {
				$data = array(
					'found'  => false,
					'closed' => true,
				);
				$err  = $res->get_error_data();
				if ( is_object( $err ) && isset( $err->closed_date ) ) {
					$data['closed_date'] = (string) $err->closed_date;
				}
			} elseif ( false !== strpos( $msg, 'not found' ) ) {
				$data = array(
					'found'  => false,
					'closed' => false,
				);
			} else {
				return null; // Network or API trouble: do not cache, try again later.
			}
		} else {
			$res  = (object) $res;
			$data = array(
				'found'        => true,
				'closed'       => false,
				'version'      => isset( $res->version ) ? (string) $res->version : '',
				'tested'       => isset( $res->tested ) ? (string) $res->tested : '',
				'requires_php' => isset( $res->requires_php ) ? (string) $res->requires_php : '',
				'last_updated' => isset( $res->last_updated ) ? (string) $res->last_updated : '',
			);
		}
		set_transient( $key, $data, self::CACHE );
		return $data;
	}

	/**
	 * How many major WordPress releases (6.9, 7.0, 7.1 ...) one version is behind another.
	 *
	 * @param string $tested  Tested up to.
	 * @param string $current Current WordPress.
	 * @return int
	 */
	public static function majors_behind( $tested, $current ) {
		$n = static function ( $v ) {
			$p = array_map( 'intval', explode( '.', (string) $v ) + array( 0, 0 ) );
			return $p[0] * 10 + $p[1];
		};
		return max( 0, $n( $current ) - $n( $tested ) );
	}
}
