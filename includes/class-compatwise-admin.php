<?php
/**
 * Admin screens: Overview, one plugin's details, and Settings.
 *
 * @package Compatwise
 */

defined( 'ABSPATH' ) || exit;

/**
 * Menu, pages, assets, export and the Plugins screen links.
 */
class Compatwise_Admin {

	const SLUG          = 'compatwise';
	const SETTINGS_SLUG = 'compatwise-settings';

	/**
	 * Hook in.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_icon' ) );
		add_action( is_multisite() ? 'network_admin_menu' : 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_compatwise_export', array( __CLASS__, 'export' ) );
		add_filter( ( is_multisite() ? 'network_admin_' : '' ) . 'plugin_action_links_' . plugin_basename( COMPATWISE_FILE ), array( __CLASS__, 'action_links' ) );
		add_filter( 'plugin_row_meta', array( __CLASS__, 'row_meta' ), 10, 2 );
	}

	/**
	 * Register the menu icon with the WordPress 7.2 icon API.
	 */
	public static function register_icon() {
		if ( function_exists( 'wp_is_valid_icon_name' ) && function_exists( 'wp_register_icon' ) && function_exists( 'wp_register_icon_collection' ) ) {
			wp_register_icon_collection( 'compatwise', array( 'label' => 'Compatwise' ) );
			wp_register_icon(
				'compatwise/logo',
				array(
					'label'     => 'Compatwise',
					'file_path' => COMPATWISE_DIR . 'assets/icons/menu.svg',
				)
			);
		}
	}

