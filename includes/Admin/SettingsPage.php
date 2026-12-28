<?php
/**
 * Manga → Settings: image processing, storage and uninstall behavior.
 *
 * Saved secrets are never printed back into the page.
 *
 * @package WP_Mangaverse
 */

namespace WP_Mangaverse\Admin;

use WP_Mangaverse\Core\Capabilities;
use WP_Mangaverse\Core\PostTypes;
use WP_Mangaverse\Core\SeriesCleaner;
use WP_Mangaverse\Database\Tables;
use WP_Mangaverse\Frontend\CoinShop;
use WP_Mangaverse\Frontend\Library;
use WP_Mangaverse\Integrations\DemoImporter;
use WP_Mangaverse\Integrations\WooCommerce;
use WP_Mangaverse\Media\ImageOptimizer;
use WP_Mangaverse\Settings;
use WP_Mangaverse\Storage\Drivers\BunnyDriver;
use WP_Mangaverse\Storage\StorageManager;

defined( 'ABSPATH' ) || exit;

final class SettingsPage {

	public const PAGE_SLUG = 'mangaverse-settings';

	private const UNINSTALL_OPTION = 'wp_mangaverse_delete_data_on_uninstall';

	private const SECRETS = array( 's3_secret', 'r2_secret', 'bunny_api_key' );

	private const URLS = array( 's3_endpoint', 's3_public_url', 'r2_public_url', 'bunny_cdn_url' );

	/** @var string[] */
	private static array $errors = array();

