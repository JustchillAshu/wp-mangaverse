<?php
/**
 * Series catalog: search, filters, sorting and page size for /manga/ and the
 * genre, tag, author, artist, status and type pages.
 *
 * @package WP_Mangaverse
 */

namespace WP_Mangaverse\Frontend;

use WP_Mangaverse\Core\PostTypes;
use WP_Mangaverse\Core\RewriteRules;
use WP_Mangaverse\Core\Taxonomies;
use WP_Mangaverse\Database\Tables;
use WP_Mangaverse\Settings;

defined( 'ABSPATH' ) || exit;

final class Catalog {

	/** Filter parameter => taxonomy. Prefixed so they never clash with WordPress query variables. */
	private const FILTERS = array(
		'mv_genre'  => Taxonomies::GENRE,
		'mv_type'   => Taxonomies::TYPE,
		'mv_status' => Taxonomies::STATUS,
	);

	public static function register(): void {
		add_action( 'pre_get_posts', array( self::class, 'prepare_query' ) );
		add_filter( 'posts_clauses', array( self::class, 'sort_by_activity' ), 10, 2 );
		add_filter( 'wp_robots', array( self::class, 'robots' ) );
		add_filter( 'rank_math/frontend/robots', array( self::class, 'rank_math_robots' ) );
	}

	public static function is_catalog( ?\WP_Query $query = null ): bool {
		$query = $query ?? $GLOBALS['wp_query'];
		return $query->is_post_type_archive( PostTypes::POST_TYPE ) || $query->is_tax( Taxonomies::all() );
	}

	public static function param( string $name ): string {
		$value = $_GET[ $name ] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return is_string( $value ) ? trim( sanitize_text_field( wp_unslash( $value ) ) ) : '';
	}

	public static function sorts(): array {
		return array(
			'updated' => __( 'Latest update', 'wp-mangaverse' ),
			'popular' => __( 'Most popular', 'wp-mangaverse' ),
			'newest'  => __( 'Newest series', 'wp-mangaverse' ),
			'title'   => __( 'Title A–Z', 'wp-mangaverse' ),
		);
	}

	public static function sort(): string {
		$sort = self::param( 'mv_sort' );
		return isset( self::sorts()[ $sort ] ) ? $sort : 'updated';
	}

	public static function is_filtered(): bool {
		return '' !== self::param( 'mv_q' ) . implode( '', array_map( array( self::class, 'param' ), array_keys( self::FILTERS ) ) );
	}

	public static function prepare_query( \WP_Query $query ): void {
		if ( is_admin() || ! $query->is_main_query() || $query->is_feed() || ! self::is_catalog( $query ) ) {
			return;
		}
		$query->set( 'post_type', PostTypes::POST_TYPE );
		$query->set( 'posts_per_page', max( 1, (int) Settings::instance()->get( 'catalog_per_page', 24 ) ) );
		if ( '' !== $search = self::param( 'mv_q' ) ) {
			$query->set( 's', $search );
			// Stay on the catalog instead of the theme's search results.
			$query->is_search = false;
		}
		$filters = array();
		foreach ( self::FILTERS as $name => $taxonomy ) {
			if ( '' !== $slug = self::param( $name ) ) {
				$filters[] = array( 'taxonomy' => $taxonomy, 'field' => 'slug', 'terms' => sanitize_title( $slug ) );
			}
		}
		if ( $filters ) {
			$query->set( 'tax_query', array_merge( array( 'relation' => 'AND' ), array_filter( (array) $query->get( 'tax_query' ) ), $filters ) );
		}
		$sort = self::sort();
		$query->set( 'orderby', 'title' === $sort ? array( 'title' => 'ASC', 'ID' => 'ASC' ) : array( 'date' => 'DESC', 'ID' => 'DESC' ) );
		$query->set( 'mangaverse_sort', $sort );
	}

	/** Orders by the newest published chapter or recent views; series without any come last. */
	public static function sort_by_activity( array $clauses, \WP_Query $query ): array {
		global $wpdb;
		$sort = $query->get( 'mangaverse_sort' );
		if ( ! in_array( $sort, array( 'updated', 'popular' ), true ) ) {
			return $clauses;
		}
		$table               = Tables::name( Tables::CHAPTERS );
		$clauses['join']    .= " LEFT JOIN (SELECT series_id, MAX(release_date) AS latest FROM {$table} WHERE status = 'published' GROUP BY series_id) mv_latest ON mv_latest.series_id = {$wpdb->posts}.ID";
		$clauses['orderby']  = "mv_latest.latest DESC, {$wpdb->posts}.post_date DESC, {$wpdb->posts}.ID DESC";
		if ( 'popular' === $sort ) {
			$clauses['join']   .= ' LEFT JOIN (' . SeriesList::views_sql( 'month' ) . ") mv_views ON mv_views.series_id = {$wpdb->posts}.ID";
			$clauses['orderby'] = 'mv_views.views DESC, ' . $clauses['orderby'];
		}
		return $clauses;
	}

