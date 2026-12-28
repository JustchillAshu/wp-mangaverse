<?php
/** Pages of locked chapters, for readers who unlocked them. Private and never cached. */
namespace WP_Mangaverse\API\Endpoints;

use WP_Mangaverse\API\RestController;
use WP_Mangaverse\Core\Access;

defined( 'ABSPATH' ) || exit;

final class PaidChapters {
	public function register_routes(): void {
		// "/me/" routes get private, no-store headers from UserState.
		register_rest_route( RestController::REST_NAMESPACE, '/me/chapters/(?P<id>\d+)/pages', array(
			'methods'             => 'GET',
			'permission_callback' => array( new UserState(), 'permission' ),
			'callback'            => array( $this, 'pages' ),
			'args'                => array( 'id' => array( 'type' => 'integer', 'minimum' => 1, 'required' => true ) ),
		) );
	}

	public function pages( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$chapters = new Chapters();
		$chapter  = $chapters->find( (int) $request['id'] );
		if ( $chapter instanceof \WP_Error ) {
			return $chapter;
		}
		if ( ! Access::can_read( $chapter, get_current_user_id() ) ) {
			return new \WP_Error( 'mangaverse_chapter_locked', __( 'This chapter is locked.', 'wp-mangaverse' ), array( 'status' => 403 ) );
		}
		return $chapters->manifest( $chapter );
	}
}
