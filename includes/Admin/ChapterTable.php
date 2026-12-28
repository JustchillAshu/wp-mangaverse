<?php
/** Chapter list for the manager screen. Loaded only there, after WP_List_Table. */
namespace WP_Mangaverse\Admin;

use WP_Mangaverse\Core\Capabilities;
use WP_Mangaverse\Core\ChapterEditor;
use WP_Mangaverse\Core\PostTypes;
use WP_Mangaverse\Core\RewriteRules;
use WP_Mangaverse\Database\Tables;

defined( 'ABSPATH' ) || exit;

final class ChapterTable extends \WP_List_Table {

	public function __construct() {
		parent::__construct( array( 'singular' => 'chapter', 'plural' => 'chapters', 'ajax' => false ) );
	}

	private static function param( string $key ): string {
		return isset( $_GET[ $key ] ) && is_scalar( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( (string) $_GET[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	/** @return array{0:string,1:array<int,mixed>} FROM/WHERE clause and its values. */
	private function query( bool $with_status ): array {
		global $wpdb;
		$sql  = 'FROM ' . Tables::name( Tables::CHAPTERS ) . " c INNER JOIN {$wpdb->posts} p ON p.ID = c.series_id WHERE p.post_type = %s AND p.post_status <> 'trash'";
		$args = array( PostTypes::POST_TYPE );
		if ( ! current_user_can( Capabilities::EDIT_OTHERS_SERIES ) ) {
			$sql   .= ' AND p.post_author = %d';
			$args[] = get_current_user_id();
		}
		if ( $series = absint( self::param( 'series_id' ) ) ) {
			$sql   .= ' AND c.series_id = %d';
			$args[] = $series;
		}
		if ( '' !== $search = self::param( 's' ) ) {
			$like = '%' . $wpdb->esc_like( $search ) . '%';
			$sql .= ' AND (c.title LIKE %s OR p.post_title LIKE %s';
			array_push( $args, $like, $like );
			if ( is_numeric( $search ) ) {
				$sql   .= ' OR c.chapter_number = %s';
				$args[] = number_format( (float) $search, 2, '.', '' );
			}
			$sql .= ')';
		}
		$status = self::param( 'chapter_status' );
		if ( $with_status && in_array( $status, ChapterEditor::STATUSES, true ) ) {
			$sql   .= ' AND c.status = %s';
			$args[] = $status;
		}
		return array( $sql, $args );
	}

	public function get_columns(): array {
		return array(
			'cb'      => '<input type="checkbox" />',
			'chapter' => __( 'Chapter', 'wp-mangaverse' ),
			'series'  => __( 'Series', 'wp-mangaverse' ),
			'status'  => __( 'Status', 'wp-mangaverse' ),
			'pages'   => __( 'Pages', 'wp-mangaverse' ),
			'release' => __( 'Release date', 'wp-mangaverse' ),
		);
	}

	protected function get_sortable_columns(): array {
		return array( 'chapter' => 'chapter', 'release' => 'release' );
	}

	protected function get_bulk_actions(): array {
		return array(
			'publish' => __( 'Publish now', 'wp-mangaverse' ),
			'draft'   => __( 'Change to draft', 'wp-mangaverse' ),
			'delete'  => __( 'Delete', 'wp-mangaverse' ),
		);
	}

	protected function get_views(): array {
		global $wpdb;
		[ $sql, $args ] = $this->query( false );
		$counts  = array_column( $wpdb->get_results( $wpdb->prepare( "SELECT c.status, COUNT(*) AS total {$sql} GROUP BY c.status", $args ) ), 'total', 'status' ); // phpcs:ignore WordPress.DB.PreparedSQL
		$current = self::param( 'chapter_status' );
		$views   = array();
		foreach ( array( '' => __( 'All', 'wp-mangaverse' ) ) + ChapterEditor::status_labels() as $status => $label ) {
			$total = '' === $status ? array_sum( $counts ) : (int) ( $counts[ $status ] ?? 0 );
			if ( '' !== $status && ! $total ) {
				continue;
			}
			$url = ChapterManager::url( array_filter( array( 'series_id' => absint( self::param( 'series_id' ) ), 's' => self::param( 's' ), 'chapter_status' => $status ) ) );
			$views[ $status ?: 'all' ] = sprintf( '<a href="%s"%s>%s <span class="count">(%s)</span></a>', esc_url( $url ), $status === $current ? ' class="current" aria-current="page"' : '', esc_html( $label ), esc_html( number_format_i18n( $total ) ) );
		}
		return $views;
	}

	public function prepare_items(): void {
		global $wpdb;
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'chapter' );
		$per_page       = 20;
		[ $sql, $args ] = $this->query( true );
		$total          = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) {$sql}", $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$direction      = 'asc' === self::param( 'order' ) ? 'ASC' : 'DESC';
		$order          = match ( self::param( 'orderby' ) ) {
			'chapter' => "c.chapter_number {$direction}, c.id {$direction}",
			'release' => "c.release_date {$direction}, c.id {$direction}",
			default   => absint( self::param( 'series_id' ) ) ? 'c.chapter_number DESC' : 'c.id DESC',
		};
		$this->set_pagination_args( array( 'total_items' => $total, 'per_page' => $per_page ) );
		array_push( $args, $per_page, ( $this->get_pagenum() - 1 ) * $per_page );
		$this->items = $wpdb->get_results( $wpdb->prepare( "SELECT c.* {$sql} ORDER BY {$order} LIMIT %d OFFSET %d", $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		_prime_post_caches( array_map( 'intval', array_unique( array_column( $this->items, 'series_id' ) ) ), false, false );
	}

	protected function extra_tablenav( $which ): void {
		if ( 'top' !== $which ) {
			return;
		}
		$selected = absint( self::param( 'series_id' ) );
		echo '<div class="alignleft actions"><label class="screen-reader-text" for="mv-filter-series">' . esc_html__( 'Filter by series', 'wp-mangaverse' ) . '</label><select name="series_id" id="mv-filter-series"><option value="">' . esc_html__( 'All series', 'wp-mangaverse' ) . '</option>';
		foreach ( ChapterManager::editable_series() as $series ) {
			printf( '<option value="%d"%s>%s</option>', (int) $series->ID, selected( $selected, $series->ID, false ), esc_html( $series->post_title ) );
		}
		echo '</select>';
		submit_button( __( 'Filter', 'wp-mangaverse' ), '', 'filter_action', false );
		echo '</div>';
	}

	public function no_items(): void {
		esc_html_e( 'No chapters found.', 'wp-mangaverse' );
	}

	protected function column_cb( $item ): string {
		$name = ChapterManager::name( $item );
		/* translators: %s: chapter name. */
		return sprintf( '<input type="checkbox" name="chapters[]" value="%d" aria-label="%s" />', (int) $item->id, esc_attr( sprintf( __( 'Select %s', 'wp-mangaverse' ), $name ) ) );
	}

	protected function column_chapter( object $item ): string {
		$edit    = ChapterManager::url( array( 'action' => 'edit', 'chapter' => (int) $item->id ) );
		$actions = array( 'edit' => sprintf( '<a href="%s">%s</a>', esc_url( $edit ), esc_html__( 'Edit', 'wp-mangaverse' ) ) );
		if ( 'published' === $item->status && 'publish' === get_post_status( (int) $item->series_id ) ) {
			$actions['view'] = sprintf( '<a href="%s">%s</a>', esc_url( RewriteRules::chapter_url( (int) $item->series_id, $item->slug ) ), esc_html__( 'View', 'wp-mangaverse' ) );
		}
		if ( ChapterEditor::can_change_status( $item ) ) {
			$actions['delete'] = sprintf( '<a href="%s">%s</a>', esc_url( ChapterManager::url( array( 'action' => 'delete', 'chapters' => array( (int) $item->id ) ) ) ), esc_html__( 'Delete', 'wp-mangaverse' ) );
		}
		return sprintf( '<strong><a class="row-title" href="%s">%s</a></strong>%s', esc_url( $edit ), esc_html( ChapterManager::name( $item ) ), $this->row_actions( $actions ) );
	}

	protected function column_default( $item, $column_name ): string {
		switch ( $column_name ) {
			case 'series':
				return sprintf( '<a href="%s">%s</a>', esc_url( ChapterManager::url( array( 'series_id' => (int) $item->series_id ) ) ), esc_html( get_the_title( (int) $item->series_id ) ) );
			case 'status':
				$badge = sprintf( '<span class="mv-badge mv-badge--%s">%s</span>', esc_attr( $item->status ), esc_html( ChapterEditor::status_labels()[ $item->status ] ?? $item->status ) );
				return $badge . ( $item->is_locked ? ' <span class="mv-badge">' . esc_html__( 'Locked', 'wp-mangaverse' ) . '</span>' : '' );
			case 'pages':
				return esc_html( number_format_i18n( (int) $item->page_count ) );
			case 'release':
				return $item->release_date ? esc_html( get_date_from_gmt( $item->release_date, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) ) : '—';
		}
		return '';
	}
}
