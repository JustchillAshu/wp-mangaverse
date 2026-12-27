<?php
/**
 * Admin bulk upload + job status (Phase 2.5).
 *
 * @package WP_Mangaverse
 */

namespace WP_Mangaverse\Admin;

use WP_Mangaverse\Core\Capabilities;
use WP_Mangaverse\Media\CodecDetector;
use WP_Mangaverse\Media\IngestionQueue;

defined( 'ABSPATH' ) || exit;

final class BulkUploader {

	const PAGE_SLUG = 'mangaverse-bulk-upload';

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_menu' ) );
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
		$series = array_filter( $series, static fn( \WP_Post $post ): bool => current_user_can( 'edit_post', $post->ID ) );
		$nonce  = wp_create_nonce( 'mangaverse_queue_action' );
		?>
		<div class="wrap mangaverse-bulk-uploader">
			<h1><?php esc_html_e( 'Bulk Upload — Chapters from Archives', 'wp-mangaverse' ); ?></h1>
			<p class="description">
				<?php esc_html_e( 'Supported formats: .zip, .cbz. .rar only if the PHP rar extension is available. Files are staged in uploads/manga-imports before enqueueing.', 'wp-mangaverse' ); ?>
			</p>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data" class="mangaverse-bulk-form">
				<input type="hidden" name="action" value="mangaverse_enqueue_bulk" />
				<?php wp_nonce_field( 'mangaverse_enqueue_bulk' ); ?>

				<table class="form-table" role="presentation">
					<tbody>
						<tr>
							<th scope="row"><label for="manga-series"><?php esc_html_e( 'Target Series', 'wp-mangaverse' ); ?></label></th>
							<td>
								<select name="series_id" id="manga-series" required>
									<option value=""><?php esc_html_e( '— Select series —', 'wp-mangaverse' ); ?></option>
									<?php foreach ( $series as $s ) : ?>
										<option value="<?php echo esc_attr( (string) $s->ID ); ?>"><?php echo esc_html( $s->post_title ); ?> (ID: <?php echo esc_html( (string) $s->ID ); ?>)</option>
									<?php endforeach; ?>
								</select>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="chapter-number"><?php esc_html_e( 'Chapter Number (e.g. 5 or 5.5)', 'wp-mangaverse' ); ?></label></th>
							<td>
								<input type="text" name="chapter_number" id="chapter-number" class="regular-text" required pattern="[0-9]{1,4}(?:\.[0-9]{1,2})?" />
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="chapter-title"><?php esc_html_e( 'Chapter Title (optional)', 'wp-mangaverse' ); ?></label></th>
							<td>
								<input type="text" name="title" id="chapter-title" class="regular-text" />
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="volume-number"><?php esc_html_e( 'Volume Number', 'wp-mangaverse' ); ?></label></th>
							<td>
								<input type="text" name="volume_number" id="volume-number" value="1.00" class="small-text" pattern="[0-9]{1,4}(?:\.[0-9]{1,2})?" />
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="chapter-status"><?php esc_html_e( 'Status', 'wp-mangaverse' ); ?></label></th>
							<td>
								<select name="status" id="chapter-status">
									<option value="draft">draft</option>
									<option value="scheduled">scheduled</option>
									<option value="published">published</option>
									<option value="private">private</option>
								</select>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="release-date"><?php esc_html_e( 'Release Date (required if scheduled)', 'wp-mangaverse' ); ?></label></th>
							<td>
								<input type="text" name="release_date" id="release-date" class="regular-text" placeholder="YYYY-MM-DD HH:MM" />
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="archive-file"><?php esc_html_e( 'Archive', 'wp-mangaverse' ); ?></label></th>
							<td>
								<input type="file" name="archive" id="archive-file" accept=".zip,.cbz,.rar" required />
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="delete-archive"><?php esc_html_e( 'Delete staged archive after successful enqueue', 'wp-mangaverse' ); ?></label></th>
							<td>
								<input type="checkbox" name="delete_archive" id="delete-archive" value="1" checked />
							</td>
						</tr>
					</tbody>
				</table>

				<?php submit_button( __( 'Stage & Enqueue', 'wp-mangaverse' ) ); ?>
			</form>

