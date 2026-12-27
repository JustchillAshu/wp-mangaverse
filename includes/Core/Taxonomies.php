<?php
/**
 * Series taxonomies (spec §4.1): genre, tag, author, artist, status, type.
 *
 * @package WP_Mangaverse
 */

namespace WP_Mangaverse\Core;

defined( 'ABSPATH' ) || exit;

final class Taxonomies {

	public const GENRE  = 'manga_genre';
	public const TAG    = 'manga_tag';
	public const AUTHOR = 'manga_author';
	public const ARTIST = 'manga_artist';
	public const STATUS = 'manga_status';
	public const TYPE   = 'manga_type';

	public const OPTION_SEEDED = 'wp_mangaverse_default_terms_seeded';

	/**
	 * Closed vocabularies seeded once on first registration (WordPress has no
	 * core `default_terms` taxonomy argument).
	 *
	 * @return array<string, string[]>
	 */
	public static function default_terms(): array {
		return array(
			self::STATUS => array( 'Ongoing', 'Completed', 'Hiatus', 'Dropped' ),
			self::TYPE   => array( 'Manga', 'Manhwa', 'Manhua', 'Webcomic' ),
		);
	}

	/**
	 * @return string[]
	 */
	public static function all(): array {
		return array( self::GENRE, self::TAG, self::AUTHOR, self::ARTIST, self::STATUS, self::TYPE );
	}

	public static function register(): void {
		$capabilities = array(
			'assign_terms' => Capabilities::ASSIGN_TERMS,
			'edit_terms'   => Capabilities::MANAGE_TERMS,
			'delete_terms' => Capabilities::MANAGE_TERMS,
			'manage_terms' => Capabilities::MANAGE_TERMS,
		);

		$definitions = array(
			self::GENRE  => array(
				'label'         => __( 'Genres', 'wp-mangaverse' ),
				'hierarchical'  => true,
				// All slugs are plugin-namespaced: bare 'tag'/'author' would collide
				// with core tag/author archive rules (identical rule keys shadow core).
				'rewrite'       => array( 'slug' => 'manga-genre', 'with_front' => false ),
			),
			self::TAG    => array(
				'label'         => __( 'Tags', 'wp-mangaverse' ),
				'hierarchical'  => false,
				'rewrite'       => array( 'slug' => 'manga-tag', 'with_front' => false ),
			),
			self::AUTHOR => array(
				'label'         => __( 'Authors', 'wp-mangaverse' ),
				'hierarchical'  => false,
				'rewrite'       => array( 'slug' => 'manga-author', 'with_front' => false ),
			),
			self::ARTIST => array(
				'label'         => __( 'Artists', 'wp-mangaverse' ),
				'hierarchical'  => false,
				'rewrite'       => array( 'slug' => 'manga-artist', 'with_front' => false ),
			),
			self::STATUS => array(
				'label'         => __( 'Status', 'wp-mangaverse' ),
				'hierarchical'  => false,
				'rewrite'       => array( 'slug' => 'manga-status', 'with_front' => false ),
			),
			self::TYPE   => array(
				'label'         => __( 'Type', 'wp-mangaverse' ),
				'hierarchical'  => false,
				'rewrite'       => array( 'slug' => 'manga-type', 'with_front' => false ),
			),
		);

		foreach ( $definitions as $taxonomy => $args ) {
			register_taxonomy(
				$taxonomy,
				array( PostTypes::POST_TYPE ),
				array(
					'labels'            => array(
						'name'          => $args['label'],
						'singular_name' => $args['label'],
						'search_items'  => sprintf(
							/* translators: %s: taxonomy label. */
							__( 'Search %s', 'wp-mangaverse' ),
							$args['label']
						),
						'all_items'     => sprintf(
							/* translators: %s: taxonomy label. */
							__( 'All %s', 'wp-mangaverse' ),
							$args['label']
						),
					),
					'public'            => true,
					'show_in_rest'      => true,
					'show_admin_column' => true,
					'hierarchical'      => $args['hierarchical'],
					'rewrite'           => $args['rewrite'],
					'capabilities'      => $capabilities,
				)
			);
		}

		self::seed_default_terms();
	}

	/**
	 * Seeds closed vocabularies exactly once per site (admin deletions stick).
	 */
	private static function seed_default_terms(): void {
		$seeded = get_option( self::OPTION_SEEDED, array() );
		$dirty  = false;

		foreach ( self::default_terms() as $taxonomy => $terms ) {
			if ( in_array( $taxonomy, $seeded, true ) ) {
				continue;
			}

			foreach ( $terms as $slug_or_name ) {
				$result = wp_insert_term( $slug_or_name, $taxonomy );
				if ( is_wp_error( $result ) && 'term_exists' !== $result->get_error_code() ) {
					continue;
				}
			}

			$seeded[] = $taxonomy;
			$dirty    = true;
		}

		if ( $dirty ) {
			update_option( self::OPTION_SEEDED, array_unique( $seeded ) );
		}
	}
}
