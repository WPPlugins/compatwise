<?php
/**
 * Lists the plugins and themes that can be scanned.
 *
 * @package Compatwise
 */

defined( 'ABSPATH' ) || exit;

/**
 * Installed plugins and themes as scan targets.
 */
class Compatwise_Targets {

	/**
	 * All targets: installed plugins first, then installed themes.
	 *
	 * @return array[] Each: id, type, slug, name, version, dir, requires_php, active.
	 */
	public static function all() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$out    = array();
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$updates = get_site_transient( 'update_plugins' );
		$known   = array();
		if ( is_object( $updates ) ) {
			foreach ( array( 'response', 'no_update' ) as $list ) {
				if ( ! empty( $updates->$list ) && is_array( $updates->$list ) ) {
					foreach ( $updates->$list as $file => $item ) {
						if ( is_object( $item ) && ! empty( $item->slug ) ) {
							$known[ $file ] = sanitize_key( $item->slug );
						}
					}
				}
			}
		}
		foreach ( get_plugins() as $file => $data ) {
			$slug = self::plugin_slug( $file );
			$dir  = ( false === strpos( $file, '/' ) ) ? WP_PLUGIN_DIR . '/' . $file : WP_PLUGIN_DIR . '/' . dirname( $file );
			$out[ 'plugin:' . $slug ] = array(
				'id'           => 'plugin:' . $slug,
				'type'         => 'plugin',
				'slug'         => $slug,
				// WordPress.org's own slug when core's update check knows it (Hello Dolly is hello.php but hello-dolly there).
				'wporg'        => isset( $known[ $file ] ) ? $known[ $file ] : $slug,
				'file'         => $file,
				'name'         => wp_strip_all_tags( $data['Name'] ),
				'version'      => (string) $data['Version'],
				'dir'          => $dir,
				'requires_php' => isset( $data['RequiresPHP'] ) ? (string) $data['RequiresPHP'] : '',
				'requires_wp'  => isset( $data['RequiresWP'] ) ? (string) $data['RequiresWP'] : '',
				'active'       => in_array( $file, $active, true ),
				'self'         => plugin_basename( COMPATWISE_FILE ) === $file,
			);
		}
		$current = get_stylesheet();
		$parent  = get_template();
		foreach ( wp_get_themes() as $stylesheet => $theme ) {
			$out[ 'theme:' . $stylesheet ] = array(
				'id'           => 'theme:' . $stylesheet,
				'type'         => 'theme',
				'slug'         => $stylesheet,
				'wporg'        => $stylesheet,
				'file'         => '',
				'name'         => wp_strip_all_tags( $theme->get( 'Name' ) ),
				'version'      => (string) $theme->get( 'Version' ),
				'dir'          => $theme->get_stylesheet_directory(),
				'requires_php' => (string) $theme->get( 'RequiresPHP' ),
				'requires_wp'  => (string) $theme->get( 'RequiresWP' ),
				'active'       => ( $stylesheet === $current || $stylesheet === $parent ),
				'self'         => false,
			);
		}
		return $out;
	}

	/**
	 * One target by id.
	 *
	 * @param string $id Target id.
	 * @return array|null
	 */
	public static function get( $id ) {
		$all = self::all();
		return isset( $all[ $id ] ) ? $all[ $id ] : null;
	}

	/**
	 * Folder name of a plugin, or the file name without .php for single-file plugins.
	 *
	 * @param string $file Plugin basename.
	 * @return string
	 */
	public static function plugin_slug( $file ) {
		return ( false === strpos( $file, '/' ) ) ? basename( $file, '.php' ) : dirname( $file );
	}
}