	/**
	 * Menu icon: registered icon on 7.2+, SVG data URI before that.
	 *
	 * @return string
	 */
	private static function menu_icon() {
		if ( function_exists( 'wp_is_valid_icon_name' ) && wp_is_valid_icon_name( 'compatwise/logo' ) ) {
			return 'compatwise/logo';
		}
		$svg = (string) file_get_contents( COMPATWISE_DIR . 'assets/icons/menu.svg' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local plugin file.
		$svg = str_replace( 'stroke="currentColor"', 'stroke="#a7aaad"', $svg );
		return 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- menu icon data URI, the documented core method.
	}

	/**
	 * Admin menu.
	 */
	public static function menu() {
		$cap = Compatwise_Rest::cap();
		add_menu_page(
			__( 'Compatwise', 'compatwise' ),
			__( 'Compatwise', 'compatwise' ),
			$cap,
			self::SLUG,
			array( __CLASS__, 'render_overview' ),
			self::menu_icon(),
			76
		);
		add_submenu_page( self::SLUG, __( 'Compatwise overview', 'compatwise' ), __( 'Overview', 'compatwise' ), $cap, self::SLUG, array( __CLASS__, 'render_overview' ) );
		add_submenu_page( self::SLUG, __( 'Compatwise settings', 'compatwise' ), __( 'Settings', 'compatwise' ), $cap, self::SETTINGS_SLUG, array( __CLASS__, 'render_settings' ) );
	}

	/**
	 * Whether the current screen is one of ours.
	 *
	 * @param string $hook Hook suffix.
	 * @return bool
	 */
	private static function is_ours( $hook ) {
		return false !== strpos( (string) $hook, self::SLUG );
	}

	/**
	 * Styles and script, only on Compatwise screens.
	 *
	 * @param string $hook Hook suffix.
	 */
	public static function assets( $hook ) {
		if ( ! self::is_ours( $hook ) ) {
			return;
		}
		$deps = wp_style_is( 'wp-theme', 'registered' ) ? array( 'wp-theme' ) : array();
		wp_enqueue_style( 'compatwise-admin', COMPATWISE_URL . 'assets/admin.css', $deps, COMPATWISE_VERSION );
		wp_enqueue_script( 'compatwise-admin', COMPATWISE_URL . 'assets/admin.js', array( 'wp-api-fetch', 'wp-i18n' ), COMPATWISE_VERSION, true );
		wp_set_script_translations( 'compatwise-admin', 'compatwise' );
		$settings = Compatwise_Store::settings();
		wp_localize_script(
			'compatwise-admin',
			'compatwiseData',
			array(
				'page'       => self::current_view(),
				'target'     => self::current_target(),
				'php'        => $settings['target_php'],
				'versions'   => Compatwise_Scanner::php_versions(),
				'runtime'    => (bool) $settings['runtime'],
				'runtimeEnd' => $settings['runtime'] && $settings['runtime_started'] ? wp_date( get_option( 'date_format' ), (int) $settings['runtime_started'] + Compatwise_Runtime::DAYS * DAY_IN_SECONDS ) : '',
				'serverPhp'  => PHP_VERSION,
				'wpVersion'  => get_bloginfo( 'version' ),
				'overview'   => self::url(),
				'settings'   => self::url( array(), self::SETTINGS_SLUG ),
				'install'    => is_multisite() ? network_admin_url( 'plugin-install.php' ) : admin_url( 'plugin-install.php' ),
				'export'     => wp_nonce_url( admin_url( 'admin-post.php?action=compatwise_export' ), 'compatwise_export' ),
				'firstRun'   => empty( Compatwise_Store::results() ) && empty( Compatwise_Store::health() ),
				'logo'       => COMPATWISE_URL . 'assets/icons/logo.svg',
				'siteUrl'    => home_url( '/' ),
				'boot'       => self::boot( $settings['target_php'] ),
				'wporg'      => $settings['wporg'],
			)
		);
	}

	/**
	 * The first screen's data, sent with the page so it shows without a second request.
	 * Keys are the REST paths the script would otherwise ask for.
	 *
	 * @param string $php PHP version the screen opens with.
	 * @return array
	 */
	private static function boot( $php ) {
		$paths = array();
		$view  = self::current_view();
		if ( 'settings' === $view ) {
			$paths[] = array( '/compatwise/v1/settings', array() );
		} else {
			$paths[] = array( '/compatwise/v1/report', array( 'php' => $php ) );
			if ( 'target' === $view ) {
				$paths[] = array(
					'/compatwise/v1/target',
					array(
						'id'  => self::current_target(),
						'php' => $php,
					),
				);
			}
		}
		$out = array();
		foreach ( $paths as $p ) {
			$req = new WP_REST_Request( 'GET', $p[0] );
			$req->set_query_params( $p[1] );
			$res = rest_do_request( $req );
			if ( ! $res->is_error() ) {
				$query                           = $p[1] ? '?' . implode( '&', array_map( static function ( $k, $v ) {
					return $k . '=' . rawurlencode( $v );
				}, array_keys( $p[1] ), $p[1] ) ) : '';
				$out[ $p[0] . $query ] = $res->get_data();
			}
		}
		return $out;
	}

	/**
	 * Page URL.
	 *
	 * @param array  $args Query args.
	 * @param string $page Page slug.
	 * @return string
	 */
	public static function url( $args = array(), $page = self::SLUG ) {
		$base = is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' );
		return add_query_arg( array_merge( array( 'page' => $page ), $args ), $base );
	}

	/**
	 * Which view of the overview page is open.
	 *
	 * @return string overview, target or settings.
	 */
	private static function current_view() {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation.
		if ( self::SETTINGS_SLUG === $page ) {
			return 'settings';
		}
		return self::current_target() ? 'target' : 'overview';
	}

	/**
	 * Target id from the URL, only if it is installed.
	 *
	 * @return string
	 */
	private static function current_target() {
		$id = isset( $_GET['target'] ) ? sanitize_text_field( wp_unslash( $_GET['target'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation.
		return ( $id && Compatwise_Targets::get( $id ) ) ? $id : '';
	}

	/**
	 * Shared page header with the logo.
	 *
	 * @param string $title    Heading.
	 * @param string $subtitle Line under the heading.
	 */
	private static function header( $title, $subtitle ) {
		?>
		<header class="compatwise-head">
			<img class="compatwise-head__logo" src="<?php echo esc_url( COMPATWISE_URL . 'assets/icons/logo.svg' ); ?>" width="44" height="44" alt="" />
			<div>
				<h1 class="compatwise-head__title"><?php echo esc_html( $title ); ?></h1>
				<p class="compatwise-head__sub"><?php echo esc_html( $subtitle ); ?></p>
			</div>
		</header>
		<?php
	}

	/**
	 * Overview and details page.
	 */
	public static function render_overview() {
		if ( ! current_user_can( Compatwise_Rest::cap() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'compatwise' ) );
		}
		$target = self::current_target();
		echo '<div class="wrap compatwise">';
		if ( $target ) {
			$t = Compatwise_Targets::get( $target );
			printf( '<p class="compatwise-back"><a href="%s">%s</a></p>', esc_url( self::url() ), esc_html__( 'Back to overview', 'compatwise' ) );
			self::header( $t['name'], 'plugin' === $t['type'] ? __( 'Plugin details', 'compatwise' ) : __( 'Theme details', 'compatwise' ) );
		} else {
			/* translators: 1: PHP version on this server, 2: WordPress version. */
			self::header( __( 'Compatwise', 'compatwise' ), sprintf( __( 'PHP %1$s · WordPress %2$s', 'compatwise' ), PHP_VERSION, get_bloginfo( 'version' ) ) );
		}
		echo '<hr class="wp-header-end">';
		echo '<div id="compatwise-app" class="compatwise-app"><p class="compatwise-loading">' . esc_html__( 'Loading…', 'compatwise' ) . '</p></div>';
		echo '<p id="compatwise-status" class="screen-reader-text" role="status" aria-live="polite"></p>';
		echo '<noscript><div class="notice notice-error"><p>' . esc_html__( 'Compatwise needs JavaScript to run its checks.', 'compatwise' ) . '</p></div></noscript>';
		echo '</div>';
	}

	/**
	 * Settings page.
	 */
	public static function render_settings() {
		if ( ! current_user_can( Compatwise_Rest::cap() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'compatwise' ) );
		}
		echo '<div class="wrap compatwise">';
		self::header( __( 'Settings', 'compatwise' ), __( 'Compatwise', 'compatwise' ) );
		echo '<hr class="wp-header-end">';
		echo '<div id="compatwise-app" class="compatwise-app"><p class="compatwise-loading">' . esc_html__( 'Loading…', 'compatwise' ) . '</p></div>';
		echo '<p id="compatwise-status" class="screen-reader-text" role="status" aria-live="polite"></p>';
		echo '</div>';
	}

	/**
	 * Link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, sprintf( '<a href="%s">%s</a>', esc_url( self::url() ), esc_html__( 'Check my site', 'compatwise' ) ) );
		return $links;
	}

	/**
	 * Show each plugin's Compatwise verdict under it on the Plugins screen, once it has been checked.
	 *
	 * @param array  $meta Row meta.
	 * @param string $file Plugin basename.
	 * @return array
	 */
	public static function row_meta( $meta, $file ) {
		if ( ! current_user_can( Compatwise_Rest::cap() ) ) {
			return $meta;
		}
		static $rows = null;
		if ( null === $rows ) {
			$rows = array();
			if ( Compatwise_Store::results() || Compatwise_Store::health() ) {
				foreach ( Compatwise_Report::build( Compatwise_Store::settings()['target_php'] )['rows'] as $r ) {
					$rows[ $r['id'] ] = $r;
				}
			}
		}
		$id = 'plugin:' . Compatwise_Targets::plugin_slug( $file );
		if ( empty( $rows[ $id ] ) || 'unknown' === $rows[ $id ]['status'] || ! empty( $rows[ $id ]['self'] ) ) {
			return $meta;
		}
		$labels = array(
			'ready'     => __( 'Ready', 'compatwise' ),
			'attention' => __( 'Needs attention', 'compatwise' ),
			'breaks'    => __( 'Will break', 'compatwise' ),
		);
		$meta[] = sprintf(
			'<a href="%1$s">%2$s</a>',
			esc_url( self::url( array( 'target' => $id ) ) ),
			/* translators: %s: verdict such as Ready. */
			esc_html( sprintf( __( 'Compatwise: %s', 'compatwise' ), $labels[ $rows[ $id ]['status'] ] ) )
		);
		return $meta;
	}

	/**
	 * Download the report as CSV.
	 */
	public static function export() {
		if ( ! current_user_can( Compatwise_Rest::cap() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'compatwise' ) );
		}
		check_admin_referer( 'compatwise_export' );
		$php    = isset( $_GET['php'] ) && in_array( wp_unslash( $_GET['php'] ), Compatwise_Scanner::php_versions(), true ) ? sanitize_text_field( wp_unslash( $_GET['php'] ) ) : Compatwise_Store::settings()['target_php'];
		$report = Compatwise_Report::build( $php );
		$res    = Compatwise_Store::results();

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="compatwise-php-' . str_replace( '.', '-', $php ) . '-' . gmdate( 'Y-m-d' ) . '.csv"' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming a download.
		fputcsv( $out, array( 'Type', 'Name', 'Version', 'Active', 'Verdict', 'Reasons', 'Breaks', 'Warnings', 'Guarded', 'Rule', 'PHP', 'Level', 'File', 'Line', 'Message' ), ',', '"', '\\' );
		foreach ( $report['rows'] as $row ) {
			$base     = array( $row['type'], $row['name'], $row['version'], $row['active'] ? 'yes' : 'no', $row['status'], implode( ' ', $row['reasons'] ), $row['breaks'], $row['warnings'], $row['guarded'] );
			$findings = isset( $res[ $row['id'] ] ) ? Compatwise_Report::findings( $row['id'], $res[ $row['id'] ], $php ) : array();
			if ( ! $findings ) {
				fputcsv( $out, array_map( array( __CLASS__, 'csv_cell' ), array_merge( $base, array( '', '', '', '', '', '' ) ) ), ',', '"', '\\' );
			}
			foreach ( $findings as $f ) {
				fputcsv( $out, array_map( array( __CLASS__, 'csv_cell' ), array_merge( $base, array( $f['symbol'], $f['php'], $f['dismissed'] ? 'dismissed' : ( $f['guarded'] ? 'guarded' : ( $f['suppressed'] ? 'marked safe by author' : ( $f['already'] ? 'already fails on current PHP' : $f['level'] ) ) ), $f['file'], $f['line'], $f['message'] ) ) ), ',', '"', '\\' );
			}
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- streaming a download.
		exit;
	}

	/**
	 * Stop spreadsheet formula injection.
	 *
	 * @param mixed $v Cell.
	 * @return string
	 */
	public static function csv_cell( $v ) {
		$v = (string) $v;
		return ( '' !== $v && in_array( $v[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) ? "'" . $v : $v;
	}
}
