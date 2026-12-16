<?php
/**
 * Remove everything Compatwise stored.
 *
 * @package Compatwise
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

$compatwise_options = array( 'compatwise_results', 'compatwise_health', 'compatwise_settings', 'compatwise_runtime', 'compatwise_dismissed' );

$compatwise_cleanup = static function () use ( $wpdb, $compatwise_options ) {
	foreach ( $compatwise_options as $option ) {
		delete_option( $option );
	}
	// Cached WordPress.org answers and unfinished scan jobs.
	$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time cleanup of our own transients.
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( '_transient_compatwise_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_compatwise_' ) . '%'
		)
	);
};

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids' ) ) as $compatwise_site ) {
		switch_to_blog( $compatwise_site );
		$compatwise_cleanup();
		restore_current_blog();
	}
} else {
	$compatwise_cleanup();
}
