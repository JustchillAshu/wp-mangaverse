<?php
/**
 * Chapter URLs for WordPress, Yoast SEO and Rank Math sitemaps (spec §11.15).
 *
 * Chapters are table rows rather than posts, so no sitemap discovers them.
 *
 * @package WP_Mangaverse
 */

namespace WP_Mangaverse\Core;

use WP_Mangaverse\Database\Tables;

defined( 'ABSPATH' ) || exit;

final class Sitemaps {

	/** Core provider names must match [a-z]+; also used as the SEO plugins' sitemap type. */
	public const NAME = 'mangachapters';

	public static function register(): void {
		add_action( 'wp_sitemaps_init', array( self::class, 'register_core' ) );
		add_filter( 'wpseo_sitemaps_providers', array( self::class, 'register_yoast' ) );
		add_filter( 'rank_math/sitemap/providers', array( self::class, 'register_rank_math' ) );
		add_filter( 'rank_math/sitemap/enable_caching', array( self::class, 'rank_math_caching' ) );
	}

	public static function register_core( \WP_Sitemaps $sitemaps ): void {
		$sitemaps->registry->add_provider( self::NAME, new ChapterSitemapProvider() );
	}

	public static function register_yoast( array $providers ): array {
		$providers[] = new YoastChapterSitemap();
		return $providers;
	}

	public static function register_rank_math( array $providers ): array {
		$providers[] = new RankMathChapterSitemap();
		return $providers;
	}

	/**
	 * Rank Math caches sitemaps until a post changes, which chapter edits never do.
	 * Skip its cache for the index and the chapter sitemap only.
	 */
	public static function rank_math_caching( mixed $enabled ): mixed {
		return in_array( (string) get_query_var( 'sitemap' ), array( '1', self::NAME ), true ) ? false : $enabled;
	}

	/** Must agree with Frontend\ChapterSeo::is_indexable() and the API's visibility rules. */
	private static function from_where(): string {
		global $wpdb;
		$chapters = Tables::name( Tables::CHAPTERS );
		return "FROM {$chapters} c INNER JOIN {$wpdb->posts} p ON p.ID = c.series_id
			WHERE c.status = 'published' AND c.is_locked = 0 AND c.page_count > 0
			AND p.post_type = '" . PostTypes::POST_TYPE . "' AND p.post_status = 'publish' AND p.post_password = ''";
	}

	public static function count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) ' . self::from_where() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/** @return array<int, array{loc: string, lastmod: string}> */
	public static function entries( int $page, int $per_page ): array {
		global $wpdb;
		$page     = max( 1, $page );
		$per_page = max( 1, $per_page );
		// UNIX_TIMESTAMP undoes the MySQL session timezone used by CURRENT_TIMESTAMP.
		$sql  = 'SELECT c.series_id, c.slug, UNIX_TIMESTAMP(c.updated_at) AS modified ' . self::from_where() . ' ORDER BY c.id ASC LIMIT %d OFFSET %d';
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $per_page, ( $page - 1 ) * $per_page ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( ! $rows ) {
			return array();
		}

		_prime_post_caches( array_values( array_unique( array_map( 'intval', array_column( $rows, 'series_id' ) ) ) ), false, false );

		$entries = array();
		foreach ( $rows as $row ) {
			$entry = array( 'loc' => RewriteRules::chapter_url( (int) $row->series_id, $row->slug ) );
			if ( $row->modified ) {
				$entry['lastmod'] = gmdate( DATE_W3C, (int) $row->modified );
			}
			$entries[] = $entry;
		}
		return $entries;
	}
}