	/** Filter combinations are endless near-duplicates; keep them out of search engines. */
	public static function robots( array $robots ): array {
		if ( self::is_variant() ) {
			$robots['noindex'] = true;
			$robots['follow']  = true;
		}
		return $robots;
	}

	/** Rank Math replaces the core robots tag with its own. */
	public static function rank_math_robots( array $robots ): array {
		return self::is_variant() ? array( 'index' => 'noindex', 'follow' => 'follow' ) : $robots;
	}

	private static function is_variant(): bool {
		return self::is_catalog() && ( self::is_filtered() || '' !== self::param( 'mv_sort' ) );
	}

	/** Column counts as CSS variables; tablets get at most four. */
	public static function grid_style(): string {
		$columns = max( 2, min( 8, (int) Settings::instance()->get( 'catalog_columns', 6 ) ) );
		$phone   = max( 1, min( 3, (int) Settings::instance()->get( 'catalog_columns_phone', 2 ) ) );
		return sprintf( '--mv-columns:%d;--mv-columns-tablet:%d;--mv-columns-phone:%d', $columns, max( min( $columns, 4 ), $phone ), $phone );
	}

	/** Image width hint matching the columns, so browsers pick a small enough cover. */
	public static function image_sizes(): string {
		preg_match_all( '/\d+/', self::grid_style(), $columns );
		return sprintf( '(max-width: 640px) %1$dvw, (max-width: 1000px) %2$dvw, %3$dpx', intdiv( 100, (int) $columns[0][2] ), intdiv( 100, (int) $columns[0][1] ), intdiv( 1120, (int) $columns[0][0] ) );
	}

	/**
	 * Latest published chapter of each series, with its chapter count as "total".
	 *
	 * @param int[] $ids Series IDs.
	 * @return array<int, object>
	 */
	public static function latest_chapters( array $ids ): array {
		global $wpdb;
		$ids = array_filter( array_map( 'intval', $ids ) );
		if ( ! $ids ) {
			return array();
		}
		$table = Tables::name( Tables::CHAPTERS );
		$in    = implode( ',', $ids );
		// phpcs:ignore WordPress.DB.PreparedSQL -- integers and an internal table name.
		$rows = $wpdb->get_results( "SELECT c.*, t.total FROM {$table} c INNER JOIN (SELECT series_id, MAX(chapter_number) AS number, COUNT(*) AS total FROM {$table} WHERE status = 'published' AND series_id IN ({$in}) GROUP BY series_id) t ON t.series_id = c.series_id AND t.number = c.chapter_number" );
		return array_combine( array_map( 'intval', array_column( $rows, 'series_id' ) ), $rows );
	}

	/** One series card. $rank adds a number for "popular" lists. */
	public static function render_card( \WP_Post $post, ?object $chapter, string $tag, string $sizes, int $rank = 0 ): void {
		$type   = get_the_terms( $post, Taxonomies::TYPE );
		$status = get_the_terms( $post, Taxonomies::STATUS );
		$title  = get_the_title( $post );
		$tag    = 'h3' === $tag ? 'h3' : 'h2';
		// Chapters of protected or private series stay hidden, even from people who can see the card.
		$chapter = 'publish' === $post->post_status && '' === $post->post_password ? $chapter : null;
		$facts   = array_filter( array( is_array( $status ) ? $status[0]->name : '', $chapter ? sprintf( /* translators: %s: number of chapters. */ _n( '%s chapter', '%s chapters', (int) $chapter->total, 'wp-mangaverse' ), number_format_i18n( (int) $chapter->total ) ) : '' ) );
		?>
		<article class="mangaverse-card">
			<a class="mangaverse-card__link" href="<?php echo esc_url( (string) get_permalink( $post ) ); ?>">
				<span class="mangaverse-cover">
					<?php if ( has_post_thumbnail( $post ) ) : ?>
						<?php echo get_the_post_thumbnail( $post, 'medium_large', array( 'sizes' => $sizes, 'alt' => '' ) ); ?>
					<?php else : ?>
						<span aria-hidden="true"><?php echo esc_html( mb_substr( $title, 0, 1 ) ); ?></span>
					<?php endif; ?>
					<?php if ( $rank ) : ?><b class="mangaverse-card__rank"><?php echo esc_html( number_format_i18n( $rank ) ); ?></b><?php endif; ?>
					<?php if ( is_array( $type ) ) : ?><em class="mangaverse-card__type"><?php echo esc_html( $type[0]->name ); ?></em><?php endif; ?>
				</span>
				<?php echo '<' . $tag . '>' . wp_kses_post( $title ) . '</' . $tag . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed tag names. ?>
			</a>
			<?php if ( $chapter ) : ?>
				<a class="mangaverse-card__chapter" href="<?php echo esc_url( RewriteRules::chapter_url( $post->ID, $chapter->slug ) ); ?>">
					<span><?php echo esc_html( sprintf( /* translators: %s: chapter number. */ __( 'Chapter %s', 'wp-mangaverse' ), rtrim( rtrim( $chapter->chapter_number, '0' ), '.' ) ) ); ?></span>
					<?php if ( $chapter->release_date ) : ?><time datetime="<?php echo esc_attr( gmdate( DATE_W3C, (int) strtotime( $chapter->release_date . ' UTC' ) ) ); ?>"><?php echo esc_html( sprintf( /* translators: %s: time difference. */ __( '%s ago', 'wp-mangaverse' ), human_time_diff( (int) strtotime( $chapter->release_date . ' UTC' ) ) ) ); ?></time><?php endif; ?>
				</a>
			<?php endif; ?>
			<?php if ( $facts ) : ?><p><?php echo esc_html( implode( ' · ', $facts ) ); ?></p><?php endif; ?>
		</article>
		<?php
	}