			<hr />
			<h2><?php esc_html_e( 'Job Status', 'wp-mangaverse' ); ?></h2>
			<div class="mangaverse-jobs" data-nonce="<?php echo esc_attr( $nonce ); ?>">
				<div class="mangaverse-jobs__toolbar">
					<button type="button" class="button" data-action="refresh"><?php esc_html_e( 'Refresh', 'wp-mangaverse' ); ?></button>
					<span class="spinner" style="float:none; display:none;"></span>
					<span class="mangaverse-jobs__summary"></span>
				</div>
				<div class="mangaverse-jobs__table-wrap">
					<table class="wp-list-table widefat striped">
						<thead>
							<tr>
								<th>ID</th>
								<th><?php esc_html_e( 'Type', 'wp-mangaverse' ); ?></th>
								<th><?php esc_html_e( 'Status', 'wp-mangaverse' ); ?></th>
								<th><?php esc_html_e( 'Progress', 'wp-mangaverse' ); ?></th>
								<th><?php esc_html_e( 'Attempts/Max', 'wp-mangaverse' ); ?></th>
								<th><?php esc_html_e( 'Message', 'wp-mangaverse' ); ?></th>
								<th><?php esc_html_e( 'Run After', 'wp-mangaverse' ); ?></th>
								<th><?php esc_html_e( 'Started', 'wp-mangaverse' ); ?></th>
								<th><?php esc_html_e( 'Finished', 'wp-mangaverse' ); ?></th>
								<th><?php esc_html_e( 'Actions', 'wp-mangaverse' ); ?></th>
							</tr>
						</thead>
						<tbody class="mangaverse-jobs__body"></tbody>
					</table>
				</div>
			</div>

