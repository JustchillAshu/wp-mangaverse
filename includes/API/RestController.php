<?php
/** Public, user-independent chapter API. */
namespace WP_Mangaverse\API;

use WP_Mangaverse\API\Endpoints\Chapters;
use WP_Mangaverse\API\Endpoints\Library;
use WP_Mangaverse\API\Endpoints\PaidChapters;
use WP_Mangaverse\API\Endpoints\UserState;
use WP_Mangaverse\API\Endpoints\Views;

defined( 'ABSPATH' ) || exit;

final class RestController {
	public const REST_NAMESPACE = 'wp-mangaverse/v1';

	public static function register(): void {
		( new Chapters() )->register_routes();
		( new UserState() )->register_routes();
		( new Library() )->register_routes();
		( new Views() )->register_routes();
		( new PaidChapters() )->register_routes();
	}
}
