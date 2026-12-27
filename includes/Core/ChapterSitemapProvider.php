<?php
/** Chapter provider for the WordPress core sitemap. */
namespace WP_Mangaverse\Core;

defined( 'ABSPATH' ) || exit;

final class ChapterSitemapProvider extends \WP_Sitemaps_Provider {

	public function __construct() {
		$this->name        = Sitemaps::NAME;
		$this->object_type = 'mangaverse_chapter';
	}

	public function get_url_list( $page_num, $object_subtype = '' ) {
		return Sitemaps::entries( (int) $page_num, wp_sitemaps_get_max_urls( $this->object_type ) );
	}

	public function get_max_num_pages( $object_subtype = '' ) {
		return (int) ceil( Sitemaps::count() / wp_sitemaps_get_max_urls( $this->object_type ) );
	}
}