	public static function render_filters(): void {
		$here   = is_tax() ? get_queried_object() : null;
		$action = $here instanceof \WP_Term ? get_term_link( $here ) : get_post_type_archive_link( PostTypes::POST_TYPE );
		$labels = array(
			'mv_genre'  => array( __( 'Genre', 'wp-mangaverse' ), __( 'All genres', 'wp-mangaverse' ) ),
			'mv_type'   => array( __( 'Type', 'wp-mangaverse' ), __( 'All types', 'wp-mangaverse' ) ),
			'mv_status' => array( __( 'Status', 'wp-mangaverse' ), __( 'Any status', 'wp-mangaverse' ) ),
		);
		?>
		<form class="mangaverse-filters" method="get" action="<?php echo esc_url( (string) $action ); ?>" role="search" aria-label="<?php esc_attr_e( 'Find series', 'wp-mangaverse' ); ?>">
			<?php
			// With plain permalinks the page itself is chosen by query variables.
			parse_str( (string) wp_parse_url( (string) $action, PHP_URL_QUERY ), $query );
			foreach ( $query as $name => $value ) :
				?>
				<input type="hidden" name="<?php echo esc_attr( (string) $name ); ?>" value="<?php echo esc_attr( (string) $value ); ?>">
			<?php endforeach; ?>
			<label class="mangaverse-filters__search"><span class="mangaverse-hidden"><?php esc_html_e( 'Search series', 'wp-mangaverse' ); ?></span><input type="search" name="mv_q" value="<?php echo esc_attr( self::param( 'mv_q' ) ); ?>" placeholder="<?php esc_attr_e( 'Search series', 'wp-mangaverse' ); ?>"></label>
			<?php
			foreach ( self::FILTERS as $name => $taxonomy ) :
				$terms = $here instanceof \WP_Term && $here->taxonomy === $taxonomy ? array() : get_terms( array( 'taxonomy' => $taxonomy, 'hide_empty' => true ) );
				if ( ! is_array( $terms ) || ! $terms ) {
					continue;
				}
				?>
				<label><span class="mangaverse-hidden"><?php echo esc_html( $labels[ $name ][0] ); ?></span><select name="<?php echo esc_attr( $name ); ?>">
					<option value=""><?php echo esc_html( $labels[ $name ][1] ); ?></option>
					<?php foreach ( $terms as $term ) : ?>
						<option value="<?php echo esc_attr( urldecode( $term->slug ) ); ?>" <?php selected( sanitize_title( self::param( $name ) ), $term->slug ); ?>><?php echo esc_html( $term->name ); ?></option>
					<?php endforeach; ?>
				</select></label>
			<?php endforeach; ?>
			<label><span class="mangaverse-hidden"><?php esc_html_e( 'Sort by', 'wp-mangaverse' ); ?></span><select name="mv_sort">
				<?php foreach ( self::sorts() as $value => $label ) : ?>
					<option value="<?php echo esc_attr( 'updated' === $value ? '' : $value ); ?>" <?php selected( self::sort(), $value ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select></label>
			<button type="submit" class="wp-element-button"><?php esc_html_e( 'Show', 'wp-mangaverse' ); ?></button>
			<?php if ( self::is_filtered() ) : ?><a class="mangaverse-filters__clear" href="<?php echo esc_url( (string) $action ); ?>"><?php esc_html_e( 'Clear', 'wp-mangaverse' ); ?></a><?php endif; ?>
		</form>
		<?php
	}

	/** "Showing 1–24 of 60 series". */
	public static function summary(): string {
		global $wp_query;
		$total = (int) $wp_query->found_posts;
		$size  = (int) $wp_query->get( 'posts_per_page' );
		$first = ( max( 1, (int) $wp_query->get( 'paged' ) ) - 1 ) * $size + 1;
		if ( $total <= $size ) {
			/* translators: %s: number of series. */
			return sprintf( _n( '%s series', '%s series', $total, 'wp-mangaverse' ), number_format_i18n( $total ) );
		}
		/* translators: 1: first item, 2: last item, 3: total. */
		return sprintf( __( 'Showing %1$s–%2$s of %3$s series', 'wp-mangaverse' ), number_format_i18n( $first ), number_format_i18n( min( $total, $first + $size - 1 ) ), number_format_i18n( $total ) );
	}
}
