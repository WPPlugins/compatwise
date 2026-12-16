<?php
/**
 * WP-CLI commands.
 *
 * @package Compatwise
 */

defined( 'ABSPATH' ) || exit;

/**
 * Check plugins and themes for PHP and WordPress readiness.
 */
class Compatwise_CLI {

	/**
	 * Scan code and check plugin health, then print the report.
	 *
	 * ## OPTIONS
	 *
	 * [--php=<version>]
	 * : PHP version to check against. Default: the version set in Compatwise settings.
	 *
	 * [--wporg]
	 * : Ask WordPress.org about plugin status (closed, abandoned, outdated). Sends plugin folder names only. On by default once you agreed to it on the Compatwise screen.
	 *
	 * [--skip-health]
	 * : Do not ask WordPress.org about plugin status.
	 *
	 * [--format=<format>]
	 * : table, csv, json or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp compatwise check --php=8.5
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function check( $args, $assoc_args ) {
		$php = isset( $assoc_args['php'] ) ? (string) $assoc_args['php'] : Compatwise_Store::settings()['target_php'];
		if ( ! in_array( $php, Compatwise_Scanner::php_versions(), true ) ) {
			WP_CLI::error( sprintf( 'Unknown PHP version %s. Use one of: %s', $php, implode( ', ', Compatwise_Scanner::php_versions() ) ) );
		}
		$targets = Compatwise_Targets::all();
		$ask = empty( $assoc_args['skip-health'] ) && ( ! empty( $assoc_args['wporg'] ) || Compatwise_Store::wporg_ok() );
		if ( $ask ) {
			$records = array();
			foreach ( $targets as $t ) {
				if ( 'plugin' === $t['type'] ) {
					$records[ $t['slug'] ] = Compatwise_Health::check( $t );
				}
			}
			Compatwise_Store::put_health( $records );
		}
		$progress = \WP_CLI\Utils\make_progress_bar( 'Scanning', count( $targets ) );
		foreach ( array_keys( $targets ) as $id ) {
			Compatwise_Job::run( $id );
			$progress->tick();
		}
		$progress->finish();
		$this->print_report( $php, isset( $assoc_args['format'] ) ? $assoc_args['format'] : 'table' );
	}

	/**
	 * Print the last stored report without scanning.
	 *
	 * ## OPTIONS
	 *
	 * [--php=<version>]
	 * : PHP version to report against.
	 *
	 * [--format=<format>]
	 * : table, csv, json or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function report( $args, $assoc_args ) {
		$php = isset( $assoc_args['php'] ) ? (string) $assoc_args['php'] : Compatwise_Store::settings()['target_php'];
		$this->print_report( $php, isset( $assoc_args['format'] ) ? $assoc_args['format'] : 'table' );
	}

	/**
	 * Output rows.
	 *
	 * @param string $php    PHP version.
	 * @param string $format Format.
	 */
	private function print_report( $php, $format ) {
		$report = Compatwise_Report::build( $php, true );
		$rows   = array();
		foreach ( $report['rows'] as $r ) {
			$rows[] = array(
				'name'     => $r['name'],
				'type'     => $r['type'],
				'version'  => $r['version'],
				'active'   => $r['active'] ? 'yes' : 'no',
				'verdict'  => $r['status'],
				'breaks'   => $r['breaks'],
				'warnings' => $r['warnings'],
				'reasons'  => implode( ' ', $r['reasons'] ),
			);
		}
		\WP_CLI\Utils\format_items( $format, $rows, array( 'name', 'type', 'version', 'active', 'verdict', 'breaks', 'warnings', 'reasons' ) );
		if ( 'table' === $format ) {
			$s = $report['summary'];
			WP_CLI::log( sprintf( 'PHP %s: %d will break, %d need attention, %d ready, %d not checked.', $php, $s['breaks'], $s['attention'], $s['ready'], $s['unknown'] ) );
		}
	}
}