	/** @var array<string, mixed>|null Submitted values, shown again after an error. */
	private static ?array $submitted = null;

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_menu' ) );
	}

	public static function add_menu(): void {
		$hook = add_submenu_page( 'edit.php?post_type=' . PostTypes::POST_TYPE, __( 'Manga settings', 'wp-mangaverse' ), __( 'Settings', 'wp-mangaverse' ), Capabilities::MANAGE_SETTINGS, self::PAGE_SLUG, array( self::class, 'render' ) );
		if ( $hook ) {
			add_action( 'load-' . $hook, array( self::class, 'handle' ) );
		}
	}

	private static function url( array $args = array() ): string {
		return admin_url( 'edit.php?' . http_build_query( array( 'post_type' => PostTypes::POST_TYPE, 'page' => self::PAGE_SLUG ) + $args ) );
	}

	/** Field labels by driver, used by the form and by error messages. */
	private static function driver_fields(): array {
		$bucket = __( 'Bucket name', 'wp-mangaverse' );
		$key    = __( 'Access key ID', 'wp-mangaverse' );
		$secret = __( 'Secret access key', 'wp-mangaverse' );
		return array(
			's3'    => array(
				's3_endpoint'   => array( __( 'Endpoint', 'wp-mangaverse' ), __( 'For Amazon: https://s3.us-east-1.amazonaws.com, with your region.', 'wp-mangaverse' ), true ),
				's3_region'     => array( __( 'Region', 'wp-mangaverse' ), __( 'For example us-east-1. Some services use “auto”.', 'wp-mangaverse' ), true ),
				's3_bucket'     => array( $bucket, '', true ),
				's3_key'        => array( $key, '', true ),
				's3_secret'     => array( $secret, '', true ),
				's3_public_url' => array( __( 'Public address (optional)', 'wp-mangaverse' ), __( 'Your CDN or custom domain. Leave empty if the bucket itself is public.', 'wp-mangaverse' ), false ),
			),
			'r2'    => array(
				'r2_account_id' => array( __( 'Account ID', 'wp-mangaverse' ), __( 'Shown on the R2 overview page in Cloudflare.', 'wp-mangaverse' ), true ),
				'r2_bucket'     => array( $bucket, '', true ),
				'r2_key'        => array( $key, '', true ),
				'r2_secret'     => array( $secret, '', true ),
				'r2_public_url' => array( __( 'Public address', 'wp-mangaverse' ), __( 'The custom domain connected to the bucket. R2 files can’t be read without one. An r2.dev address works for testing only.', 'wp-mangaverse' ), true ),
			),
			'bunny' => array(
				'bunny_storage_zone' => array( __( 'Storage zone name', 'wp-mangaverse' ), '', true ),
				'bunny_region'       => array( __( 'Main storage region', 'wp-mangaverse' ), '', true ),
				'bunny_api_key'      => array( __( 'Storage zone password', 'wp-mangaverse' ), __( 'Found under FTP & API Access. This is not your account API key.', 'wp-mangaverse' ), true ),
				'bunny_cdn_url'      => array( __( 'Pull zone address', 'wp-mangaverse' ), __( 'For example https://manga.b-cdn.net. Readers load images from here.', 'wp-mangaverse' ), true ),
			),
		);
	}

	/**
	 * Cleans submitted settings against the current ones.
	 *
	 * @param array<string, mixed> $input   Unslashed form values.
	 * @param array<string, mixed> $current Saved settings.
	 * @return array{0: array<string, mixed>, 1: string[]} Values to save, and errors.
	 */
	public static function sanitize( array $input, array $current ): array {
		$input  = array_filter( $input, 'is_scalar' );
		$errors = array();
		$text   = static fn( string $key ): string => trim( (string) ( $input[ $key ] ?? '' ) );
		$range  = static fn( string $key, int $min, int $max ): int => max( $min, min( $max, (int) ( $input[ $key ] ?? $current[ $key ] ) ) );

		$values = array(
			'catalog_per_page'    => $range( 'catalog_per_page', 1, 100 ),
			'catalog_columns'     => $range( 'catalog_columns', 2, 8 ),
			'catalog_columns_phone' => $range( 'catalog_columns_phone', 1, 3 ),
			'coins_page'          => absint( $input['coins_page'] ?? $current['coins_page'] ),
			'membership_price'    => $range( 'membership_price', 0, 1000000 ),
			'membership_days'     => $range( 'membership_days', 1, 3650 ),
			'library_page'        => absint( $input['library_page'] ?? $current['library_page'] ),
			'image_format'        => in_array( $text( 'image_format' ), array( 'webp', 'avif', 'original' ), true ) ? $text( 'image_format' ) : $current['image_format'],
			'image_quality'       => $range( 'image_quality', 40, 100 ),
			'image_max_dimension' => $range( 'image_max_dimension', 800, 8000 ),
			'queue_batch_size'    => $range( 'queue_batch_size', 1, 20 ),
			'storage_driver'      => in_array( $text( 'storage_driver' ), array( 'local', 's3', 'r2', 'bunny' ), true ) ? $text( 'storage_driver' ) : $current['storage_driver'],
			's3_force_path_style' => ! empty( $input['s3_force_path_style'] ),
		);

		foreach ( self::driver_fields() as $driver => $fields ) {
			$selected = $driver === $values['storage_driver'];
			foreach ( $fields as $key => [ $label, , $required ] ) {
				$value = $text( $key );
				if ( in_array( $key, self::SECRETS, true ) && '' === $value ) {
					$value = (string) $current[ $key ]; // Blank keeps the saved secret.
				}
				// Keys are kept byte for byte: text sanitizers would alter some of them.
				if ( preg_match( '/[\s\x00-\x1F\x7F]/', $value ) ) {
					/* translators: %s: field label. */
					$errors[] = sprintf( __( '%s can’t contain spaces.', 'wp-mangaverse' ), $label );
				}
				if ( in_array( $key, self::URLS, true ) && '' !== $value ) {
					$value = untrailingslashit( esc_url_raw( $value, array( 'http', 'https' ) ) );
					if ( ! wp_parse_url( $value, PHP_URL_HOST ) || wp_parse_url( $value, PHP_URL_QUERY ) ) {
						/* translators: %s: field label. */
						$errors[] = sprintf( __( '%s must be a full address starting with https://.', 'wp-mangaverse' ), $label );
					}
				}
				if ( 'bunny_region' === $key && ! in_array( $value, BunnyDriver::REGIONS, true ) ) {
					$value = 'de';
				}
				if ( 'r2_account_id' === $key && ! preg_match( '/^[A-Za-z0-9-]*$/', $value ) ) {
					/* translators: %s: field label. */
					$errors[] = sprintf( __( '%s is only letters and numbers.', 'wp-mangaverse' ), $label );
				}
				if ( $selected && $required && '' === $value ) {
					/* translators: %s: field label. */
					$errors[] = sprintf( __( '%s is required for this storage.', 'wp-mangaverse' ), $label );
				}
				$values[ $key ] = $value;
			}
		}
		return array( $values, array_values( array_unique( $errors ) ) );
	}

	/** Saved settings, showing R2 details that were stored in the shared S3 fields. */
	private static function current(): array {
		$current = Settings::instance()->all();
		if ( '' !== (string) $current['r2_account_id'] ) {
			foreach ( array( 'bucket', 'key', 'secret' ) as $field ) {
				$current[ 'r2_' . $field ] = $current[ 'r2_' . $field ] ?: $current[ 's3_' . $field ];
			}
		}
		return $current;
	}

	public static function handle(): void {
		wp_enqueue_style( 'mangaverse-upload', WP_MANGAVERSE_URL . 'assets/build/admin-upload.css', array( 'dashicons' ), (string) filemtime( WP_MANGAVERSE_DIR . 'assets/build/admin-upload.css' ) );
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			return;
		}
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You do not have permission to change these settings.', 'wp-mangaverse' ), '', array( 'response' => 403 ) );
		}
		if ( isset( $_POST['mangaverse_demo'] ) ) {
			self::handle_demo( sanitize_key( $_POST['mangaverse_demo'] ) );
		}
		check_admin_referer( 'mangaverse_settings' );

		[ $values, self::$errors ] = self::sanitize( wp_unslash( $_POST ), self::current() );
		if ( self::$errors ) {
			self::$submitted = $values;
			return;
		}
		if ( 'new' === ( $_POST['library_page'] ?? '' ) ) {
			$values['library_page'] = Library::create_page();
		}
		if ( 'new' === ( $_POST['coins_page'] ?? '' ) ) {
			$values['coins_page'] = CoinShop::create_page();
		}
		Settings::instance()->update( $values );
		update_option( self::UNINSTALL_OPTION, empty( $_POST['delete_data'] ) ? 0 : 1, false );

		if ( isset( $_POST['test'] ) ) {
			StorageManager::reset();
			set_transient( 'mangaverse_settings_notice_' . get_current_user_id(), self::test_storage( $values['storage_driver'] ), MINUTE_IN_SECONDS );
		}
		wp_safe_redirect( self::url( array( 'done' => 'saved' ) ) );
		exit;
	}

	private static function handle_demo( string $action ): void {
		check_admin_referer( 'mangaverse_demo' );
		if ( 'clean' === $action ) {
			$orphans = SeriesCleaner::orphans();
			array_map( array( SeriesCleaner::class, 'purge' ), $orphans );
			/* translators: %d: number of series. */
			$notice = array( 'ok' => true, 'message' => sprintf( _n( 'Leftovers of %d deleted series removed.', 'Leftovers of %d deleted series removed.', count( $orphans ), 'wp-mangaverse' ), count( $orphans ) ) );
		} elseif ( 'packs' === $action ) {
			$notice = WooCommerce::create_packs()
				? array( 'ok' => true, 'message' => __( 'Three coin packs were added to your products. Check their prices before you sell them.', 'wp-mangaverse' ) )
				: array( 'ok' => false, 'message' => __( 'No packs were added. WooCommerce must be active, and you must not have coin packs yet.', 'wp-mangaverse' ) );
		} elseif ( 'remove' === $action ) {
			$count  = DemoImporter::remove();
			/* translators: %d: number of series. */
			$notice = array( 'ok' => true, 'message' => sprintf( _n( '%d demo series removed.', '%d demo series removed.', $count, 'wp-mangaverse' ), $count ) );
		} else {
			$result = DemoImporter::import();
			$notice = is_wp_error( $result )
				? array( 'ok' => false, 'message' => $result->get_error_message() )
				/* translators: 1: number of series, 2: number of chapters. */
				: array( 'ok' => true, 'message' => sprintf( __( 'Demo added: %1$d series with %2$d chapters.', 'wp-mangaverse' ), $result['series'], $result['chapters'] ) );
		}
		set_transient( 'mangaverse_settings_notice_' . get_current_user_id(), $notice, MINUTE_IN_SECONDS );
		wp_safe_redirect( self::url() . '#mv-demo' );
		exit;
	}

	/**
	 * Stores, reads back through the reader-facing address, and deletes a small file.
	 *
	 * @return array{ok: bool, message: string}
	 */
	public static function test_storage( string $driver_id ): array {
		$driver = StorageManager::instance()->driver( $driver_id );
		$key    = 'mangaverse-test-' . strtolower( wp_generate_password( 12, false ) ) . '.txt';
		$body   = 'WP-Mangaverse storage test ' . wp_generate_password( 12, false );
		$file   = wp_tempnam( $key );
		$status = '';
		$watch  = static function ( $response ) use ( &$status ): void {
			$status = is_wp_error( $response ) ? $response->get_error_message() : 'HTTP ' . wp_remote_retrieve_response_code( $response );
		};
		file_put_contents( $file, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		add_action( 'http_api_debug', $watch );
		try {
			if ( ! $driver->store( $key, $file, 'text/plain' ) ) {
				/* translators: %s: technical answer from the storage service. */
				return array( 'ok' => false, 'message' => sprintf( __( 'Could not save a test file (%s). Check the names, keys and region.', 'wp-mangaverse' ), $status ?: __( 'folder not writable', 'wp-mangaverse' ) ) );
			}
			$response = wp_remote_get( $driver->url( $key ), array( 'timeout' => 20 ) );
			$readable = ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response ) && $body === wp_remote_retrieve_body( $response );
			$answer   = $status;
			$deleted  = $driver->delete( $key );
			if ( ! $readable ) {
				/* translators: %s: technical answer from the storage service. */
				return array( 'ok' => false, 'message' => sprintf( __( 'Files can be saved, but readers can’t open them (%s). Check the public address and that the files are public.', 'wp-mangaverse' ), $answer ) );
			}
			if ( ! $deleted ) {
				return array( 'ok' => false, 'message' => __( 'Files can be saved and opened, but not deleted. Allow your key to delete files.', 'wp-mangaverse' ) );
			}
			return array( 'ok' => true, 'message' => __( 'Storage works: a test file was saved, opened and deleted.', 'wp-mangaverse' ) );
		} finally {
			remove_action( 'http_api_debug', $watch );
			wp_delete_file( $file );
		}
	}

	public static function render(): void {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You do not have permission to change these settings.', 'wp-mangaverse' ) );
		}
		global $wpdb;
		$current   = self::current();
		$values    = array_merge( $current, self::$submitted ?? array() );
		$optimizer = new ImageOptimizer();
		$test_key  = 'mangaverse_settings_notice_' . get_current_user_id();
		$test      = get_transient( $test_key );
		delete_transient( $test_key );
		$stored    = array_column( $wpdb->get_results( 'SELECT storage_driver, COUNT(*) AS total FROM ' . Tables::name( Tables::CHAPTERS ) . ' GROUP BY storage_driver' ), 'total', 'storage_driver' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$formats   = array(
			'webp'     => array( 'WebP', __( 'Small files, works in every current browser', 'wp-mangaverse' ), $optimizer->supports( 'webp' ) ),
			'avif'     => array( 'AVIF', $optimizer->supports( 'avif' ) ? __( 'Smallest files, slower to process', 'wp-mangaverse' ) : __( 'Not supported by this server', 'wp-mangaverse' ), $optimizer->supports( 'avif' ) ),
			'original' => array( __( 'Keep original', 'wp-mangaverse' ), __( 'Same type you upload', 'wp-mangaverse' ), true ),
		);
		$drivers   = array(
			'local' => array( __( 'This server', 'wp-mangaverse' ), __( 'Your uploads folder', 'wp-mangaverse' ) ),
			's3'    => array( __( 'Amazon S3', 'wp-mangaverse' ), __( 'Or a compatible service', 'wp-mangaverse' ) ),
			'r2'    => array( __( 'Cloudflare R2', 'wp-mangaverse' ), __( 'No bandwidth fees', 'wp-mangaverse' ) ),
			'bunny' => array( __( 'Bunny Storage', 'wp-mangaverse' ), __( 'With a Bunny pull zone', 'wp-mangaverse' ) ),
		);
		?>
		<div class="wrap mv-upload mv-settings">
			<h1><?php esc_html_e( 'Manga settings', 'wp-mangaverse' ); ?></h1>
			<hr class="wp-header-end">
			<?php if ( isset( $_GET['done'] ) && ! self::$errors ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?><div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'wp-mangaverse' ); ?></p></div><?php endif; ?>
			<?php if ( is_array( $test ) ) : ?><div class="notice notice-<?php echo $test['ok'] ? 'success' : 'error'; ?>"><p><?php echo esc_html( $test['message'] ); ?></p></div><?php endif; ?>
			<?php if ( self::$errors ) : ?>
				<div class="notice notice-error" role="alert"><p><strong><?php esc_html_e( 'Nothing was saved yet. Please fix this first:', 'wp-mangaverse' ); ?></strong></p><ul class="ul-disc"><?php foreach ( self::$errors as $error ) : ?><li><?php echo esc_html( $error ); ?></li><?php endforeach; ?></ul></div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( self::url() ); ?>">
				<?php wp_nonce_field( 'mangaverse_settings' ); ?>

				<section class="mv-card">
					<h2><?php esc_html_e( 'Series catalog', 'wp-mangaverse' ); ?></h2>
					<p><?php echo wp_kses( sprintf( /* translators: %s: link to the catalog. */ __( 'How the %s and the genre, tag and author pages list your series.', 'wp-mangaverse' ), '<a href="' . esc_url( (string) get_post_type_archive_link( PostTypes::POST_TYPE ) ) . '">' . esc_html__( 'catalog page', 'wp-mangaverse' ) . '</a>' ), array( 'a' => array( 'href' => array() ) ) ); ?></p>
					<div class="mv-fields">
						<div class="mv-field">
							<label for="mv-per-page"><?php esc_html_e( 'Series per page', 'wp-mangaverse' ); ?></label>
							<input type="number" id="mv-per-page" name="catalog_per_page" min="1" max="100" value="<?php echo esc_attr( (string) $values['catalog_per_page'] ); ?>">
							<p class="description"><?php esc_html_e( '1 to 100. A multiple of the columns fills every row, such as 24 with 6 columns.', 'wp-mangaverse' ); ?></p>
						</div>
						<div class="mv-field">
							<label for="mv-columns"><?php esc_html_e( 'Columns on computers', 'wp-mangaverse' ); ?></label>
							<select id="mv-columns" name="catalog_columns"><?php foreach ( range( 2, 8 ) as $number ) : ?><option value="<?php echo esc_attr( (string) $number ); ?>" <?php selected( (int) $values['catalog_columns'], $number ); ?>><?php echo esc_html( (string) $number ); ?></option><?php endforeach; ?></select>
							<p class="description"><?php esc_html_e( 'Tablets show up to 4.', 'wp-mangaverse' ); ?></p>
						</div>
						<div class="mv-field">
							<label for="mv-columns-phone"><?php esc_html_e( 'Columns on phones', 'wp-mangaverse' ); ?></label>
							<select id="mv-columns-phone" name="catalog_columns_phone"><?php foreach ( range( 1, 3 ) as $number ) : ?><option value="<?php echo esc_attr( (string) $number ); ?>" <?php selected( (int) $values['catalog_columns_phone'], $number ); ?>><?php echo esc_html( (string) $number ); ?></option><?php endforeach; ?></select>
						</div>
					</div>
				</section>

				<section class="mv-card">
					<h2><?php esc_html_e( 'Reader library', 'wp-mangaverse' ); ?></h2>
					<p><?php esc_html_e( 'A page where readers continue where they left off and find their bookmarks. The catalog links to it.', 'wp-mangaverse' ); ?></p>
					<div class="mv-field">
						<label for="mv-library"><?php esc_html_e( 'Library page', 'wp-mangaverse' ); ?></label>
						<select id="mv-library" name="library_page">
							<option value="0"><?php esc_html_e( 'None', 'wp-mangaverse' ); ?></option>
							<option value="new"><?php esc_html_e( 'Create a new page for me', 'wp-mangaverse' ); ?></option>
							<?php foreach ( get_pages() as $page ) : ?><option value="<?php echo esc_attr( (string) $page->ID ); ?>" <?php selected( (int) $values['library_page'], $page->ID ); ?>><?php echo esc_html( $page->post_title ); ?></option><?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'If you choose your own page, add the “Manga library” block or [mangaverse_library] to it.', 'wp-mangaverse' ); ?><?php if ( $library = Library::url() ) : ?> <a href="<?php echo esc_url( $library ); ?>"><?php esc_html_e( 'View library', 'wp-mangaverse' ); ?></a><?php endif; ?></p>
					</div>
				</section>

				<section class="mv-card">
					<h2><?php esc_html_e( 'Coins and membership', 'wp-mangaverse' ); ?></h2>
					<p><?php esc_html_e( 'Readers buy coins with WooCommerce and spend them on single chapters or a membership that opens every locked chapter. Lock chapters under Manga → Chapters.', 'wp-mangaverse' ); ?></p>
					<?php if ( ! WooCommerce::is_active() ) : ?>
						<p class="mv-note"><?php esc_html_e( 'Install and activate WooCommerce to sell coins.', 'wp-mangaverse' ); ?></p>
					<?php elseif ( ! WooCommerce::packs() ) : ?>
						<p class="mv-note"><?php esc_html_e( 'You have no coin packs yet. Add a product and fill in “Manga coins” under Product data, or let us add three to start with:', 'wp-mangaverse' ); ?> <button type="submit" class="button" form="mv-packs" name="mangaverse_demo" value="packs"><?php esc_html_e( 'Add coin packs', 'wp-mangaverse' ); ?></button></p>
					<?php else : ?>
						<ul class="mv-packs"><?php foreach ( WooCommerce::packs() as $pack ) : ?><li><a href="<?php echo esc_url( (string) get_edit_post_link( $pack->get_id() ) ); ?>"><?php echo esc_html( $pack->get_name() ); ?></a> <?php echo wp_kses_post( $pack->get_price_html() ); ?></li><?php endforeach; ?></ul>
					<?php endif; ?>
					<div class="mv-fields">
						<div class="mv-field">
							<label for="mv-member-price"><?php esc_html_e( 'Membership price in coins', 'wp-mangaverse' ); ?></label>
							<input type="number" id="mv-member-price" name="membership_price" min="0" max="1000000" value="<?php echo esc_attr( (string) $values['membership_price'] ); ?>">
							<p class="description"><?php esc_html_e( '0 turns membership off. Current members keep theirs until it ends.', 'wp-mangaverse' ); ?></p>
						</div>
						<div class="mv-field">
							<label for="mv-member-days"><?php esc_html_e( 'Membership length in days', 'wp-mangaverse' ); ?></label>
							<input type="number" id="mv-member-days" name="membership_days" min="1" max="3650" value="<?php echo esc_attr( (string) $values['membership_days'] ); ?>">
						</div>
						<div class="mv-field mv-field--wide">
							<label for="mv-coins-page"><?php esc_html_e( 'Coins page', 'wp-mangaverse' ); ?></label>
							<select id="mv-coins-page" name="coins_page">
								<option value="0"><?php esc_html_e( 'None', 'wp-mangaverse' ); ?></option>
								<option value="new"><?php esc_html_e( 'Create a new page for me', 'wp-mangaverse' ); ?></option>
								<?php foreach ( get_pages() as $page ) : ?><option value="<?php echo esc_attr( (string) $page->ID ); ?>" <?php selected( (int) $values['coins_page'], $page->ID ); ?>><?php echo esc_html( $page->post_title ); ?></option><?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'Shows balance, membership, coin packs and history. On your own page, use the “Manga coins” block or [mangaverse_coins].', 'wp-mangaverse' ); ?></p>
						</div>
					</div>
				</section>

				<section class="mv-card">
					<h2><?php esc_html_e( 'Page images', 'wp-mangaverse' ); ?></h2>
					<p><?php esc_html_e( 'Used when a chapter is uploaded. Chapters already on your site don’t change.', 'wp-mangaverse' ); ?></p>
					<fieldset class="mv-field">
						<legend><?php esc_html_e( 'Convert to', 'wp-mangaverse' ); ?></legend>
						<div class="mv-choices">
							<?php foreach ( $formats as $value => [ $label, $help, $available ] ) : ?>
								<label><input type="radio" name="image_format" value="<?php echo esc_attr( $value ); ?>" <?php checked( $values['image_format'], $value ); ?> <?php disabled( ! $available && $values['image_format'] !== $value ); ?>> <?php echo esc_html( $label ); ?><small><?php echo esc_html( $help ); ?></small></label>
							<?php endforeach; ?>
						</div>
					</fieldset>
					<div class="mv-fields">
						<div class="mv-field">
							<label for="mv-quality"><?php esc_html_e( 'Quality', 'wp-mangaverse' ); ?></label>
							<input type="number" id="mv-quality" name="image_quality" min="40" max="100" value="<?php echo esc_attr( (string) $values['image_quality'] ); ?>">
							<p class="description"><?php esc_html_e( '40 to 100. Higher looks better but loads slower; 82 suits most comics.', 'wp-mangaverse' ); ?></p>
						</div>
						<div class="mv-field">
							<label for="mv-max"><?php esc_html_e( 'Largest size, in pixels', 'wp-mangaverse' ); ?></label>
							<input type="number" id="mv-max" name="image_max_dimension" min="800" max="8000" value="<?php echo esc_attr( (string) $values['image_max_dimension'] ); ?>">
							<p class="description"><?php esc_html_e( 'Bigger pages are shrunk to fit. Long webtoon strips are split at this height instead.', 'wp-mangaverse' ); ?></p>
						</div>
						<div class="mv-field">
							<label for="mv-batch"><?php esc_html_e( 'Chapters processed per run', 'wp-mangaverse' ); ?></label>
							<input type="number" id="mv-batch" name="queue_batch_size" min="1" max="20" value="<?php echo esc_attr( (string) $values['queue_batch_size'] ); ?>">
							<p class="description"><?php esc_html_e( 'Lower this if uploads slow your site down.', 'wp-mangaverse' ); ?></p>
						</div>
					</div>
				</section>

				<section class="mv-card">
					<h2><?php esc_html_e( 'Where images are stored', 'wp-mangaverse' ); ?></h2>
					<p><?php esc_html_e( 'New uploads go here. Existing chapters stay where they are and keep working.', 'wp-mangaverse' ); ?></p>
					<fieldset class="mv-field">
						<legend class="screen-reader-text"><?php esc_html_e( 'Storage', 'wp-mangaverse' ); ?></legend>
						<div class="mv-choices">
							<?php foreach ( $drivers as $value => [ $label, $help ] ) : ?>
								<label><input type="radio" name="storage_driver" value="<?php echo esc_attr( $value ); ?>" <?php checked( $values['storage_driver'], $value ); ?>> <?php echo esc_html( $label ); ?><small><?php echo esc_html( $help ); ?></small></label>
							<?php endforeach; ?>
						</div>
					</fieldset>
					<?php foreach ( self::driver_fields() as $driver => $fields ) : ?>
						<div data-driver="<?php echo esc_attr( $driver ); ?>">
							<?php if ( ! empty( $stored[ $driver ] ) ) : ?>
								<p class="mv-note"><?php echo esc_html( sprintf( /* translators: %d: number of chapters. */ _n( '%d chapter is stored here. If you switch to a different bucket or zone, its pages stop loading.', '%d chapters are stored here. If you switch to a different bucket or zone, their pages stop loading.', (int) $stored[ $driver ], 'wp-mangaverse' ), (int) $stored[ $driver ] ) ); ?></p>
							<?php endif; ?>
							<div class="mv-fields">
								<?php foreach ( $fields as $key => [ $label, $help ] ) : ?>
									<div class="mv-field<?php echo in_array( $key, self::URLS, true ) ? ' mv-field--wide' : ''; ?>">
										<label for="mv-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label>
										<?php self::render_input( $key, (string) $values[ $key ], '' !== (string) $current[ $key ] ); ?>
										<?php if ( $help ) : ?><p class="description"><?php echo esc_html( $help ); ?></p><?php endif; ?>
									</div>
								<?php endforeach; ?>
								<?php if ( 's3' === $driver ) : ?>
									<div class="mv-field mv-field--wide"><label class="mv-check"><input type="checkbox" name="s3_force_path_style" value="1" <?php checked( (bool) $values['s3_force_path_style'] ); ?>> <?php esc_html_e( 'Put the bucket name in the path (leave on unless your service says otherwise)', 'wp-mangaverse' ); ?></label></div>
								<?php endif; ?>
							</div>
						</div>
					<?php endforeach; ?>
				</section>

				<section class="mv-card">
					<h2><?php esc_html_e( 'If you delete this plugin', 'wp-mangaverse' ); ?></h2>
					<div class="mv-field">
						<label class="mv-check"><input type="checkbox" name="delete_data" value="1" <?php checked( null === self::$submitted ? (bool) get_option( self::UNINSTALL_OPTION ) : ! empty( $_POST['delete_data'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing ?>> <?php esc_html_e( 'Also delete all series, chapters, page images on this server, bookmarks and reading history', 'wp-mangaverse' ); ?></label>
						<p class="description"><?php esc_html_e( 'Off by default, so reinstalling brings everything back. Deactivating never deletes anything.', 'wp-mangaverse' ); ?></p>
					</div>
				</section>

				<div class="mv-submit">
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Save settings', 'wp-mangaverse' ); ?></button>
					<button type="submit" class="button" name="test" value="1"><?php esc_html_e( 'Save and test storage', 'wp-mangaverse' ); ?></button>
				</div>
			</form>
			<form id="mv-packs" method="post" action="<?php echo esc_url( self::url() ); ?>"><?php wp_nonce_field( 'mangaverse_demo' ); ?></form>
			<?php self::render_demo(); ?>
		</div>
		<?php
	}

	private static function render_demo(): void {
		$installed = count( DemoImporter::series_ids() );
		$orphans   = count( SeriesCleaner::orphans() );
		?>
		<?php if ( $orphans ) : ?>
		<section class="mv-card mv-demo">
			<h2><?php esc_html_e( 'Leftover chapters', 'wp-mangaverse' ); ?></h2>
			<p><?php echo esc_html( sprintf( /* translators: %d: number of series. */ _n( '%d series was deleted, but its chapters and images are still stored. Nobody can open them.', '%d series were deleted, but their chapters and images are still stored. Nobody can open them.', $orphans, 'wp-mangaverse' ), $orphans ) ); ?></p>
			<form method="post" action="<?php echo esc_url( self::url() ); ?>">
				<?php wp_nonce_field( 'mangaverse_demo' ); ?>
				<button type="submit" class="button" name="mangaverse_demo" value="clean"><?php esc_html_e( 'Remove leftovers', 'wp-mangaverse' ); ?></button>
			</form>
		</section>
		<?php endif; ?>
		<section class="mv-card mv-demo" id="mv-demo">
			<h2><?php esc_html_e( 'Demo content', 'wp-mangaverse' ); ?></h2>
			<p><?php esc_html_e( 'Fill your site with five original series to see how everything looks. Each has a cover, synopsis, genres, credits and five illustrated chapters.', 'wp-mangaverse' ); ?></p>
			<div class="mv-demo__covers">
				<?php foreach ( array( 'ember-court', 'rooftop-signal', 'tidebound', 'the-second-bell', 'iron-orchard' ) as $slug ) : ?>
					<img src="<?php echo esc_url( WP_MANGAVERSE_URL . 'assets/demo/' . $slug . '/cover.webp' ); ?>" alt="" loading="lazy" width="800" height="1200">
				<?php endforeach; ?>
			</div>
			<form method="post" action="<?php echo esc_url( self::url() ); ?>">
				<?php wp_nonce_field( 'mangaverse_demo' ); ?>
				<?php if ( $installed < 5 ) : ?>
					<div class="mv-submit"><button type="submit" class="button button-primary" name="mangaverse_demo" value="import"><?php $installed ? esc_html_e( 'Add missing demo series', 'wp-mangaverse' ) : esc_html_e( 'Add demo content', 'wp-mangaverse' ); ?></button></div>
				<?php endif; ?>
				<?php if ( $installed ) : ?>
					<div class="mv-submit"><a class="button" href="<?php echo esc_url( (string) get_post_type_archive_link( PostTypes::POST_TYPE ) ); ?>"><?php esc_html_e( 'View on site', 'wp-mangaverse' ); ?></a></div>
					<details class="mv-advanced">
						<summary><?php esc_html_e( 'Remove demo content', 'wp-mangaverse' ); ?></summary>
						<p><?php esc_html_e( 'This permanently deletes the demo series, including any changes you made to them. Your own series are not touched.', 'wp-mangaverse' ); ?></p>
						<button type="submit" class="button button-primary mv-danger" name="mangaverse_demo" value="remove"><?php esc_html_e( 'Remove demo content', 'wp-mangaverse' ); ?></button>
					</details>
				<?php endif; ?>
			</form>
		</section>
		<?php
	}

	private static function render_input( string $key, string $value, bool $saved ): void {
		$id = 'mv-' . $key;
		if ( 'bunny_region' === $key ) {
			$names = array(
				'de'  => __( 'Frankfurt', 'wp-mangaverse' ),
				'uk'  => __( 'London', 'wp-mangaverse' ),
				'se'  => __( 'Stockholm', 'wp-mangaverse' ),
				'ny'  => __( 'New York', 'wp-mangaverse' ),
				'la'  => __( 'Los Angeles', 'wp-mangaverse' ),
				'br'  => __( 'São Paulo', 'wp-mangaverse' ),
				'sg'  => __( 'Singapore', 'wp-mangaverse' ),
				'syd' => __( 'Sydney', 'wp-mangaverse' ),
				'jh'  => __( 'Johannesburg', 'wp-mangaverse' ),
			);
			printf( '<select id="%s" name="%s">', esc_attr( $id ), esc_attr( $key ) );
			foreach ( $names as $code => $name ) {
				printf( '<option value="%s"%s>%s</option>', esc_attr( $code ), selected( $value, $code, false ), esc_html( $name ) );
			}
			echo '</select>';
			return;
		}
		if ( in_array( $key, self::SECRETS, true ) ) {
			printf( '<input type="password" id="%s" name="%s" value="" autocomplete="new-password" placeholder="%s">', esc_attr( $id ), esc_attr( $key ), esc_attr( $saved ? __( 'Saved. Leave empty to keep it.', 'wp-mangaverse' ) : '' ) );
			return;
		}
		printf( '<input type="%s" id="%s" name="%s" value="%s" autocomplete="off" spellcheck="false">', in_array( $key, self::URLS, true ) ? 'url' : 'text', esc_attr( $id ), esc_attr( $key ), esc_attr( $value ) );
	}
}
