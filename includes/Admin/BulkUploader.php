<?php
/**
 * Admin bulk upload + job status (Phase 2.5).
 *
 * @package WP_Mangaverse
 */

namespace WP_Mangaverse\Admin;

use WP_Mangaverse\Core\Capabilities;
use WP_Mangaverse\Core\ChapterEditor;
use WP_Mangaverse\Media\ArchiveExtractor;
use WP_Mangaverse\Media\IngestionQueue;
use WP_Mangaverse\Settings;

defined( 'ABSPATH' ) || exit;

final class BulkUploader {

	const PAGE_SLUG = 'mangaverse-bulk-upload';

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_assets' ) );
		add_action( 'admin_post_mangaverse_enqueue_bulk', array( self::class, 'enqueue_bulk' ) );
		add_action( 'wp_ajax_mangaverse_queue_action', array( self::class, 'ajax_queue_action' ) );
		add_action( 'wp_ajax_mangaverse_jobs_list', array( self::class, 'ajax_jobs_list' ) );
	}

	public static function add_menu(): void {
		add_submenu_page(
			'edit.php?post_type=manga_series',
			__( 'Bulk Upload', 'wp-mangaverse' ),
			__( 'Bulk Upload', 'wp-mangaverse' ),
			'mangaverse_upload_chapters',
			self::PAGE_SLUG,
			array( self::class, 'render_page' )
		);
	}

	/** User ID to limit jobs to, or 0 when the user may manage everyone's. */
	private static function job_scope(): int {
		return current_user_can( Capabilities::EDIT_OTHERS_SERIES ) ? 0 : get_current_user_id();
	}

	/** Archive extensions this server can open. */
	private static function extensions(): array {
		$extractor = new ArchiveExtractor();
		return array_merge( $extractor->supports_zip() ? array( 'zip', 'cbz' ) : array(), $extractor->supports_rar() ? array( 'rar' ) : array() );
	}

	public static function enqueue_assets( string $hook ): void {
		if ( ! str_ends_with( $hook, '_page_' . self::PAGE_SLUG ) ) {
			return;
		}
		foreach ( array( 'css', 'js' ) as $type ) {
			$version[ $type ] = (string) filemtime( WP_MANGAVERSE_DIR . 'assets/build/admin-upload.' . $type );
		}
		wp_enqueue_style( 'mangaverse-upload', WP_MANGAVERSE_URL . 'assets/build/admin-upload.css', array( 'dashicons' ), $version['css'] );
		wp_enqueue_script( 'mangaverse-upload', WP_MANGAVERSE_URL . 'assets/build/admin-upload.js', array(), $version['js'], true );
		$config = array(
			'ajax'       => admin_url( 'admin-ajax.php' ),
			'nonce'      => wp_create_nonce( 'mangaverse_queue_action' ),
			'extensions' => self::extensions(),
			'maxBytes'   => wp_max_upload_size(),
			'text'       => array(
				/* translators: %s: file name. */
				'wrongType'  => __( '“%s” is not an accepted file. Put your page images in a ZIP or CBZ file first.', 'wp-mangaverse' ),
				/* translators: 1: file size, 2: size limit. */
				'tooLarge'   => __( 'This file is %1$s, but this site accepts up to %2$s.', 'wp-mangaverse' ),
				'change'     => __( 'click or drop to change', 'wp-mangaverse' ),
				/* translators: %s: percentage. */
				'uploading'  => __( 'Uploading… %s%', 'wp-mangaverse' ),
				'finishing'  => __( 'Finishing…', 'wp-mangaverse' ),
				'failed'     => __( 'The upload did not finish. Check your connection and try again.', 'wp-mangaverse' ),
				'retry'      => __( 'Retry', 'wp-mangaverse' ),
				'cancel'     => __( 'Cancel', 'wp-mangaverse' ),
				'view'       => __( 'View series', 'wp-mangaverse' ),
				'edit'       => __( 'Edit', 'wp-mangaverse' ),
				'none'       => __( 'Nothing uploaded yet. Your chapters will show up here.', 'wp-mangaverse' ),
				'listFailed' => __( 'Recent uploads could not be loaded.', 'wp-mangaverse' ),
				'status'     => array(
					'queued'    => __( 'Waiting', 'wp-mangaverse' ),
					'running'   => __( 'Processing', 'wp-mangaverse' ),
					'done'      => __( 'Done', 'wp-mangaverse' ),
					'failed'    => __( 'Failed', 'wp-mangaverse' ),
					'cancelled' => __( 'Cancelled', 'wp-mangaverse' ),
				),
			),
		);
		wp_add_inline_script( 'mangaverse-upload', 'window.mangaverseUpload = ' . wp_json_encode( $config, JSON_HEX_TAG ) . ';', 'before' );
	}

	public static function render_page(): void {
		if ( ! current_user_can( 'mangaverse_upload_chapters' ) ) {
			wp_die( esc_html__( 'You do not have permission to upload chapters.', 'wp-mangaverse' ) );
		}

		$series = get_posts(
			array(
				'post_type'      => 'manga_series',
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);
		// Only offer series this user may edit; enqueue_bulk() enforces the same rule.
		$series     = array_filter( $series, static fn( \WP_Post $post ): bool => current_user_can( 'edit_post', $post->ID ) );
		$selected   = absint( $_GET['series_id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$extensions = self::extensions();
		$max_size   = size_format( wp_max_upload_size() );
		$max_side   = (int) Settings::instance()->get( 'image_max_dimension', 2560 );
		?>
		<div class="wrap mv-upload">
			<h1><?php esc_html_e( 'Upload a chapter', 'wp-mangaverse' ); ?></h1>
			<hr class="wp-header-end">
			<p class="mv-upload__intro"><?php esc_html_e( 'Put one chapter’s page images in a ZIP or CBZ file and drop it below. The pages are processed in the background, so you can leave once the upload finishes.', 'wp-mangaverse' ); ?></p>
			<?php if ( ! empty( $_GET['enqueued'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Uploaded. Your chapter is being processed; follow it under Recent uploads.', 'wp-mangaverse' ); ?></p></div>
			<?php endif; ?>
			<?php if ( ! $extensions ) : ?>
				<div class="notice notice-error"><p><?php esc_html_e( 'This server cannot open archives. Ask your host to enable the PHP zip extension.', 'wp-mangaverse' ); ?></p></div>
			<?php endif; ?>

			<div class="mv-upload__layout">
				<?php if ( ! $series ) : ?>
					<div class="mv-card">
						<h2><?php esc_html_e( 'Create a series first', 'wp-mangaverse' ); ?></h2>
						<p><?php esc_html_e( 'Chapters belong to a series, and you don’t have one yet.', 'wp-mangaverse' ); ?></p>
						<p><a class="button button-primary" href="<?php echo esc_url( admin_url( 'post-new.php?post_type=manga_series' ) ); ?>"><?php esc_html_e( 'Add a series', 'wp-mangaverse' ); ?></a></p>
					</div>
				<?php else : ?>
				<form id="mv-upload-form" class="mv-card" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data">
					<input type="hidden" name="action" value="mangaverse_enqueue_bulk" />
					<?php wp_nonce_field( 'mangaverse_enqueue_bulk' ); ?>

					<label class="mv-drop">
						<span class="dashicons dashicons-upload" aria-hidden="true"></span>
						<strong><?php esc_html_e( 'Drop your chapter file here, or click to choose', 'wp-mangaverse' ); ?></strong>
						<span data-hint><?php echo esc_html( sprintf( /* translators: 1: file types, 2: size limit. */ __( '%1$s, up to %2$s', 'wp-mangaverse' ), strtoupper( implode( ', ', $extensions ) ), $max_size ) ); ?></span>
						<input type="file" name="archive" accept="<?php echo esc_attr( '.' . implode( ',.', $extensions ) ); ?>" required />
					</label>

					<div class="mv-fields">
						<div class="mv-field mv-field--wide">
							<label for="mv-series"><?php esc_html_e( 'Series', 'wp-mangaverse' ); ?></label>
							<select name="series_id" id="mv-series" required>
								<option value=""><?php esc_html_e( 'Choose a series', 'wp-mangaverse' ); ?></option>
								<?php foreach ( $series as $s ) : ?>
									<option value="<?php echo esc_attr( (string) $s->ID ); ?>" <?php selected( $selected, $s->ID ); ?>><?php echo esc_html( ( '' !== $s->post_title ? $s->post_title : sprintf( /* translators: %d: series ID. */ __( 'Untitled (%d)', 'wp-mangaverse' ), $s->ID ) ) . ( 'publish' === $s->post_status ? '' : ' — ' . ( get_post_status_object( $s->post_status )->label ?? $s->post_status ) ) ); ?></option>
								<?php endforeach; ?>
							</select>
						</div>
						<div class="mv-field">
							<label for="mv-number"><?php esc_html_e( 'Chapter number', 'wp-mangaverse' ); ?></label>
							<input type="text" name="chapter_number" id="mv-number" inputmode="decimal" required pattern="[0-9]{1,4}(\.[0-9]{1,2})?" title="<?php esc_attr_e( 'A number such as 5 or 5.5', 'wp-mangaverse' ); ?>" aria-describedby="mv-number-help" />
							<p class="description" id="mv-number-help"><?php esc_html_e( 'For example 5, or 5.5 for an extra.', 'wp-mangaverse' ); ?></p>
						</div>
						<div class="mv-field">
							<label for="mv-title"><?php esc_html_e( 'Chapter title (optional)', 'wp-mangaverse' ); ?></label>
							<input type="text" name="title" id="mv-title" maxlength="190" />
						</div>
						<fieldset class="mv-field mv-field--wide">
							<legend><?php esc_html_e( 'After processing', 'wp-mangaverse' ); ?></legend>
							<div class="mv-choices">
								<?php
								$choices = array(
									'published' => array( __( 'Published', 'wp-mangaverse' ), __( 'Readers see it right away', 'wp-mangaverse' ) ),
									'scheduled' => array( __( 'Scheduled', 'wp-mangaverse' ), __( 'Goes live on a date', 'wp-mangaverse' ) ),
									'draft'     => array( __( 'Draft', 'wp-mangaverse' ), __( 'Saved, hidden from readers', 'wp-mangaverse' ) ),
									'private'   => array( __( 'Private', 'wp-mangaverse' ), __( 'Kept off the site', 'wp-mangaverse' ) ),
								);
								if ( ! current_user_can( Capabilities::TAKEDOWN ) ) {
									unset( $choices['private'] );
								}
								foreach ( $choices as $value => [ $label, $help ] ) :
									?>
									<label><input type="radio" name="status" value="<?php echo esc_attr( $value ); ?>" <?php checked( 'published', $value ); ?> /> <?php echo esc_html( $label ); ?><small><?php echo esc_html( $help ); ?></small></label>
								<?php endforeach; ?>
							</div>
						</fieldset>
						<div class="mv-field" data-release>
							<label for="mv-release"><?php esc_html_e( 'Release date and time', 'wp-mangaverse' ); ?></label>
							<input type="datetime-local" name="release_date" id="mv-release" />
							<p class="description"><?php echo esc_html( sprintf( /* translators: %s: site timezone. */ __( 'Site time (%s). Only needed when scheduling.', 'wp-mangaverse' ), wp_timezone_string() ) ); ?></p>
						</div>
					</div>

					<details class="mv-advanced">
						<summary><?php esc_html_e( 'More options', 'wp-mangaverse' ); ?></summary>
						<div class="mv-fields">
							<div class="mv-field">
								<label for="mv-volume"><?php esc_html_e( 'Volume number', 'wp-mangaverse' ); ?></label>
								<input type="text" name="volume_number" id="mv-volume" inputmode="decimal" value="1" pattern="[0-9]{1,4}(\.[0-9]{1,2})?" />
							</div>
							<div class="mv-field mv-field--wide">
								<label><input type="checkbox" name="delete_archive" value="1" checked /> <?php esc_html_e( 'Delete the uploaded archive after its pages are processed', 'wp-mangaverse' ); ?></label>
							</div>
						</div>
					</details>

					<p class="mv-error" role="alert" hidden></p>
					<div class="mv-submit">
						<button type="submit" class="button button-primary"><?php esc_html_e( 'Upload chapter', 'wp-mangaverse' ); ?></button>
						<progress max="100" value="0" aria-label="<?php esc_attr_e( 'Upload progress', 'wp-mangaverse' ); ?>" hidden></progress>
						<span data-progress hidden></span>
					</div>
				</form>
				<?php endif; ?>

				<aside class="mv-card mv-guide" aria-labelledby="mv-guide-title">
					<h2 id="mv-guide-title"><?php esc_html_e( 'What you can upload', 'wp-mangaverse' ); ?></h2>
					<h3><?php esc_html_e( 'Chapter file', 'wp-mangaverse' ); ?></h3>
					<div class="mv-formats"><?php foreach ( $extensions as $extension ) : ?><code>.<?php echo esc_html( $extension ); ?></code> <?php endforeach; ?></div>
					<p><?php echo esc_html( sprintf( /* translators: %s: size limit. */ __( 'One file per chapter, up to %s.', 'wp-mangaverse' ), $max_size ) ); ?></p>

					<h3><?php esc_html_e( 'Images inside it', 'wp-mangaverse' ); ?></h3>
					<div class="mv-formats"><?php foreach ( array( 'jpg', 'png', 'webp', 'avif', 'gif' ) as $extension ) : ?><code>.<?php echo esc_html( $extension ); ?></code> <?php endforeach; ?></div>
					<?php if ( $max_side > 0 ) : ?>
						<p><?php echo esc_html( sprintf( /* translators: %d: pixels. */ __( 'Long webtoon strips are fine: they are split into pages automatically and read as one. Images over %d px are resized.', 'wp-mangaverse' ), $max_side ) ); ?></p>
					<?php endif; ?>

					<h3><?php esc_html_e( 'Name pages in reading order', 'wp-mangaverse' ); ?></h3>
					<pre>chapter-5.zip
├─ 001.jpg
├─ 002.jpg
└─ 003.jpg</pre>

					<h3><?php esc_html_e( 'Not accepted', 'wp-mangaverse' ); ?></h3>
					<ul class="is-no">
						<li><?php esc_html_e( 'PDF, EPUB, CBR or 7Z files', 'wp-mangaverse' ); ?></li>
						<?php if ( ! in_array( 'rar', $extensions, true ) ) : ?><li><?php esc_html_e( 'RAR files (not supported by this server)', 'wp-mangaverse' ); ?></li><?php endif; ?>
						<li><?php esc_html_e( 'Loose images outside an archive', 'wp-mangaverse' ); ?></li>
						<li><?php esc_html_e( 'Password-protected archives', 'wp-mangaverse' ); ?></li>
					</ul>
				</aside>
			</div>

			<section class="mv-card mv-jobs" aria-labelledby="mv-jobs-title">
				<div class="mv-jobs__head">
					<h2 id="mv-jobs-title"><?php esc_html_e( 'Recent uploads', 'wp-mangaverse' ); ?></h2>
					<button type="button" class="button mv-jobs__refresh"><?php esc_html_e( 'Refresh', 'wp-mangaverse' ); ?></button>
				</div>
				<ul class="mv-jobs__list"></ul>
				<p class="mv-jobs__empty"><?php esc_html_e( 'Loading…', 'wp-mangaverse' ); ?></p>
			</section>
		</div>
		<?php
	}

	/** One row of the recent-uploads list. */
	private static function describe_job( object $job ): array {
		$payload   = json_decode( (string) $job->payload, true );
		$series_id = (int) ( $payload['series_id'] ?? 0 );
		$number    = (string) ( $payload['chapter_number'] ?? '' );
		$series    = $series_id ? get_post( $series_id ) : null;
		$label     = $series && '' !== $number
			/* translators: 1: series title, 2: chapter number. */
			? sprintf( __( '%1$s, chapter %2$s', 'wp-mangaverse' ), html_entity_decode( get_the_title( $series ), ENT_QUOTES, 'UTF-8' ), $number )
			/* translators: %d: job ID. */
			: sprintf( __( 'Upload #%d', 'wp-mangaverse' ), $job->id );
		$result    = json_decode( (string) $job->result, true );
		$chapter   = 'done' === $job->status ? ChapterEditor::get( (int) ( $result['chapter_id'] ?? 0 ) ) : null;
		$time      = strtotime( ( $job->finished_at ?: $job->started_at ) . ' UTC' );
		return array(
			'id'       => (int) $job->id,
			'label'    => $label,
			'status'   => (string) $job->status,
			'progress' => (int) $job->progress,
			'message'  => (string) $job->message,
			/* translators: %s: time difference. */
			'when'     => ( $job->finished_at || $job->started_at ) && $time ? sprintf( __( '%s ago', 'wp-mangaverse' ), human_time_diff( $time ) ) : '',
			'edit'     => $chapter && ChapterEditor::can_edit( $chapter ) ? ChapterManager::url( array( 'action' => 'edit', 'chapter' => (int) $chapter->id ) ) : '',
			'url'      => $series && 'publish' === $series->post_status ? get_permalink( $series ) : '',
		);
	}

	public static function enqueue_bulk(): void {
		if ( ! current_user_can( 'mangaverse_upload_chapters' ) ) {
			wp_die( esc_html__( 'You do not have permission to upload chapters.', 'wp-mangaverse' ) );
		}

		check_admin_referer( 'mangaverse_enqueue_bulk' );

		$series_id      = (int) ( $_POST['series_id'] ?? 0 );
		$chapter_number = trim( (string) ( $_POST['chapter_number'] ?? '' ) );
		$title          = sanitize_text_field( wp_unslash( (string) ( $_POST['title'] ?? '' ) ) );
		$volume         = trim( (string) ( $_POST['volume_number'] ?? '1.00' ) );
		$status         = (string) ( $_POST['status'] ?? 'draft' );
		$release_date   = trim( (string) ( $_POST['release_date'] ?? '' ) );
		$delete_archive = ! empty( $_POST['delete_archive'] );

		if ( ! $series_id || 'manga_series' !== get_post_type( $series_id ) ) {
			wp_die( esc_html__( 'Please select a valid series.', 'wp-mangaverse' ) );
		}

		if ( ! current_user_can( 'edit_post', $series_id ) ) {
			wp_die( esc_html__( 'You can only upload chapters to series you are allowed to edit.', 'wp-mangaverse' ), '', array( 'response' => 403 ) );
		}

		if ( ! preg_match( '/^[0-9]{1,4}(?:\.[0-9]{1,2})?$/', $chapter_number ) ) {
			wp_die( esc_html__( 'Invalid chapter number format.', 'wp-mangaverse' ) );
		}

		if ( ! in_array( $status, array( 'draft', 'scheduled', 'published', 'private' ), true ) ) {
			wp_die( esc_html__( 'Invalid status.', 'wp-mangaverse' ) );
		}

		// Private is the takedown state, which only editors can lift again.
		if ( 'private' === $status && ! current_user_can( Capabilities::TAKEDOWN ) ) {
			wp_die( esc_html__( 'Only editors can make a chapter private.', 'wp-mangaverse' ), '', array( 'response' => 403 ) );
		}

		if ( 'scheduled' === $status && '' === $release_date ) {
			wp_die( esc_html__( 'Scheduled chapters require a release date.', 'wp-mangaverse' ) );
		}

		if ( ! preg_match( '/^[0-9]{1,4}(?:\.[0-9]{1,2})?$/', $volume ) ) {
			wp_die( esc_html__( 'Invalid volume number format.', 'wp-mangaverse' ) );
		}

		if ( in_array( $_FILES['archive']['error'] ?? 0, array( UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ), true ) ) {
			/* translators: %s: size limit. */
			wp_die( esc_html( sprintf( __( 'This file is larger than the %s this site accepts.', 'wp-mangaverse' ), size_format( wp_max_upload_size() ) ) ) );
		}

		if ( empty( $_FILES['archive']['name'] ) || UPLOAD_ERR_OK !== ( $_FILES['archive']['error'] ?? UPLOAD_ERR_NO_FILE ) ) {
			wp_die( esc_html__( 'Please upload an archive file.', 'wp-mangaverse' ) );
		}

		$file     = $_FILES['archive'];
		$ext      = strtolower( (string) pathinfo( $file['name'], PATHINFO_EXTENSION ) );
		$allowed  = self::extensions();

		if ( ! in_array( $ext, $allowed, true ) ) {
			wp_die( esc_html( sprintf( /* translators: %s: file types. */ __( 'This file type is not accepted. Use: %s.', 'wp-mangaverse' ), '.' . implode( ', .', $allowed ) ) ) );
		}

		$upload_dir = wp_upload_dir();
		$stage_dir  = trailingslashit( $upload_dir['basedir'] ) . 'manga-imports';

		if ( ! is_dir( $stage_dir ) && ! wp_mkdir_p( $stage_dir ) ) {
			wp_die( esc_html__( 'Could not create staging directory.', 'wp-mangaverse' ) );
		}

		$dest = $stage_dir . '/' . sprintf( 'mv-%d-%s.%s', get_current_user_id(), wp_generate_password( 8, false ), $ext );
		$moved = @move_uploaded_file( $file['tmp_name'], $dest ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_move_uploaded_file

		if ( false === $moved || ! is_file( $dest ) ) {
			wp_die( esc_html__( 'Archive could not be moved to staging.', 'wp-mangaverse' ) );
		}

		$payload = array(
			'series_id'      => $series_id,
			'chapter_number' => $chapter_number,
			'title'          => $title,
			'volume_number'  => $volume,
			'status'         => $status,
			'release_date'   => $release_date,
			'archive_path'   => $dest,
			'delete_archive' => $delete_archive,
		);

		$queue   = IngestionQueue::instance();
		$job_id  = $queue->enqueue( IngestionQueue::JOB_INGEST_ARCHIVE, $payload );

		if ( is_wp_error( $job_id ) ) {
			@unlink( $dest ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			wp_die( esc_html( $job_id->get_error_message() ) );
		}

		wp_safe_redirect( add_query_arg( array( 'enqueued' => $job_id, 'series_id' => $series_id ), admin_url( 'edit.php?post_type=manga_series&page=' . self::PAGE_SLUG ) ) );
		exit;
	}

	public static function ajax_queue_action(): void {
		check_ajax_referer( 'mangaverse_queue_action', 'nonce' );

		if ( ! current_user_can( 'mangaverse_upload_chapters' ) ) {
			wp_send_json_error( __( 'Permission denied.', 'wp-mangaverse' ), 403 );
		}

		$action = (string) ( $_POST['job_action'] ?? '' );
		$job_id = (int) ( $_POST['job_id'] ?? 0 );

		if ( 0 === $job_id ) {
			wp_send_json_error( __( 'Invalid job ID.', 'wp-mangaverse' ) );
		}

		$queue = IngestionQueue::instance();
		$job   = $queue->get_job( $job_id );
		$scope = self::job_scope();

		if ( ! $job || ( $scope && (int) $job->user_id !== $scope ) ) {
			wp_send_json_error( __( 'Permission denied.', 'wp-mangaverse' ), 403 );
		}

		if ( 'retry' === $action ) {
			$ok = $queue->retry( $job_id );
		} elseif ( 'cancel' === $action ) {
			$ok = $queue->cancel( $job_id );
		} else {
			wp_send_json_error( __( 'Unknown action.', 'wp-mangaverse' ) );
		}

		if ( ! $ok ) {
			wp_send_json_error( __( 'Action failed.', 'wp-mangaverse' ) );
		}

		wp_send_json_success( array( 'job_id' => $job_id, 'action' => $action ) );
	}

	public static function ajax_jobs_list(): void {
		check_ajax_referer( 'mangaverse_queue_action', 'nonce' );

		if ( ! current_user_can( 'mangaverse_upload_chapters' ) ) {
			wp_send_json_error( __( 'Permission denied.', 'wp-mangaverse' ), 403 );
		}

		$queue = IngestionQueue::instance();
		$jobs  = $queue->get_jobs( array( 'type' => IngestionQueue::JOB_INGEST_ARCHIVE, 'limit' => 50, 'user_id' => self::job_scope() ) );

		wp_send_json_success(
			array(
				'jobs'   => array_map(
					array( self::class, 'describe_job' ),
					$jobs
				),
				'counts' => $queue->count_by_status( self::job_scope() ),
			)
		);
	}
}
