<?php
/**
 * "Latest updates", "Popular series" and "New series" lists for any page, as a
 * block and the [mangaverse_series] shortcode.
 *
 * @package WP_Mangaverse
 */

namespace WP_Mangaverse\Frontend;

use WP_Mangaverse\Core\PostTypes;
use WP_Mangaverse\Core\Taxonomies;
use WP_Mangaverse\Database\Tables;

defined( 'ABSPATH' ) || exit;

final class SeriesList {

	public const BLOCK = 'mangaverse/series-list';

	private const DAYS = array( 'week' => 7, 'month' => 30 );

	private static function attributes(): array {
		return array(
			'source'  => array( 'type' => 'string', 'enum' => array( 'updated', 'popular', 'newest' ), 'default' => 'updated' ),
			'period'  => array( 'type' => 'string', 'enum' => array( 'week', 'month', 'all' ), 'default' => 'month' ),
			'count'   => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 24, 'default' => 6 ),
			'columns' => array( 'type' => 'integer', 'minimum' => 2, 'maximum' => 8, 'default' => 6 ),
			'genre'   => array( 'type' => 'string', 'default' => '' ),
			'title'   => array( 'type' => 'string', 'default' => '' ),
			'more'    => array( 'type' => 'boolean', 'default' => true ),
		);
	}

	/** Runs on init. */
	public static function register(): void {
		ChapterList::register_style();
		wp_register_script( 'mangaverse-series-list-block', WP_MANGAVERSE_URL . 'assets/build/series-list-block.js', array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-core-data', 'wp-data', 'wp-html-entities', 'wp-i18n', 'wp-server-side-render' ), (string) filemtime( WP_MANGAVERSE_DIR . 'assets/build/series-list-block.js' ), true );
		register_block_type( self::BLOCK, array(
			'api_version'          => 3,
			'title'                => __( 'Manga series', 'wp-mangaverse' ),
			'category'             => 'widgets',
			'attributes'           => self::attributes(),
			'editor_script'        => 'mangaverse-series-list-block',
			'editor_style_handles' => array( 'mangaverse-series' ),
			'render_callback'      => array( self::class, 'render' ),
			'supports'             => array( 'html' => false, 'align' => array( 'wide', 'full' ) ),
		) );
		add_shortcode( 'mangaverse_series', array( self::class, 'shortcode' ) );
		register_block_pattern( 'mangaverse/home', array(
			'title'       => __( 'Manga homepage', 'wp-mangaverse' ),
			'description' => __( 'Latest updates, popular and new series.', 'wp-mangaverse' ),
			'categories'  => array( 'featured' ),
			'content'     => implode( "\n\n", array_map( static fn( string $source ): string => '<!-- wp:' . self::BLOCK . ' {"source":"' . $source . '"} /-->', array( 'updated', 'popular', 'newest' ) ) ),
		) );
	}

	public static function shortcode( $attributes ): string {
		$attributes = shortcode_atts( array_map( static fn( array $schema ) => $schema['default'], self::attributes() ), (array) $attributes, 'mangaverse_series' );
		$attributes['more'] = ! in_array( strtolower( (string) $attributes['more'] ), array( '0', '', 'no', 'false' ), true );
		return self::render( $attributes );
	}

	public static function heading( string $source, string $period ): string {
		if ( 'popular' === $source ) {
			return array(
				'week'  => __( 'Popular this week', 'wp-mangaverse' ),
				'month' => __( 'Popular this month', 'wp-mangaverse' ),
			)[ $period ] ?? __( 'Most popular', 'wp-mangaverse' );
		}
		return 'newest' === $source ? __( 'New series', 'wp-mangaverse' ) : __( 'Latest updates', 'wp-mangaverse' );
	}

	/**
	 * Subquery giving series_id and views for a period.
	 */
	public static function views_sql( string $period ): string {
		if ( isset( self::DAYS[ $period ] ) ) {
			$since = gmdate( 'Y-m-d', time() - ( self::DAYS[ $period ] - 1 ) * DAY_IN_SECONDS );
			return 'SELECT series_id, SUM(views) AS views FROM ' . Tables::name( Tables::VIEWS ) . " WHERE view_day >= '{$since}' GROUP BY series_id";
		}
		return 'SELECT series_id, SUM(view_count) AS views FROM ' . Tables::name( Tables::CHAPTERS ) . " WHERE status = 'published' GROUP BY series_id";
	}

	/** @return array<int, int> Series ID => views, in display order. */
	private static function find( string $source, string $period, int $count, string $genre ): array {
		global $wpdb;
		$chapters = Tables::name( Tables::CHAPTERS );
		$term     = '' === $genre ? null : get_term_by( 'slug', sanitize_title( $genre ), Taxonomies::GENRE );
		if ( '' !== $genre && ! $term ) {
			return array();
		}
		// Series without a readable chapter would only disappoint here.
		$sql  = "SELECT p.ID, COALESCE(v.views, 0) AS views FROM {$wpdb->posts} p INNER JOIN (SELECT series_id, MAX(release_date) AS latest FROM {$chapters} WHERE status = 'published' AND page_count > 0 GROUP BY series_id) c ON c.series_id = p.ID LEFT JOIN (" . self::views_sql( $period ) . ') v ON v.series_id = p.ID';
		$args = array();
		if ( $term ) {
			$ids    = array_merge( array( $term->term_id ), get_term_children( $term->term_id, Taxonomies::GENRE ) );
			$sql   .= " INNER JOIN (SELECT DISTINCT r.object_id FROM {$wpdb->term_relationships} r INNER JOIN {$wpdb->term_taxonomy} t ON t.term_taxonomy_id = r.term_taxonomy_id WHERE t.taxonomy = %s AND t.term_id IN (" . implode( ',', array_map( 'intval', $ids ) ) . ')) g ON g.object_id = p.ID';
			$args[] = Taxonomies::GENRE;
		}
		$order  = array( 'popular' => 'views DESC, c.latest DESC', 'newest' => 'p.post_date DESC' )[ $source ] ?? 'c.latest DESC';
		$sql   .= " WHERE p.post_type = %s AND p.post_status = 'publish' AND p.post_password = '' ORDER BY {$order}, p.ID DESC LIMIT %d";
		$args[] = PostTypes::POST_TYPE;
		$args[] = $count;
		$rows   = $wpdb->get_results( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return array_map( 'intval', array_column( $rows, 'views', 'ID' ) );
	}

	public static function render( array $attributes ): string {
		$defaults = self::attributes();
		foreach ( $defaults as $name => $schema ) {
			$value = $attributes[ $name ] ?? $schema['default'];
			if ( isset( $schema['enum'] ) && ! in_array( $value, $schema['enum'], true ) ) {
				$value = $schema['default'];
			}
			$attributes[ $name ] = isset( $schema['minimum'] ) ? max( $schema['minimum'], min( $schema['maximum'], (int) $value ) ) : $value;
		}
		$series = self::find( $attributes['source'], $attributes['period'], $attributes['count'], (string) $attributes['genre'] );
		$title  = trim( (string) $attributes['title'] );
		$title  = '' === $title ? self::heading( $attributes['source'], $attributes['period'] ) : $title;
		$is_editor = defined( 'REST_REQUEST' ) && REST_REQUEST;
		if ( ! $series ) {
			// Visitors see nothing; editors see why.
			return $is_editor ? '<p>' . esc_html( $title . ': ' . __( 'no published series to show yet.', 'wp-mangaverse' ) ) . '</p>' : '';
		}
		ChapterList::enqueue_style();
		$posts  = get_posts( array( 'post_type' => PostTypes::POST_TYPE, 'post__in' => array_keys( $series ), 'orderby' => 'post__in', 'posts_per_page' => count( $series ), 'suppress_filters' => true ) );
		$latest = Catalog::latest_chapters( array_keys( $series ) );
		$base   = '' !== $attributes['genre'] ? get_term_link( sanitize_title( $attributes['genre'] ), Taxonomies::GENRE ) : get_post_type_archive_link( PostTypes::POST_TYPE );
		$more   = add_query_arg( 'updated' === $attributes['source'] ? array() : array( 'mv_sort' => $attributes['source'] ), is_wp_error( $base ) ? '' : (string) $base );
		$class  = 'mangaverse-list';
		$wrap   = $is_editor || ! \WP_Block_Supports::$block_to_render ? 'class="' . $class . '"' : get_block_wrapper_attributes( array( 'class' => $class ) );
		ob_start();
		?>
		<section <?php echo $wrap; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by WordPress. ?>>
			<div class="mangaverse-list__head">
				<h2><?php echo esc_html( $title ); ?></h2>
				<?php if ( $attributes['more'] && $more ) : ?><a href="<?php echo esc_url( $more ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: list title. */ __( 'See all: %s', 'wp-mangaverse' ), $title ) ); ?>"><?php esc_html_e( 'See all', 'wp-mangaverse' ); ?></a><?php endif; ?>
			</div>
			<div class="mangaverse-list__grid" style="--mv-columns:<?php echo esc_attr( (string) $attributes['columns'] ); ?>">
				<?php
				foreach ( $posts as $index => $post ) {
					$rank = 'popular' === $attributes['source'] && $series[ $post->ID ] > 0 ? $index + 1 : 0;
					Catalog::render_card( $post, $latest[ $post->ID ] ?? null, 'h3', sprintf( '(max-width: 640px) 45vw, %dpx', intdiv( 1200, $attributes['columns'] ) ), $rank );
				}
				?>
			</div>
		</section>
		<?php
		return (string) ob_get_clean();
	}
}
