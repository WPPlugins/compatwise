<?php
/**
 * REST routes used by the Compatwise screens. Admin only.
 *
 * @package Compatwise
 */

defined( 'ABSPATH' ) || exit;

/**
 * Routes under compatwise/v1.
 */
class Compatwise_Rest {

	const NS = 'compatwise/v1';

	/**
	 * Hook in.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/**
	 * Who may use Compatwise.
	 *
	 * @return bool
	 */
	public static function can() {
		return current_user_can( self::cap() );
	}

	/**
	 * Capability needed for every Compatwise screen and route.
	 *
	 * @return string
	 */
	public static function cap() {
		return is_multisite() ? 'manage_network_plugins' : 'activate_plugins';
	}

	/**
	 * Register routes.
	 */
	public static function routes() {
		$id_arg  = array(
			'required'          => true,
			'type'              => 'string',
			'validate_callback' => static function ( $v ) {
				return is_string( $v ) && (bool) preg_match( '/^(plugin|theme):[A-Za-z0-9._\-]+$/', $v );
			},
		);
		$php_arg = array(
			'type'    => 'string',
			'enum'    => Compatwise_Scanner::php_versions(),
			'default' => Compatwise_Store::settings()['target_php'],
		);
		$perm    = array( __CLASS__, 'can' );

		register_rest_route(
			self::NS,
			'/report',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => static function ( $req ) {
					return rest_ensure_response( Compatwise_Report::build( $req['php'], true ) );
				},
				'permission_callback' => $perm,
				'args'                => array( 'php' => $php_arg ),
			)
		);

		register_rest_route(
			self::NS,
			'/target',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'target' ),
				'permission_callback' => $perm,
				'args'                => array(
					'id'  => $id_arg,
					'php' => $php_arg,
				),
			)
		);

		register_rest_route(
			self::NS,
			'/scan',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => static function ( $req ) {
					$p = $req['restart'] ? Compatwise_Job::start( $req['id'] ) : Compatwise_Job::step( $req['id'] );
					return is_wp_error( $p ) ? $p : rest_ensure_response( $p );
				},
				'permission_callback' => $perm,
				'args'                => array(
					'id'      => $id_arg,
					'restart' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/health',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'health' ),
				'permission_callback' => $perm,
				'args'                => array(
					'offset' => array(
						'type'    => 'integer',
						'minimum' => 0,
						'default' => 0,
					),
					'fresh'  => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/dismiss',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => static function ( $req ) {
					Compatwise_Report::dismiss( $req['key'], (bool) $req['undo'] );
					return rest_ensure_response( array( 'ok' => true ) );
				},
				'permission_callback' => $perm,
				'args'                => array(
					'key'  => array(
						'required' => true,
						'type'     => 'string',
						'pattern'  => '^[a-f0-9]{32}$',
					),
					'undo' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/settings',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => static function () {
						return rest_ensure_response( Compatwise_Store::settings() );
					},
					'permission_callback' => $perm,
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'save_settings' ),
					'permission_callback' => $perm,
					'args'                => array(
						'target_php' => array(
							'type' => 'string',
							'enum' => Compatwise_Scanner::php_versions(),
						),
						'runtime'    => array( 'type' => 'boolean' ),
						'wporg'      => array( 'type' => 'boolean' ),
						'clear'      => array(
							'type' => 'string',
							'enum' => array( 'runtime', 'dismissed', 'results' ),
						),
					),
				),
			)
		);
	}

	/**
	 * Details of one target.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function target( $req ) {
		$t = Compatwise_Targets::get( $req['id'] );
		if ( ! $t ) {
			return new WP_Error( 'compatwise_unknown_target', __( 'That plugin or theme is not installed.', 'compatwise' ), array( 'status' => 404 ) );
		}
		$results = Compatwise_Store::results();
		$result  = isset( $results[ $t['id'] ] ) ? $results[ $t['id'] ] : null;
		$health  = Compatwise_Store::health();
		$runtime = Compatwise_Runtime::by_target();
		unset( $t['dir'] );
		return rest_ensure_response(
			array(
				'target'   => $t,
				'result'   => $result ? array_diff_key( $result, array( 'findings' => 1 ) ) : null,
				'findings' => $result ? Compatwise_Report::findings( $t['id'], $result, $req['php'] ) : array(),
				'health'   => ( 'plugin' === $t['type'] && isset( $health[ $t['slug'] ] ) ) ? $health[ $t['slug'] ] : null,
				'runtime'  => isset( $runtime[ $t['id'] ] ) ? $runtime[ $t['id'] ] : array(),
			)
		);
	}

	/**
	 * Check plugin health in batches of ten.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response
	 */
	public static function health( $req ) {
		if ( ! Compatwise_Store::wporg_ok() ) {
			return rest_ensure_response(
				array(
					'checked' => 0,
					'total'   => 0,
					'done'    => true,
					'offline' => 0,
					'skipped' => true,
				)
			);
		}
		$plugins = array_values(
			array_filter(
				Compatwise_Targets::all(),
				static function ( $t ) {
					return 'plugin' === $t['type'];
				}
			)
		);
		$offset  = (int) $req['offset'];
		$records = 0 === $offset ? array() : Compatwise_Store::health();
		$batch   = array_slice( $plugins, $offset, 10 );
		$offline = 0;
		foreach ( $batch as $t ) {
			$rec = Compatwise_Health::check( $t, (bool) $req['fresh'] );
			if ( 'unknown' === $rec['source'] ) {
				++$offline;
			}
			$records[ $t['slug'] ] = $rec;
		}
		Compatwise_Store::put_health( $records );
		$next = $offset + count( $batch );
		return rest_ensure_response(
			array(
				'checked' => $next,
				'total'   => count( $plugins ),
				'done'    => $next >= count( $plugins ),
				'offline' => $offline,
			)
		);
	}

	/**
	 * Save settings or clear stored data.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response
	 */
	public static function save_settings( $req ) {
		$clear = $req['clear'];
		if ( 'runtime' === $clear ) {
			delete_option( Compatwise_Store::RUNTIME );
		} elseif ( 'dismissed' === $clear ) {
			delete_option( Compatwise_Report::DISMISSED );
		} elseif ( 'results' === $clear ) {
			delete_option( Compatwise_Store::RESULTS );
			delete_option( Compatwise_Store::HEALTH );
		}
		$input = array();
		if ( null !== $req['target_php'] ) {
			$input['target_php'] = $req['target_php'];
		}
		if ( null !== $req['runtime'] ) {
			$input['runtime'] = (bool) $req['runtime'];
		}
		if ( null !== $req['wporg'] ) {
			$input['wporg'] = (bool) $req['wporg'];
			if ( ! $input['wporg'] ) {
				// Saying no also drops what was already fetched.
				delete_option( Compatwise_Store::HEALTH );
				delete_transient( 'compatwise_php_secure' );
			}
		}
		return rest_ensure_response( Compatwise_Store::save_settings( $input ) );
	}
}
