<?php
/**
 * Manga → Chapters: list, edit and delete uploaded chapters.
 *
 * @package WP_Mangaverse
 */

namespace WP_Mangaverse\Admin;

use WP_Mangaverse\Core\Capabilities;
use WP_Mangaverse\Core\ChapterEditor;
use WP_Mangaverse\Core\PostTypes;
use WP_Mangaverse\Core\RewriteRules;
use WP_Mangaverse\Database\Tables;
use WP_Mangaverse\Storage\StorageManager;

defined( 'ABSPATH' ) || exit;

final class ChapterManager {

	public const PAGE_SLUG = 'mangaverse-chapters';

	private static string $error = '';

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_menu' ) );
		add_filter( 'post_row_actions', array( self::class, 'series_action' ), 10, 2 );
	}

	public static function add_menu(): void {
		$hook = add_submenu_page( 'edit.php?post_type=' . PostTypes::POST_TYPE, __( 'Chapters', 'wp-mangaverse' ), __( 'Chapters', 'wp-mangaverse' ), Capabilities::UPLOAD_CHAPTERS, self::PAGE_SLUG, array( self::class, 'render' ) );
		if ( $hook ) {
			add_action( 'load-' . $hook, array( self::class, 'handle' ) );
		}
	}

	public static function url( array $args = array() ): string {
		return admin_url( 'edit.php?' . http_build_query( array( 'post_type' => PostTypes::POST_TYPE, 'page' => self::PAGE_SLUG ) + $args ) );
	}

	/** Adds "Chapters" under each title in the series list. */
	public static function series_action( array $actions, \WP_Post $post ): array {
		if ( PostTypes::POST_TYPE === $post->post_type && 'trash' !== $post->post_status && current_user_can( Capabilities::UPLOAD_CHAPTERS ) && current_user_can( 'edit_post', $post->ID ) ) {
			$actions['mangaverse_chapters'] = sprintf( '<a href="%s">%s</a>', esc_url( self::url( array( 'series_id' => $post->ID ) ) ), esc_html__( 'Chapters', 'wp-mangaverse' ) );
		}
		return $actions;
	}

	/** @return \WP_Post[] */
	public static function editable_series(): array {
		$series = get_posts( array( 'post_type' => PostTypes::POST_TYPE, 'post_status' => 'any', 'posts_per_page' => -1, 'orderby' => 'title', 'order' => 'ASC' ) );
		return array_filter( $series, static fn( \WP_Post $post ): bool => current_user_can( 'edit_post', $post->ID ) );
	}

	public static function name( object $chapter ): string {
		/* translators: %s: chapter number. */
		$name = sprintf( __( 'Chapter %s', 'wp-mangaverse' ), rtrim( rtrim( $chapter->chapter_number, '0' ), '.' ) );
		return $chapter->title ? $name . ' — ' . $chapter->title : $name;
	}

	private static function action(): string {
		foreach ( array( 'action', 'action2' ) as $key ) {
			$value = $_REQUEST[ $key ] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( is_string( $value ) && '' !== $value && '-1' !== $value ) {
				return sanitize_key( $value );
			}
		}
		return '';
	}

	/** @return int[] */
	private static function ids(): array {
		return array_slice( array_values( array_unique( array_filter( array_map( 'absint', (array) ( $_REQUEST['chapters'] ?? array() ) ) ) ) ), 0, 100 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	/** Runs before output, so successful changes can redirect. */
	public static function handle(): void {
		wp_enqueue_style( 'mangaverse-upload', WP_MANGAVERSE_URL . 'assets/build/admin-upload.css', array( 'dashicons' ), (string) filemtime( WP_MANGAVERSE_DIR . 'assets/build/admin-upload.css' ) );
		$action = self::action();
		$post   = 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' );

		if ( 'edit' === $action && $post ) {
			$id = absint( $_REQUEST['chapter'] ?? 0 );
			check_admin_referer( 'mangaverse_edit_chapter_' . $id );
			$result = ChapterEditor::update( $id, self::submitted() );
			if ( is_wp_error( $result ) ) {
				self::$error = $result->get_error_message();
				return;
			}
			self::redirect( array( 'action' => 'edit', 'chapter' => $id, 'done' => 'saved' ) );
		}

		if ( in_array( $action, array( 'publish', 'draft' ), true ) && self::ids() ) {
			check_admin_referer( 'bulk-chapters' );
			$status = 'publish' === $action ? 'published' : 'draft';
			$count  = $failed = 0;
			foreach ( self::ids() as $id ) {
				is_wp_error( ChapterEditor::update( $id, array( 'status' => $status ) ) ) ? $failed++ : $count++;
			}
			self::redirect( array( 'done' => 'updated', 'count' => $count, 'failed' => $failed ) );
		}

		if ( 'delete' === $action && $post ) {
			check_admin_referer( 'mangaverse_delete_chapters' );
			$count = $failed = $files = 0;
			foreach ( self::ids() as $id ) {
				$result = ChapterEditor::delete( $id );
				if ( is_wp_error( $result ) ) {
					$failed++;
				} else {
					$count++;
					$files += $result;
				}
			}
			self::redirect( array( 'done' => 'deleted', 'count' => $count, 'failed' => $failed, 'files' => $files ) );
		}
	}

	private static function redirect( array $args ): void {
		wp_safe_redirect( self::url( array_filter( $args + array( 'series_id' => absint( $_REQUEST['series_id'] ?? 0 ) ) ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		exit;
	}

	/** Submitted edit form, without fields this user was not offered. */
	private static function submitted(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in handle().
		$values = array();
		foreach ( array( 'chapter_number', 'volume_number', 'title', 'slug', 'status', 'release_date' ) as $field ) {
			if ( isset( $_POST[ $field ] ) && is_scalar( $_POST[ $field ] ) ) {
				$values[ $field ] = wp_unslash( (string) $_POST[ $field ] );
			}
		}
		if ( current_user_can( Capabilities::MANAGE_CHAPTERS ) ) {
			$values['is_locked']  = empty( $_POST['is_locked'] ) ? 0 : 1;
			$values['coin_price'] = absint( $_POST['coin_price'] ?? 0 );
		}
		// phpcs:enable
		return $values;
	}

	public static function render(): void {
		if ( ! current_user_can( Capabilities::UPLOAD_CHAPTERS ) ) {
			wp_die( esc_html__( 'You do not have permission to manage chapters.', 'wp-mangaverse' ) );
		}
		$action = self::action();
		if ( 'edit' === $action ) {
			self::render_edit( absint( $_REQUEST['chapter'] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		} elseif ( 'delete' === $action && self::ids() ) {
			self::render_delete();
		} else {
			self::render_list();
		}
	}

	private static function notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$done   = sanitize_key( $_GET['done'] ?? '' );
		$count  = absint( $_GET['count'] ?? 0 );
		$failed = absint( $_GET['failed'] ?? 0 );
		$files  = absint( $_GET['files'] ?? 0 );
		// phpcs:enable
		$messages = array(
			'saved'   => __( 'Chapter saved.', 'wp-mangaverse' ),
			/* translators: %d: number of chapters. */
			'updated' => sprintf( _n( '%d chapter updated.', '%d chapters updated.', $count, 'wp-mangaverse' ), $count ),
			/* translators: %d: number of chapters. */
			'deleted' => sprintf( _n( '%d chapter deleted.', '%d chapters deleted.', $count, 'wp-mangaverse' ), $count ),
		);
		if ( isset( $messages[ $done ] ) && ( 'saved' === $done || $count ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $messages[ $done ] ) . '</p></div>';
		}
		if ( $failed ) {
			/* translators: %d: number of chapters. */
			echo '<div class="notice notice-error"><p>' . esc_html( sprintf( _n( '%d chapter could not be changed. You may not have permission.', '%d chapters could not be changed. You may not have permission.', $failed, 'wp-mangaverse' ), $failed ) ) . '</p></div>';
		}
		if ( $files ) {
			/* translators: %d: number of files. */
			echo '<div class="notice notice-warning"><p>' . esc_html( sprintf( _n( '%d image file could not be removed from storage.', '%d image files could not be removed from storage.', $files, 'wp-mangaverse' ), $files ) ) . '</p></div>';
		}
	}

	private static function render_list(): void {
		require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
		$table = new ChapterTable();
		$table->prepare_items();
		$series = absint( $_GET['series_id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		?>
		<div class="wrap mv-chapters">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Chapters', 'wp-mangaverse' ); ?></h1>
			<a class="page-title-action" href="<?php echo esc_url( add_query_arg( array_filter( array( 'page' => BulkUploader::PAGE_SLUG, 'series_id' => $series ) ), admin_url( 'edit.php?post_type=' . PostTypes::POST_TYPE ) ) ); ?>"><?php esc_html_e( 'Upload chapter', 'wp-mangaverse' ); ?></a>
			<hr class="wp-header-end">
			<?php self::notice(); ?>
			<?php $table->views(); ?>
			<form method="get" action="<?php echo esc_url( admin_url( 'edit.php' ) ); ?>">
				<input type="hidden" name="post_type" value="<?php echo esc_attr( PostTypes::POST_TYPE ); ?>">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE_SLUG ); ?>">
				<?php $table->search_box( __( 'Search chapters', 'wp-mangaverse' ), 'mv-chapters' ); ?>
				<?php $table->display(); ?>
			</form>
		</div>
		<?php
	}

	private static function render_delete(): void {
		$chapters = array_filter( array_map( array( ChapterEditor::class, 'get' ), self::ids() ), static fn( ?object $chapter ): bool => $chapter && ChapterEditor::can_edit( $chapter ) && ChapterEditor::can_change_status( $chapter ) );
		if ( ! $chapters ) {
			wp_die( esc_html__( 'You are not allowed to delete these chapters.', 'wp-mangaverse' ) );
		}
		?>
		<div class="wrap mv-upload">
			<h1><?php echo esc_html( _n( 'Delete this chapter?', 'Delete these chapters?', count( $chapters ), 'wp-mangaverse' ) ); ?></h1>
			<form class="mv-card mv-confirm" method="post" action="<?php echo esc_url( self::url() ); ?>">
				<?php wp_nonce_field( 'mangaverse_delete_chapters' ); ?>
				<input type="hidden" name="action" value="delete">
				<ul>
					<?php foreach ( $chapters as $chapter ) : ?>
						<li><input type="hidden" name="chapters[]" value="<?php echo esc_attr( $chapter->id ); ?>"><strong><?php echo esc_html( get_the_title( (int) $chapter->series_id ) ); ?></strong>, <?php echo esc_html( self::name( $chapter ) ); ?> <span>(<?php echo esc_html( sprintf( /* translators: %d: number of pages. */ _n( '%d page', '%d pages', (int) $chapter->page_count, 'wp-mangaverse' ), (int) $chapter->page_count ) ); ?>)</span></li>
					<?php endforeach; ?>
				</ul>
				<p><?php esc_html_e( 'The page images and readers’ bookmarks are deleted too. This cannot be undone.', 'wp-mangaverse' ); ?></p>
				<div class="mv-submit">
					<button type="submit" class="button button-primary mv-danger"><?php esc_html_e( 'Delete permanently', 'wp-mangaverse' ); ?></button>
					<a class="button" href="<?php echo esc_url( self::url() ); ?>"><?php esc_html_e( 'Cancel', 'wp-mangaverse' ); ?></a>
				</div>
			</form>
		</div>
		<?php
	}

	private static function render_edit( int $id ): void {
		$chapter = ChapterEditor::get( $id );
		if ( ! $chapter || ! ChapterEditor::can_edit( $chapter ) ) {
			wp_die( esc_html__( 'You are not allowed to edit this chapter.', 'wp-mangaverse' ) );
		}
		$trim   = static fn( $number ): string => rtrim( rtrim( (string) $number, '0' ), '.' ) ?: '0';
		$values = array(
			'chapter_number' => $trim( $chapter->chapter_number ),
			'volume_number'  => $trim( $chapter->volume_number ),
			'title'          => (string) $chapter->title,
			'slug'           => urldecode( $chapter->slug ),
			'status'         => $chapter->status,
			'release_date'   => $chapter->release_date ? get_date_from_gmt( $chapter->release_date, 'Y-m-d\TH:i' ) : '',
			'is_locked'      => (int) $chapter->is_locked,
			'coin_price'     => (int) $chapter->coin_price,
		);
		if ( self::$error ) {
			$values = array_merge( $values, self::submitted() );
		}
		$series_url = get_permalink( (int) $chapter->series_id );
		$public     = 'published' === $chapter->status && 'publish' === get_post_status( (int) $chapter->series_id );
		$help       = array(
			'published' => __( 'Readers can see it', 'wp-mangaverse' ),
			'scheduled' => __( 'Goes live on a date', 'wp-mangaverse' ),
			'draft'     => __( 'Hidden while you prepare it', 'wp-mangaverse' ),
			'private'   => __( 'Taken off the site', 'wp-mangaverse' ),
		);
		$options    = ChapterEditor::status_labels();
		if ( ! ChapterEditor::can_change_status( $chapter ) ) {
			$options = array( 'private' => $options['private'] );
		} elseif ( ! current_user_can( Capabilities::TAKEDOWN ) ) {
			unset( $options['private'] );
		}
		?>
		<div class="wrap mv-upload">
			<h1><?php echo esc_html( self::name( $chapter ) ); ?></h1>
			<hr class="wp-header-end">
			<p class="mv-upload__intro"><a href="<?php echo esc_url( self::url( array( 'series_id' => (int) $chapter->series_id ) ) ); ?>">&larr; <?php echo esc_html( sprintf( /* translators: %s: series title. */ __( 'All chapters of %s', 'wp-mangaverse' ), html_entity_decode( get_the_title( (int) $chapter->series_id ), ENT_QUOTES, 'UTF-8' ) ) ); ?></a></p>
			<?php self::notice(); ?>
			<?php if ( self::$error ) : ?><div class="notice notice-error" role="alert"><p><?php echo esc_html( self::$error ); ?></p></div><?php endif; ?>
			<div class="mv-upload__layout">
				<form class="mv-card mv-edit" method="post" action="<?php echo esc_url( self::url( array( 'action' => 'edit', 'chapter' => $id ) ) ); ?>">
					<?php wp_nonce_field( 'mangaverse_edit_chapter_' . $id ); ?>
					<div class="mv-fields">
						<div class="mv-field">
							<label for="mv-number"><?php esc_html_e( 'Chapter number', 'wp-mangaverse' ); ?></label>
							<input type="text" name="chapter_number" id="mv-number" inputmode="decimal" required pattern="[0-9]{1,4}(\.[0-9]{1,2})?" title="<?php esc_attr_e( 'A number such as 5 or 5.5', 'wp-mangaverse' ); ?>" value="<?php echo esc_attr( $values['chapter_number'] ); ?>">
						</div>
						<div class="mv-field">
							<label for="mv-volume"><?php esc_html_e( 'Volume number', 'wp-mangaverse' ); ?></label>
							<input type="text" name="volume_number" id="mv-volume" inputmode="decimal" required pattern="[0-9]{1,4}(\.[0-9]{1,2})?" value="<?php echo esc_attr( $values['volume_number'] ); ?>">
						</div>
						<div class="mv-field mv-field--wide">
							<label for="mv-title"><?php esc_html_e( 'Title (optional)', 'wp-mangaverse' ); ?></label>
							<input type="text" name="title" id="mv-title" maxlength="255" value="<?php echo esc_attr( $values['title'] ); ?>">
						</div>
						<div class="mv-field mv-field--wide">
							<label for="mv-slug"><?php esc_html_e( 'URL name', 'wp-mangaverse' ); ?></label>
							<input type="text" name="slug" id="mv-slug" value="<?php echo esc_attr( $values['slug'] ); ?>">
							<p class="description"><?php echo esc_html( sprintf( /* translators: %s: series address. */ __( 'The last part of the address, after %s. Changing it breaks links people already shared.', 'wp-mangaverse' ), $series_url ) ); ?></p>
						</div>
						<fieldset class="mv-field mv-field--wide">
							<legend><?php esc_html_e( 'Status', 'wp-mangaverse' ); ?></legend>
							<div class="mv-choices">
								<?php foreach ( $options as $value => $label ) : ?>
									<label><input type="radio" name="status" value="<?php echo esc_attr( $value ); ?>" <?php checked( $values['status'], $value ); ?>> <?php echo esc_html( $label ); ?><small><?php echo esc_html( $help[ $value ] ); ?></small></label>
								<?php endforeach; ?>
							</div>
							<?php if ( ! ChapterEditor::can_change_status( $chapter ) ) : ?><p class="description"><?php esc_html_e( 'An editor took this chapter down. Ask them to bring it back.', 'wp-mangaverse' ); ?></p><?php endif; ?>
						</fieldset>
						<div class="mv-field" data-release>
							<label for="mv-release"><?php esc_html_e( 'Release date and time', 'wp-mangaverse' ); ?></label>
							<input type="datetime-local" name="release_date" id="mv-release" value="<?php echo esc_attr( $values['release_date'] ); ?>">
							<p class="description"><?php echo esc_html( sprintf( /* translators: %s: site timezone. */ __( 'Site time (%s).', 'wp-mangaverse' ), wp_timezone_string() ) ); ?></p>
						</div>
						<?php if ( current_user_can( Capabilities::MANAGE_CHAPTERS ) ) : ?>
						<fieldset class="mv-field mv-field--wide">
							<legend><?php esc_html_e( 'Access', 'wp-mangaverse' ); ?></legend>
							<label class="mv-check"><input type="checkbox" name="is_locked" value="1" <?php checked( $values['is_locked'], 1 ); ?>> <?php esc_html_e( 'Lock this chapter', 'wp-mangaverse' ); ?></label>
							<p class="description"><?php esc_html_e( 'Readers see it in the list but cannot open it. Unlocking with coins is not available yet.', 'wp-mangaverse' ); ?></p>
							<div class="mv-price"><label for="mv-price"><?php esc_html_e( 'Price in coins', 'wp-mangaverse' ); ?></label><input type="number" name="coin_price" id="mv-price" min="0" max="1000000" value="<?php echo esc_attr( (string) $values['coin_price'] ); ?>"></div>
						</fieldset>
						<?php endif; ?>
					</div>
					<div class="mv-submit"><button type="submit" class="button button-primary"><?php esc_html_e( 'Save changes', 'wp-mangaverse' ); ?></button></div>
				</form>
				<aside class="mv-card mv-guide">
					<?php if ( $cover = self::first_page( $chapter ) ) : ?><img class="mv-preview" src="<?php echo esc_url( $cover ); ?>" alt="<?php esc_attr_e( 'First page', 'wp-mangaverse' ); ?>"><?php endif; ?>
					<p><?php echo esc_html( sprintf( /* translators: %d: number of pages. */ _n( '%d page', '%d pages', (int) $chapter->page_count, 'wp-mangaverse' ), (int) $chapter->page_count ) ); ?></p>
					<?php if ( $public ) : ?><p><a class="button" href="<?php echo esc_url( RewriteRules::chapter_url( (int) $chapter->series_id, $chapter->slug ) ); ?>"><?php esc_html_e( 'View chapter', 'wp-mangaverse' ); ?></a></p><?php endif; ?>
					<?php if ( ChapterEditor::can_change_status( $chapter ) ) : ?><p><a class="mv-delete" href="<?php echo esc_url( self::url( array( 'action' => 'delete', 'chapters' => array( $id ) ) ) ); ?>"><?php esc_html_e( 'Delete chapter', 'wp-mangaverse' ); ?></a></p><?php endif; ?>
				</aside>
			</div>
		</div>
		<?php
	}

	private static function first_page( object $chapter ): string {
		global $wpdb;
		$table = Tables::name( Tables::PAGES );
		$key   = $wpdb->get_var( $wpdb->prepare( "SELECT object_key FROM {$table} WHERE chapter_id = %d ORDER BY page_index ASC LIMIT 1", (int) $chapter->id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		try {
			return $key ? StorageManager::instance()->driver( (string) $chapter->storage_driver )->url( $key ) : '';
		} catch ( \Throwable $error ) {
			return '';
		}
	}
}
