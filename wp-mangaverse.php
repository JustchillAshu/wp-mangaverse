<?php
/**
 * Plugin Name:          WP-Mangaverse
 * Plugin URI:           https://example.com/wp-mangaverse
 * Description:          Theme-agnostic manga & manhwa reading platform: series CPT, normalized chapter storage, virtualized webtoon reader, storage offload drivers.
 * Version:              0.1.0
 * Requires at least:    6.2
 * Requires PHP:         8.1
 * Author:               Mangaverse
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          wp-mangaverse
 * Domain Path:          /languages
 *
 * @package WP_Mangaverse
 */

defined( 'ABSPATH' ) || exit;

define( 'WP_MANGAVERSE_VERSION', '0.1.0' );
define( 'WP_MANGAVERSE_FILE', __FILE__ );
define( 'WP_MANGAVERSE_DIR', plugin_dir_path( __FILE__ ) );
define( 'WP_MANGAVERSE_URL', plugin_dir_url( __FILE__ ) );

// Load before plugins_loaded: Action Scheduler negotiates the newest shared copy.
// Source checkouts without Composer dependencies retain the WP-Cron fallback.
$mangaverse_scheduler = WP_MANGAVERSE_DIR . 'vendor/woocommerce/action-scheduler/action-scheduler.php';
if ( is_readable( $mangaverse_scheduler ) ) {
	require_once $mangaverse_scheduler;
}
unset( $mangaverse_scheduler );

require_once WP_MANGAVERSE_DIR . 'includes/Autoloader.php';

\WP_Mangaverse\Autoloader::register();

// Eager load core classes used by WP hook callbacks to avoid autoload timing edge cases.
require_once WP_MANGAVERSE_DIR . 'includes/Plugin.php';

register_activation_hook( __FILE__, array( \WP_Mangaverse\Plugin::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \WP_Mangaverse\Plugin::class, 'deactivate' ) );

add_action( 'plugins_loaded', array( \WP_Mangaverse\Plugin::class, 'instance' ) );
