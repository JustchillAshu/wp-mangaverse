<?php
/**
 * Search metadata for chapter pages.
 *
 * WordPress treats a chapter request as its parent series, so without these
 * filters every chapter would claim the series' title and canonical URL.
 *
 * @package WP_Mangaverse
 */

namespace WP_Mangaverse\Frontend;

use WP_Mangaverse\Core\RewriteRules;

defined( 'ABSPATH' ) || exit;

final class ChapterSeo {

	private static array|\WP_Error|null $context = null;

	/** Runs on 'wp', once the main query is known. */
	public static function register(): void {
		if ( is_admin() || ! get_query_var( RewriteRules::QUERY_VAR ) ) {
			return;
		}
		self::$context = Reader::context();

		add_filter( 'document_title_parts', array( self::class, 'title_parts' ) );
		add_filter( 'get_canonical_url', array( self::class, 'canonical' ) );
		add_filter( 'wp_robots', array( self::class, 'robots' ), PHP_INT_MAX );

		// Yoast SEO and Rank Math replace the core tags with their own.
		foreach ( array( 'wpseo_title', 'wpseo_opengraph_title', 'wpseo_twitter_title', 'rank_math/frontend/title' ) as $hook ) {
			add_filter( $hook, array( self::class, 'plugin_title' ) );
		}
		foreach ( array( 'wpseo_canonical', 'wpseo_opengraph_url', 'rank_math/frontend/canonical' ) as $hook ) {
			add_filter( $hook, array( self::class, 'canonical' ) );
		}
		foreach ( array( 'wpseo_metadesc', 'wpseo_opengraph_desc', 'wpseo_twitter_description', 'rank_math/frontend/description' ) as $hook ) {
			add_filter( $hook, array( self::class, 'plugin_description' ) );
		}
		add_filter( 'rank_math/frontend/robots', array( self::class, 'rank_math_robots' ) );
	}

	/** Must agree with Core\Sitemaps: published, unlocked and containing pages. */
	public static function is_indexable(): bool {
		return is_array( self::$context ) && ! self::$context['is_locked'] && self::$context['page_count'] > 0;
	}

	/** The current chapter, or null when it must not be indexed or shared. */
	public static function indexable_context(): ?array {
		return self::is_indexable() ? self::$context : null;
	}

	public static function number( array $context ): string {
		return rtrim( rtrim( $context['chapter_number'], '0' ), '.' );
	}

	public static function heading( array|\WP_Error $context ): string {
		if ( $context instanceof \WP_Error ) {
			return __( 'Chapter unavailable', 'wp-mangaverse' );
		}
		$heading = sprintf( /* translators: %s: chapter number. */ __( 'Chapter %s', 'wp-mangaverse' ), self::number( $context ) );
		return $context['title'] ? $heading . ' — ' . $context['title'] : $heading;
	}

	public static function title(): string {
		$heading = self::heading( self::$context );
		return is_array( self::$context )
			? wp_strip_all_tags( get_the_title( self::$context['series_id'] ) ) . ' ' . $heading
			: $heading;
	}

	public static function title_parts( array $parts ): array {
		$parts['title'] = self::title();
		return $parts;
	}

	public static function plugin_title(): string {
		return self::title() . ' - ' . get_bloginfo( 'name', 'display' );
	}

	/** Unreadable chapters get none, so they never repeat the series' text. */
	public static function plugin_description(): string {
		$series = is_array( self::$context ) ? get_post( self::$context['series_id'] ) : null;
		return $series && self::is_indexable() ? SocialMeta::description( $series, self::$context ) : '';
	}

	/** An empty value makes WordPress and the SEO plugins omit the tag. */
	public static function canonical(): string {
		return self::is_indexable() ? RewriteRules::chapter_url( self::$context['series_id'], self::$context['slug'] ) : '';
	}

	public static function robots( array $robots ): array {
		return self::is_indexable() ? $robots : array( 'noindex' => true, 'follow' => true );
	}

	public static function rank_math_robots( array $robots ): array {
		return self::is_indexable() ? $robots : array( 'index' => 'noindex', 'follow' => 'follow' );
	}
}