			<script>
			(function() {
				const container = document.querySelector('.mangaverse-jobs');
				if (!container) return;
				const nonce = container.getAttribute('data-nonce');
				const tbody = container.querySelector('.mangaverse-jobs__body');
				const spinner = container.querySelector('.spinner');
				const summary = container.querySelector('.mangaverse-jobs__summary');
				const refreshBtn = container.querySelector('button[data-action="refresh"]');

				function setLoading(loading) {
					spinner.style.display = loading ? 'inline-block' : 'none';
					refreshBtn.disabled = loading;
				}

				function renderSummary(counts) {
					if (!counts) return;
					summary.textContent = Object.keys(counts).map(k => k + ': ' + counts[k]).join(' · ');
				}

				function renderRows(jobs) {
					tbody.innerHTML = '';
					if (!jobs || !jobs.length) {
						const tr = document.createElement('tr');
						const td = document.createElement('td');
						td.colSpan = 10;
						td.textContent = '<?php echo esc_js( __( 'No jobs found.', 'wp-mangaverse' ) ); ?>';
						tr.appendChild(td);
						tbody.appendChild(tr);
						return;
					}
					jobs.forEach(job => {
						const tr = document.createElement('tr');
						const id = document.createElement('td');
						id.textContent = job.id;
						const type = document.createElement('td');
						type.textContent = job.job_type;
						const status = document.createElement('td');
						status.textContent = job.status;
						const progress = document.createElement('td');
						progress.textContent = job.progress + '%';
						const attempts = document.createElement('td');
						attempts.textContent = job.attempts + '/' + job.max_attempts;
						const message = document.createElement('td');
						message.textContent = job.message ? job.message.substring(0, 120) : '';
						const run = document.createElement('td');
						run.textContent = job.run_after;
						const started = document.createElement('td');
						started.textContent = job.started_at || '';
						const finished = document.createElement('td');
						finished.textContent = job.finished_at || '';
						const actions = document.createElement('td');
						if (job.status === 'failed' || job.status === 'cancelled') {
							const btn = document.createElement('button');
							btn.className = 'button button-small';
							btn.textContent = '<?php echo esc_js( __( 'Retry', 'wp-mangaverse' ) ); ?>';
							btn.addEventListener('click', () => doAction('retry', job.id));
							actions.appendChild(btn);
						}
						if (job.status === 'queued') {
							const btn = document.createElement('button');
							btn.className = 'button button-small';
							btn.textContent = '<?php echo esc_js( __( 'Cancel', 'wp-mangaverse' ) ); ?>';
							btn.addEventListener('click', () => doAction('cancel', job.id));
							actions.appendChild(btn);
						}
						tr.appendChild(id);
						tr.appendChild(type);
						tr.appendChild(status);
						tr.appendChild(progress);
						tr.appendChild(attempts);
						tr.appendChild(message);
						tr.appendChild(run);
						tr.appendChild(started);
						tr.appendChild(finished);
						tr.appendChild(actions);
						tbody.appendChild(tr);
					});
				}

				function doAction(action, id) {
					setLoading(true);
					const fd = new FormData();
					fd.append('action', 'mangaverse_queue_action');
					fd.append('nonce', nonce);
					fd.append('job_action', action);
					fd.append('job_id', id);
					fetch('<?php echo esc_js( admin_url( 'admin-ajax.php' ) ); ?>', { method: 'POST', body: fd })
						.then(r => r.json())
						.then(() => fetchList())
						.catch(() => fetchList());
				}

				function fetchList() {
					setLoading(true);
					const fd = new FormData();
					fd.append('action', 'mangaverse_jobs_list');
					fd.append('nonce', nonce);
					fetch('<?php echo esc_js( admin_url( 'admin-ajax.php' ) ); ?>', { method: 'POST', body: fd })
						.then(r => r.json())
						.then(data => {
							renderRows(data.success ? data.data.jobs : []);
							renderSummary(data.success ? data.data.counts : null);
							setLoading(false);
						})
						.catch(() => setLoading(false));
				}

				refreshBtn.addEventListener('click', fetchList);
				fetchList();
				setInterval(fetchList, 5000);
			})();
			</script>
		</div>
		<?php
	}

	public static function enqueue_bulk(): void {
		if ( ! current_user_can( 'mangaverse_upload_chapters' ) ) {
			wp_die( esc_html__( 'You do not have permission to upload chapters.', 'wp-mangaverse' ) );
		}

		check_admin_referer( 'mangaverse_enqueue_bulk' );

		$series_id      = (int) ( $_POST['series_id'] ?? 0 );
		$chapter_number = trim( (string) ( $_POST['chapter_number'] ?? '' ) );
		$title          = trim( (string) ( $_POST['title'] ?? '' ) );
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

		if ( 'scheduled' === $status && '' === $release_date ) {
			wp_die( esc_html__( 'Scheduled chapters require a release date.', 'wp-mangaverse' ) );
		}

		if ( ! preg_match( '/^[0-9]{1,4}(?:\.[0-9]{1,2})?$/', $volume ) ) {
			wp_die( esc_html__( 'Invalid volume number format.', 'wp-mangaverse' ) );
		}

		if ( empty( $_FILES['archive']['name'] ) || UPLOAD_ERR_OK !== ( $_FILES['archive']['error'] ?? UPLOAD_ERR_NO_FILE ) ) {
			wp_die( esc_html__( 'Please upload an archive file.', 'wp-mangaverse' ) );
		}

		$file     = $_FILES['archive'];
		$ext      = strtolower( (string) pathinfo( $file['name'], PATHINFO_EXTENSION ) );
		$allowed  = array( 'zip', 'cbz', 'rar' );
		$detector = new CodecDetector();

		if ( ! in_array( $ext, $allowed, true ) ) {
			wp_die( esc_html__( 'Unsupported archive extension. Allowed: .zip, .cbz, .rar.', 'wp-mangaverse' ) );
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

		wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE_SLUG, 'enqueued' => $job_id ), admin_url( 'edit.php?post_type=manga_series&page=' . self::PAGE_SLUG ) ) );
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
		$jobs  = $queue->get_jobs( array( 'limit' => 50, 'user_id' => self::job_scope() ) );

		wp_send_json_success(
			array(
				'jobs'   => array_map(
					static function ( $job ) {
						return array(
							'id'           => (int) $job->id,
							'job_type'     => (string) $job->job_type,
							'status'       => (string) $job->status,
							'progress'     => (int) $job->progress,
							'attempts'     => (int) $job->attempts,
							'max_attempts' => (int) $job->max_attempts,
							'message'      => (string) $job->message,
							'run_after'    => (string) $job->run_after,
							'started_at'   => $job->started_at ? (string) $job->started_at : null,
							'finished_at'  => $job->finished_at ? (string) $job->finished_at : null,
						);
					},
					$jobs
				),
				'counts' => $queue->count_by_status( self::job_scope() ),
			)
		);
	}
}
