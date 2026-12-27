<?php
/**
 * The manga_series custom post type (spec §4.1).
 *
 * Series lives as a CPT for permalinks, SEO (RankMath/Yoast), sitemaps and
 * OpenGraph; chapters/pages live in custom tables (spec §4.2).
 *
 * @package WP_Mangaverse
 */

namespace WP_Mangaverse\Core;

defined( 'ABSPATH' ) || exit;

final class PostTypes {

	public const POST_TYPE = 'manga_series';

	public static function register(): void {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'              => array(
					'name'               => __( 'Manga Series', 'wp-mangaverse' ),
					'singular_name'      => __( 'Series', 'wp-mangaverse' ),
					'menu_name'          => __( 'Manga', 'wp-mangaverse' ),
					'add_new'            => __( 'Add New Series', 'wp-mangaverse' ),
					'add_new_item'       => __( 'Add New Manga Series', 'wp-mangaverse' ),
					'edit_item'          => __( 'Edit Series', 'wp-mangaverse' ),
					'new_item'           => __( 'New Series', 'wp-mangaverse' ),
					'view_item'          => __( 'View Series', 'wp-mangaverse' ),
					'search_items'       => __( 'Search Series', 'wp-mangaverse' ),
					'not_found'          => __( 'No series found.', 'wp-mangaverse' ),
					'not_found_in_trash' => __( 'No series found in Trash.', 'wp-mangaverse' ),
					'all_items'          => __( 'All Series', 'wp-mangaverse' ),
					'featured_image'     => __( 'Series Cover', 'wp-mangaverse' ),
					'set_featured_image' => __( 'Set series cover', 'wp-mangaverse' ),
				),
				'public'              => true,
				'has_archive'         => 'manga',
				'rewrite'             => array(
					'slug'       => 'manga',
					'with_front' => false,
					'feeds'      => false,
				),
				'menu_position'       => 5,
				'menu_icon'           => 'dashicons-book-alt',
				'supports'            => array( 'title', 'editor', 'thumbnail', 'excerpt', 'comments' ),
				'show_in_rest'        => true,
				'rest_base'           => 'manga-series',
				'map_meta_cap'        => true,
				'capability_type'     => 'post',
				'capabilities'        => array(
					// Meta caps resolved contextually by map_meta_cap (core names kept).
					'edit_post'              => 'edit_post',
					'read_post'              => 'read_post',
					'delete_post'            => 'delete_post',
					// Primitives — every plural mapped so no core 'edit_posts' leaks in.
					'create_posts'           => Capabilities::EDIT_SERIES,
					'edit_posts'             => Capabilities::EDIT_SERIES,
					'edit_private_posts'     => Capabilities::EDIT_SERIES,
					'edit_published_posts'   => Capabilities::EDIT_PUBLISHED,
					'edit_others_posts'      => Capabilities::EDIT_OTHERS_SERIES,
					'publish_posts'          => Capabilities::PUBLISH_SERIES,
					'read_private_posts'     => Capabilities::READ_PRIVATE_SERIES,
					'delete_posts'           => Capabilities::EDIT_SERIES,
					'delete_private_posts'   => Capabilities::EDIT_SERIES,
					'delete_published_posts' => Capabilities::DELETE_PUBLISHED,
					'delete_others_posts'    => Capabilities::EDIT_OTHERS_SERIES,
				),
			)
		);
	}
}
