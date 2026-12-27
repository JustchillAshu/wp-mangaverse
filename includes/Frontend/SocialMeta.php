<?php
/**
 * Social sharing tags and schema.org data for series and chapter pages.
 *
 * @package WP_Mangaverse
 */

namespace WP_Mangaverse\Frontend;

use WP_Mangaverse\Core\PostTypes;
use WP_Mangaverse\Core\RewriteRules;
use WP_Mangaverse\Core\Taxonomies;

defined( 'ABSPATH' ) || exit;

final class SocialMeta {

	public static function render(): void {
		if ( ! is_singular( PostTypes::POST_TYPE ) ) {
			return;
		}
		$series = get_queried_object();
		if ( ! $series instanceof \WP_Post || 'publish' !== $series->post_status || '' !== $series->post_password ) {
			return;
		}
		$is_chapter = (bool) get_query_var( RewriteRules::QUERY_VAR );
		$chapter    = $is_chapter ? ChapterSeo::indexable_context() : null;
		if ( $is_chapter && ! $chapter ) {
			return;
		}

		if ( self::should_output_tags() ) {
			self::render_tags( $series, $chapter );
		}

		// JSON_HEX_TAG keeps titles from closing the script element.
		printf(
			"<script type=\"application/ld+json\">%s</script>\n",
			wp_json_encode( self::graph( $series, $chapter ), JSON_HEX_TAG | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		);
	}

	/** SEO plugins print their own description and sharing tags. */
	private static function should_output_tags(): bool {
		$handled = defined( 'WPSEO_VERSION' ) || defined( 'RANK_MATH_VERSION' ) || defined( 'AIOSEO_VERSION' ) || defined( 'SEOPRESS_VERSION' );
		return (bool) apply_filters( 'wp_mangaverse_output_social_tags', ! $handled );
	}

	private static function render_tags( \WP_Post $series, ?array $chapter ): void {
		$description = self::description( $series, $chapter );
		$image       = self::image( $series );
		$properties  = array(
			'og:type'        => 'article',
			'og:site_name'   => self::plain( get_bloginfo( 'name' ) ),
			'og:locale'      => get_locale(),
			'og:title'       => $chapter ? self::plain( ChapterSeo::title() ) : self::plain( get_the_title( $series ) ),
			'og:description' => $description,
			'og:url'         => $chapter ? ChapterSeo::canonical() : get_permalink( $series ),
		);
		if ( $image ) {
			$properties['og:image']        = $image['url'];
			$properties['og:image:width']  = $image['width'];
			$properties['og:image:height'] = $image['height'];
			$properties['og:image:alt']    = self::plain( get_the_title( $series ) );
		}

		if ( '' !== $description ) {
			printf( "<meta name=\"description\" content=\"%s\">\n", esc_attr( $description ) );
		}
		foreach ( array_filter( $properties ) as $property => $content ) {
			printf( "<meta property=\"%s\" content=\"%s\">\n", esc_attr( $property ), esc_attr( (string) $content ) );
		}
		// X/Twitter falls back to the og: values for title, description and image.
		printf( "<meta name=\"twitter:card\" content=\"%s\">\n", $image ? 'summary_large_image' : 'summary' );
	}

	private static function graph( \WP_Post $series, ?array $chapter ): array {
		$url         = get_permalink( $series );
		$name        = self::plain( get_the_title( $series ) );
		$series_node = array( '@type' => 'ComicSeries', '@id' => $url . '#series', 'name' => $name, 'url' => $url );
		$crumbs      = array(
			array( self::plain( post_type_archive_title( '', false ) ?: __( 'Manga Series', 'wp-mangaverse' ) ), get_post_type_archive_link( PostTypes::POST_TYPE ) ),
			array( $name, $url ),
		);
		$image       = self::image( $series );

		if ( $chapter ) {
			$canonical = ChapterSeo::canonical();
			$heading   = self::plain( ChapterSeo::heading( $chapter ) );
			$node      = array(
				'@type'         => 'ComicIssue',
				'@id'           => $canonical . '#chapter',
				'name'          => $heading,
				'url'           => $canonical,
				'issueNumber'   => ChapterSeo::number( $chapter ),
				'numberOfPages' => $chapter['page_count'],
				'isPartOf'      => $series_node,
			);
			if ( $chapter['release_date'] ) {
				$node['datePublished'] = substr( $chapter['release_date'], 0, 10 );
			}
			$crumbs[] = array( $heading, $canonical );
		} else {
			$node = $series_node;
			$text = self::description( $series, null );
			if ( '' !== $text ) {
				$node['description'] = $text;
			}
			$genres = self::terms( $series, Taxonomies::GENRE );
			if ( $genres ) {
				$node['genre'] = $genres;
			}
			foreach ( array( 'author' => Taxonomies::AUTHOR, 'illustrator' => Taxonomies::ARTIST ) as $property => $taxonomy ) {
				$people = self::terms( $series, $taxonomy );
				if ( $people ) {
					$node[ $property ] = array_map( static fn( string $person ): array => array( '@type' => 'Person', 'name' => $person ), $people );
				}
			}
		}
		if ( $image ) {
			$node['image'] = $image['url'];
		}

		$items = array();
		foreach ( $crumbs as $index => [ $label, $link ] ) {
			$items[] = array( '@type' => 'ListItem', 'position' => $index + 1, 'name' => $label, 'item' => $link );
		}
		return array( '@context' => 'https://schema.org', '@graph' => array( $node, array( '@type' => 'BreadcrumbList', 'itemListElement' => $items ) ) );
	}

	private static function description( \WP_Post $series, ?array $chapter ): string {
		if ( $chapter ) {
			return self::plain( sprintf( /* translators: 1: series title, 2: chapter heading. */ __( 'Read %1$s %2$s online.', 'wp-mangaverse' ), get_the_title( $series ), ChapterSeo::heading( $chapter ) ) );
		}
		$text = '' !== $series->post_excerpt ? $series->post_excerpt : excerpt_remove_blocks( $series->post_content );
		return self::plain( wp_trim_words( strip_shortcodes( $text ), 40, '…' ) );
	}

	/** @return array{url: string, width: int, height: int}|null */
	private static function image( \WP_Post $series ): ?array {
		$source = wp_get_attachment_image_src( (int) get_post_thumbnail_id( $series ), 'large' );
		return $source ? array( 'url' => $source[0], 'width' => (int) $source[1], 'height' => (int) $source[2] ) : null;
	}

	/** @return string[] */
	private static function terms( \WP_Post $series, string $taxonomy ): array {
		$terms = get_the_terms( $series, $taxonomy );
		return is_array( $terms ) ? array_map( array( self::class, 'plain' ), wp_list_pluck( $terms, 'name' ) ) : array();
	}

	/** Titles arrive with HTML entities; tags and JSON need the plain characters. */
	private static function plain( string $text ): string {
		return trim( html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}
}
