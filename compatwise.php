<?php
/**
 * Plugin Name:       Compatwise – PHP Compatibility Checker & Update Readiness Scan
 * Description:       Check if your plugins and themes will work on PHP 8.4, 8.5, 8.6 and the latest WordPress. Spot closed, abandoned and outdated plugins early.
 * Version:           1.1.0
 * Requires at least: 6.6
 * Requires PHP:      7.4
 * Author:            Pritam Sonone
 * Author URI:        https://profiles.wordpress.org/digitalpritam/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       compatwise
 *
 * @package Compatwise
 */

defined( 'ABSPATH' ) || exit;

define( 'COMPATWISE_VERSION', '1.1.0' );
define( 'COMPATWISE_FILE', __FILE__ );
define( 'COMPATWISE_DIR', plugin_dir_path( __FILE__ ) );
define( 'COMPATWISE_URL', plugin_dir_url( __FILE__ ) );

require_once COMPATWISE_DIR . 'includes/class-compatwise-store.php';
require_once COMPATWISE_DIR . 'includes/class-compatwise-scanner.php';
require_once COMPATWISE_DIR . 'includes/class-compatwise-job.php';
require_once COMPATWISE_DIR . 'includes/class-compatwise-targets.php';
require_once COMPATWISE_DIR . 'includes/class-compatwise-health.php';
require_once COMPATWISE_DIR . 'includes/class-compatwise-runtime.php';
require_once COMPATWISE_DIR . 'includes/class-compatwise-server.php';
require_once COMPATWISE_DIR . 'includes/class-compatwise-report.php';
require_once COMPATWISE_DIR . 'includes/class-compatwise-rest.php';
require_once COMPATWISE_DIR . 'includes/class-compatwise-site-health.php';
require_once COMPATWISE_DIR . 'includes/class-compatwise-admin.php';

Compatwise_Runtime::init();
Compatwise_Rest::init();
Compatwise_Site_Health::init();
Compatwise_Admin::init();

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once COMPATWISE_DIR . 'includes/class-compatwise-cli.php';
	WP_CLI::add_command( 'compatwise', 'Compatwise_CLI' );
}
