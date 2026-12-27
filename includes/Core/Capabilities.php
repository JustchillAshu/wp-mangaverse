<?php
/**
 * Roles and capability matrix (spec §11.9).
 *
 * Matrix:
 *  - Reader (any logged-in user): core 'read' — public chapters + own history/bookmarks/unlocks
 *  - Scanlator: create series, upload/ingest chapters, edit OWN series, assign terms
 *  - Editor:  everything Scanlator has + edit/delete others' series, lock/coin price,
 *             Fast Pass rules, takedown (private), manage terms
 *  - Administrator: everything, including storage drivers / MediaShield / plugin settings
 *
 * @package WP_Mangaverse
 */

namespace WP_Mangaverse\Core;

defined( 'ABSPATH' ) || exit;

final class Capabilities {

	public const ROLES_VERSION = '1.0.0';

	public const OPTION_ROLES_VERSION = 'wp_mangaverse_roles_version';

	public const SCANLATOR_ROLE = 'mangaverse_scanlator';

	/* CPT primitives (mapped in PostTypes). */
	public const EDIT_SERIES         = 'mangaverse_edit_series';
	public const EDIT_OTHERS_SERIES  = 'mangaverse_edit_others_series';
	public const PUBLISH_SERIES      = 'mangaverse_publish_series';
	public const EDIT_PUBLISHED      = 'mangaverse_edit_published_series';
	public const DELETE_PUBLISHED     = 'mangaverse_delete_published_series';
	public const READ_PRIVATE_SERIES = 'mangaverse_read_private_series';

	/* Workflow caps. */
	public const UPLOAD_CHAPTERS = 'mangaverse_upload_chapters';
	public const MANAGE_CHAPTERS = 'mangaverse_manage_chapters'; // lock, coin price, Fast Pass rules.
	public const TAKEDOWN        = 'mangaverse_takedown';        // status = private + purge.
	public const MANAGE_SETTINGS = 'mangaverse_manage_settings'; // storage, MediaShield, plugin settings.

	/* Taxonomy caps (assigned in Taxonomies). */
	public const ASSIGN_TERMS = 'mangaverse_assign_terms';
	public const MANAGE_TERMS = 'mangaverse_manage_terms';

	/**
	 * Runs on every init; rebuilds roles only when the version is stale.
	 */
	public static function register(): void {
		if ( self::ROLES_VERSION !== get_option( self::OPTION_ROLES_VERSION ) ) {
			self::install();
		}
	}

	public static function scanlator_caps(): array {
		return array(
			'read'                  => true,
			self::EDIT_SERIES       => true,
			self::PUBLISH_SERIES    => true,
			self::EDIT_PUBLISHED    => true,
			self::DELETE_PUBLISHED  => true,
			self::UPLOAD_CHAPTERS   => true,
			self::ASSIGN_TERMS      => true,
		);
	}

	public static function editor_caps(): array {
		return self::scanlator_caps() + array(
			self::EDIT_OTHERS_SERIES  => true,
			self::MANAGE_TERMS        => true,
			self::MANAGE_CHAPTERS     => true,
			self::TAKEDOWN            => true,
		);
	}

	public static function admin_caps(): array {
		return self::editor_caps() + array(
			'manage_options'      => true,
			self::MANAGE_SETTINGS => true,
		);
	}

	public static function install(): void {
		// Scanlator role (created fresh with a clean cap set).
		add_role(
			self::SCANLATOR_ROLE,
			__( 'Scanlator', 'wp-mangaverse' ),
			self::scanlator_caps()
		);

		// Existing roles may already hold a stale set — remove our caps first, then grant.
		$grant = array(
			'administrator' => self::admin_caps(),
			'editor'        => self::editor_caps(),
		);

		foreach ( $grant as $role_name => $caps ) {
			$role = get_role( $role_name );
			if ( null === $role ) {
				continue;
			}

			foreach ( self::all_caps() as $cap ) {
				$role->remove_cap( $cap );
			}

			foreach ( $caps as $cap => $granted ) {
				$role->add_cap( $cap );
			}
		}

		// Rescanlator role always gets its exact set (add_role is a no-op if it exists).
		$scanlator = get_role( self::SCANLATOR_ROLE );
		if ( null !== $scanlator ) {
			foreach ( self::all_caps() as $cap ) {
				$scanlator->remove_cap( $cap );
			}
			foreach ( self::scanlator_caps() as $cap => $granted ) {
				$scanlator->add_cap( $cap );
			}
		}

		update_option( self::OPTION_ROLES_VERSION, self::ROLES_VERSION );
	}

	/**
	 * Every capability this plugin owns (used for clean re-grants).
	 *
	 * @return string[]
	 */
	public static function all_caps(): array {
		return array(
			self::EDIT_SERIES,
			self::EDIT_OTHERS_SERIES,
			self::PUBLISH_SERIES,
			self::EDIT_PUBLISHED,
			self::DELETE_PUBLISHED,
			self::READ_PRIVATE_SERIES,
			self::UPLOAD_CHAPTERS,
			self::MANAGE_CHAPTERS,
			self::TAKEDOWN,
			self::MANAGE_SETTINGS,
			self::ASSIGN_TERMS,
			self::MANAGE_TERMS,
		);
	}
}
