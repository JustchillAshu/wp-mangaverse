<?php
/**
 * Plugin lifecycle container.
 *
 * @package WP_Mangaverse
 */

namespace WP_Mangaverse;

use WP_Mangaverse\Admin\BulkUploader;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	private static ?Plugin $instance = null;

	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->boot();
		}

		return self::$instance;
	}

	public static function activate(): void {
		self::maybe_run_migrations();

		$plugin = self::instance();

		if ( did_action( 'init' ) ) {
			// Activation requests (wp-admin, WP-CLI) run after init — the boot-time
			// 'init' hook would never fire, so register components now and flush.
			$plugin->on_init();
			\WP_Mangaverse\Core\RewriteRules::flush();
		} else {
			// Pre-init context: boot already queued on_init at priority 5.
			add_action(
				'init',
				static function () {
					\WP_Mangaverse\Core\RewriteRules::flush();
				},
				99
			);
		}
	}

	public static function deactivate(): void {
		\WP_Mangaverse\Media\IngestionQueue::deactivate();

		// Strip this plugin's routing before flushing so the stored rules
		// regenerate without it (the components are still registered this request).
		\WP_Mangaverse\Core\RewriteRules::remove();
		flush_rewrite_rules();
	}

	private static function maybe_run_migrations(): void {
		if ( class_exists( \WP_Mangaverse\Database\Migrations::class ) ) {
			\WP_Mangaverse\Database\Migrations::install();
		}
	}

	private function boot(): void {
		add_action( 'init', array( $this, 'load_textdomain' ), 1 );

		$this->register_components();
	}

	public function load_textdomain(): void {
		load_plugin_textdomain( 'wp-mangaverse', false, dirname( plugin_basename( WP_MANGAVERSE_FILE ) ) . '/languages' );
	}

	private function register_components(): void {
		add_action( 'init', array( $this, 'on_init' ), 5 );
		add_action( 'wp', array( \WP_Mangaverse\Frontend\ChapterSeo::class, 'register' ) );
		add_filter( 'show_admin_bar', array( \WP_Mangaverse\Frontend\Reader::class, 'admin_bar' ), 99 );
		add_action( 'wp_head', array( \WP_Mangaverse\Frontend\SocialMeta::class, 'render' ), 2 );
		\WP_Mangaverse\Frontend\Catalog::register();
		\WP_Mangaverse\Integrations\WooCommerce::register();
		\WP_Mangaverse\Core\SeriesCleaner::register();
		add_action( \WP_Mangaverse\Media\IngestionQueue::SWEEP_HOOK, array( \WP_Mangaverse\API\Endpoints\Views::class, 'prune' ) );
		\WP_Mangaverse\Core\Sitemaps::register();
		add_action( 'rest_api_init', array( \WP_Mangaverse\API\RestController::class, 'register' ) );
		add_action( 'wp_enqueue_scripts', array( \WP_Mangaverse\Frontend\ChapterList::class, 'enqueue_styles' ) );
		add_action( 'wp_enqueue_scripts', array( \WP_Mangaverse\Frontend\Reader::class, 'enqueue_assets' ) );
		add_action('wp_ajax_mangaverse_reader_session',array(\WP_Mangaverse\Frontend\Reader::class,'session'));
		add_action('wp_ajax_nopriv_mangaverse_reader_session',array(\WP_Mangaverse\Frontend\Reader::class,'session'));
	}

	public function on_init(): void {
		\WP_Mangaverse\Database\Migrations::maybe_upgrade();

		\WP_Mangaverse\Core\Capabilities::register();
		\WP_Mangaverse\Core\PostTypes::register();
		\WP_Mangaverse\Core\Taxonomies::register();
		\WP_Mangaverse\Core\RewriteRules::register();
		\WP_Mangaverse\Media\IngestionQueue::instance()->register();
		\WP_Mangaverse\Admin\ChapterManager::register();
		BulkUploader::register();
		\WP_Mangaverse\Frontend\Library::register();
		\WP_Mangaverse\Frontend\SeriesList::register();
		\WP_Mangaverse\Frontend\CoinShop::register();
		\WP_Mangaverse\Admin\UserCoins::register();
		\WP_Mangaverse\Admin\SettingsPage::register();

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_Mangaverse\CLI\Commands::register();
		}
	}
}
