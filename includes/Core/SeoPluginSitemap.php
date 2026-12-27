<?php
/** Shared provider methods: Yoast SEO and Rank Math use the same interface shape. */
namespace WP_Mangaverse\Core;

defined( 'ABSPATH' ) || exit;

trait SeoPluginSitemap {

	abstract protected function base_url( string $file ): string;

	public function handles_type( $type ) {
		return Sitemaps::NAME === $type;
	}

	public function get_index_links( $max_entries ) {
		$pages = (int) ceil( Sitemaps::count() / max( 1, (int) $max_entries ) );
		$links = array();
		for ( $page = 1; $page <= $pages; $page++ ) {
			$links[] = array( 'loc' => $this->base_url( Sitemaps::NAME . '-sitemap' . ( $pages > 1 ? $page : '' ) . '.xml' ) );
		}
		return $links;
	}

	public function get_sitemap_links( $type, $max_entries, $current_page ) {
		return array_map(
			static fn( array $entry ): array => array( 'loc' => $entry['loc'], 'mod' => $entry['lastmod'] ?? '' ),
			Sitemaps::entries( (int) $current_page, (int) $max_entries )
		);
	}
}
