<?php
/** Loaded only from Rank Math's provider filter, when its interface exists. */
namespace WP_Mangaverse\Core;

defined( 'ABSPATH' ) || exit;

final class RankMathChapterSitemap implements \RankMath\Sitemap\Providers\Provider {
	use SeoPluginSitemap;

	protected function base_url( string $file ): string {
		return \RankMath\Sitemap\Router::get_base_url( $file );
	}
}
