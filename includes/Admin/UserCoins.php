<?php
/** Coins on the user profile screen, for support cases. */
namespace WP_Mangaverse\Admin;

use WP_Mangaverse\Core\Capabilities;
use WP_Mangaverse\Core\Wallet;

defined( 'ABSPATH' ) || exit;

final class UserCoins {

	public static function register(): void {
		foreach ( array( 'show_user_profile', 'edit_user_profile' ) as $hook ) {
			add_action( $hook, array( self::class, 'render' ) );
		}
		foreach ( array( 'personal_options_update', 'edit_user_profile_update' ) as $hook ) {
			add_action( $hook, array( self::class, 'save' ) );
		}
	}

	public static function render( \WP_User $user ): void {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			return;
		}
		$until = Wallet::member_until( $user->ID );
		wp_nonce_field( 'mangaverse_coins_' . $user->ID, 'mangaverse_coins_nonce' );
		?>
		<h2><?php esc_html_e( 'Manga coins', 'wp-mangaverse' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr><th><?php esc_html_e( 'Balance', 'wp-mangaverse' ); ?></th><td><strong><?php echo esc_html( number_format_i18n( Wallet::balance( $user->ID ) ) ); ?></strong><?php echo $until ? ' &middot; ' . esc_html( sprintf( /* translators: %s: date. */ __( 'member until %s', 'wp-mangaverse' ), wp_date( get_option( 'date_format' ), $until ) ) ) : ''; ?></td></tr>
			<tr><th><label for="mangaverse_adjust"><?php esc_html_e( 'Add or remove', 'wp-mangaverse' ); ?></label></th><td><input type="number" id="mangaverse_adjust" name="mangaverse_adjust" step="1" min="-1000000" max="1000000" value=""> <p class="description"><?php esc_html_e( 'For example 50, or -50 to take coins away. The reader sees this in their history.', 'wp-mangaverse' ); ?></p></td></tr>
		</table>
		<?php
	}

	public static function save( int $user_id ): void {
		$coins = (int) ( $_POST['mangaverse_adjust'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! $coins || ! current_user_can( Capabilities::MANAGE_SETTINGS ) || ! wp_verify_nonce( sanitize_key( $_POST['mangaverse_coins_nonce'] ?? '' ), 'mangaverse_coins_' . $user_id ) ) {
			return;
		}
		Wallet::adjust( $user_id, max( -1000000, min( 1000000, $coins ) ) );
	}
}
