<?php
/** Loaded only from Yoast SEO's provider filter, when its interface exists. */
namespace WP_Mangaverse\Core;

defined( 'ABSPATH' ) || exit;

final class YoastChapterSitemap implements \WPSEO_Sitemap_Provider {
	use SeoPluginSitemap;

	protected function base_url( string $file ): string {
		return \WPSEO_Sitemaps_Router::get_base_url( $file );
	}
}
