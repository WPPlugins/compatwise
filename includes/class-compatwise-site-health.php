<?php
/**
 * Adds Compatwise results to Tools > Site Health. Reads stored results only, no requests.
 *
 * @package Compatwise
 */

defined( 'ABSPATH' ) || exit;

/**
 * Site Health test.
 */
class Compatwise_Site_Health {

	/**
	 * Hook in.
	 */
	public static function init() {
		add_filter( 'site_status_tests', array( __CLASS__, 'register' ) );
	}

	/**
	 * Register the test.
	 *
	 * @param array $tests Tests.
	 * @return array
	 */
	public static function register( $tests ) {
		$tests['direct']['compatwise'] = array(
			'label' => __( 'PHP and plugin readiness (Compatwise)', 'compatwise' ),
			'test'  => array( __CLASS__, 'run' ),
		);
		return $tests;
	}

	/**
	 * Run the test from stored results.
	 *
	 * @return array
	 */
	public static function run() {
		$php    = Compatwise_Store::settings()['target_php'];
		$report = Compatwise_Report::build( $php );
		$s      = $report['summary'];
		$link   = sprintf(
			'<p><a href="%s">%s</a></p>',
			esc_url( admin_url( 'admin.php?page=compatwise' ) ),
			esc_html__( 'Open Compatwise', 'compatwise' )
		);
		$result = array(
			'label'       => '',
			'status'      => 'good',
			'badge'       => array(
				'label' => __( 'Compatibility', 'compatwise' ),
				'color' => 'blue',
			),
			'description' => '',
			'actions'     => $link,
			'test'        => 'compatwise',
		);

		if ( empty( Compatwise_Store::results() ) && empty( Compatwise_Store::health() ) ) {
			$result['status']      = 'recommended';
			$result['label']       = __( 'Your plugins have not been checked for PHP and WordPress readiness', 'compatwise' );
			$result['description'] = '<p>' . esc_html__( 'Compatwise can check whether your plugins and themes will keep working on newer PHP and WordPress versions, and which plugins are closed or no longer updated.', 'compatwise' ) . '</p>';
			return $result;
		}
		if ( $s['breaks'] > 0 ) {
			$result['status'] = 'critical';
			/* translators: 1: number of plugins and themes, 2: PHP version. */
			$result['label']       = sprintf( _n( '%1$d plugin or theme needs attention before PHP %2$s', '%1$d plugins or themes need attention before PHP %2$s', $s['breaks'], 'compatwise' ), $s['breaks'], $php );
			$result['description'] = '<p>' . esc_html__( 'Some code will stop working on the newer PHP version, or a plugin has been closed on WordPress.org.', 'compatwise' ) . '</p>';
		} elseif ( $s['attention'] > 0 ) {
			$result['status'] = 'recommended';
			/* translators: %d: number of plugins and themes. */
			$result['label']       = sprintf( _n( '%d plugin or theme should be reviewed', '%d plugins or themes should be reviewed', $s['attention'], 'compatwise' ), $s['attention'] );
			$result['description'] = '<p>' . esc_html__( 'Nothing is known to break yet, but some plugins use code that newer PHP versions will remove, or have not been updated for a long time.', 'compatwise' ) . '</p>';
		} else {
			/* translators: %s: PHP version. */
			$result['label']       = sprintf( __( 'Checked plugins and themes look ready for PHP %s', 'compatwise' ), $php );
			$result['description'] = '<p>' . esc_html__( 'No known problems were found in the last Compatwise check.', 'compatwise' ) . '</p>';
		}
		return $result;
	}
}
