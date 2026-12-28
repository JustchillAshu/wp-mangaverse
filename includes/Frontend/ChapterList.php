<?php
/** Server-rendered series chapter list; shares visibility rules with the API. */
namespace WP_Mangaverse\Frontend;

use WP_Mangaverse\API\Endpoints\Chapters;

defined( 'ABSPATH' ) || exit;

final class ChapterList {
	public static function enqueue_styles(): void {
		if ( Catalog::is_catalog() || ( is_singular( 'manga_series' ) && ! get_query_var( 'mangaverse_chapter' ) ) ) {
			self::enqueue_style();
		}
	}

	public static function enqueue_style(): void {
		self::register_style();
		wp_enqueue_style( 'mangaverse-series' );
	}

	public static function register_style(): void {
		wp_register_style( 'mangaverse-series', WP_MANGAVERSE_URL . 'assets/build/series.css', array(), (string) filemtime( WP_MANGAVERSE_DIR . 'assets/build/series.css' ) );
	}

	/** First ('asc') or latest ('desc') public chapter, if any. */
	public static function edge( int $series_id, string $order ): ?array {
		$request = new \WP_REST_Request( 'GET' );
		foreach ( array( 'series_id' => $series_id, 'page' => 1, 'per_page' => 1, 'order' => $order ) as $key => $value ) { $request->set_param( $key, $value ); }
		$result = ( new Chapters() )->collection( $request );
		return $result instanceof \WP_Error ? null : ( $result->get_data()[0] ?? null );
	}

	public static function render( int $series_id ): void {
		$raw_page = isset( $_GET['chapter_page'] ) ? wp_unslash( $_GET['chapter_page'] ) : '1';
		$page = is_scalar( $raw_page ) ? filter_var( $raw_page, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1, 'max_range' => 2147483647 ) ) ) : false;
		$base = get_permalink( $series_id );
		echo '<h2 id="mangaverse-chapters-heading">' . esc_html__( 'Chapters', 'wp-mangaverse' ) . '</h2>';
		if ( false === $page ) {
			self::invalid_page( $base );
			return;
		}
		$request = new \WP_REST_Request( 'GET' );
		$request->set_param( 'series_id', $series_id );
		$request->set_param( 'page', $page );
		$request->set_param( 'per_page', 50 );
		$request->set_param( 'order', 'desc' );
		// Call the shared endpoint directly: no HTTP round trip or REST bootstrap.
		$result = ( new Chapters() )->collection( $request );
		if ( $result instanceof \WP_Error ) {
			$status = $result->get_error_data()['status'] ?? 500;
			if ( 400 === $status ) { self::invalid_page( $base ); return; }
			$message = 404 === $status ? __( 'No chapters are available.', 'wp-mangaverse' ) : __( 'Chapters could not be loaded. Please try again.', 'wp-mangaverse' );
			echo '<p>' . esc_html( $message ) . '</p>';
			return;
		}
		$chapters = $result->get_data();
		if ( ! $chapters ) {
			echo '<p>' . esc_html__( 'No chapters have been published yet.', 'wp-mangaverse' ) . '</p>';
			return;
		}
		echo '<ul class="mangaverse-chapter-list">';
		foreach ( $chapters as $chapter ) {
			$number = rtrim( rtrim( $chapter['chapter_number'], '0' ), '.' );
			/* translators: %s: chapter number. */
			$label = sprintf( __( 'Chapter %s', 'wp-mangaverse' ), $number );
			if ( '' !== $chapter['title'] ) {
				/* translators: 1: chapter number label, 2: chapter title. */
				$label = sprintf( __( '%1$s — %2$s', 'wp-mangaverse' ), $label, $chapter['title'] );
			}
			echo '<li><a href="' . esc_url( $chapter['url'] ) . '"><span class="mangaverse-chapter-list__title">' . esc_html( $label ) . '</span>';
			if ( $chapter['is_locked'] ) {
				echo '<span class="mangaverse-chapter-list__lock">' . esc_html__( 'Locked', 'wp-mangaverse' );
				if ( $chapter['coin_price'] > 0 ) {
					/* translators: %s: coin price. */
					echo ' · ' . esc_html( sprintf( _n( '%s coin', '%s coins', $chapter['coin_price'], 'wp-mangaverse' ), number_format_i18n( $chapter['coin_price'] ) ) );
				}
				echo '</span>';
			}
			echo '</a></li>';
		}
		echo '</ul>';
		$headers = $result->get_headers();
		$total_pages = (int) $headers['X-WP-TotalPages'];
		if ( $total_pages > 1 ) {
			echo '<nav class="mangaverse-chapter-pagination" aria-label="' . esc_attr__( 'Chapter list pages', 'wp-mangaverse' ) . '">';
			if ( $page > 1 ) {
				echo '<a rel="prev" href="' . esc_url( self::page_url( $base, $page - 1 ) ) . '">' . esc_html__( 'Previous', 'wp-mangaverse' ) . '</a>';
			}
			/* translators: 1: current page, 2: total pages. */
			echo '<span>' . esc_html( sprintf( __( 'Page %1$s of %2$s', 'wp-mangaverse' ), number_format_i18n( $page ), number_format_i18n( $total_pages ) ) ) . '</span>';
			if ( $page < $total_pages ) {
				echo '<a rel="next" href="' . esc_url( self::page_url( $base, $page + 1 ) ) . '">' . esc_html__( 'Next', 'wp-mangaverse' ) . '</a>';
			}
			echo '</nav>';
		}
	}

	private static function page_url( string $base, int $page ): string {
		return add_query_arg( 'chapter_page', $page, $base ) . '#mangaverse-chapters';
	}

	private static function invalid_page( string $base ): void {
		echo '<p>' . esc_html__( 'This chapter-list page is unavailable.', 'wp-mangaverse' ) . ' <a href="' . esc_url( self::page_url( $base, 1 ) ) . '">' . esc_html__( 'Back to the first page', 'wp-mangaverse' ) . '</a></p>';
	}
}
