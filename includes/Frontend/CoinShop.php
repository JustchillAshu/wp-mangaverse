<?php
/**
 * Spending coins: the unlock panel on locked chapters and the "My coins" page.
 *
 * @package WP_Mangaverse
 */

namespace WP_Mangaverse\Frontend;

use WP_Mangaverse\Core\ChapterEditor;
use WP_Mangaverse\Core\RewriteRules;
use WP_Mangaverse\Core\Wallet;
use WP_Mangaverse\Integrations\WooCommerce;
use WP_Mangaverse\Settings;

defined( 'ABSPATH' ) || exit;

final class CoinShop {

	public const BLOCK = 'mangaverse/coins';

	public static function register(): void {
		register_block_type( self::BLOCK, array(
			'api_version'     => 3,
			'title'           => __( 'Manga coins', 'wp-mangaverse' ),
			'category'        => 'widgets',
			'editor_script'   => 'mangaverse-library-block',
			'render_callback' => array( self::class, 'render' ),
			'supports'        => array( 'html' => false, 'multiple' => false ),
		) );
		add_shortcode( 'mangaverse_coins', array( self::class, 'render' ) );
		foreach ( array( 'unlock', 'join' ) as $action ) {
			add_action( 'admin_post_mangaverse_' . $action, array( self::class, $action ) );
			add_action( 'admin_post_nopriv_mangaverse_' . $action, array( self::class, 'log_in' ) );
		}
		add_action( 'template_redirect', array( self::class, 'no_cache' ) );
	}

	/** Address of the chosen coins page, or an empty string. */
	public static function url(): string {
		$page = (int) Settings::instance()->get( 'coins_page', 0 );
		return $page && 'publish' === get_post_status( $page ) ? (string) get_permalink( $page ) : '';
	}

	public static function create_page(): int {
		$id = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => __( 'My coins', 'wp-mangaverse' ), 'post_content' => '<!-- wp:' . self::BLOCK . ' /-->', 'comment_status' => 'closed' ) );
		return is_wp_error( $id ) ? 0 : (int) $id;
	}

	/** Balances are personal. */
	public static function no_cache(): void {
		$post = is_singular() ? get_post() : null;
		if ( $post && ( has_block( self::BLOCK, $post ) || has_shortcode( $post->post_content, 'mangaverse_coins' ) ) ) {
			nocache_headers();
			defined( 'DONOTCACHEPAGE' ) || define( 'DONOTCACHEPAGE', true );
		}
	}

	public static function log_in(): void {
		wp_safe_redirect( wp_login_url( wp_get_referer() ?: home_url() ) );
		exit;
	}

	public static function unlock(): void {
		$id      = absint( $_POST['chapter'] ?? 0 );
		check_admin_referer( 'mangaverse_unlock_' . $id );
		$chapter = ChapterEditor::get( $id );
		if ( ! $chapter ) {
			wp_die( esc_html__( 'This chapter is unavailable.', 'wp-mangaverse' ), '', array( 'response' => 404 ) );
		}
		self::finish( Wallet::unlock( get_current_user_id(), $id, absint( $_POST['price'] ?? 0 ) ), RewriteRules::chapter_url( (int) $chapter->series_id, $chapter->slug ) );
	}

	public static function join(): void {
		check_admin_referer( 'mangaverse_join' );
		self::finish( Wallet::join( get_current_user_id(), absint( $_POST['price'] ?? 0 ), absint( $_POST['until'] ?? 0 ) ), wp_get_referer() ?: ( self::url() ?: home_url() ), 'joined' );
	}

	private static function finish( bool|\WP_Error $result, string $url, string $done = '' ): void {
		$url = remove_query_arg( array( 'mv_error', 'mv_done' ), $url );
		if ( is_wp_error( $result ) ) {
			$url = add_query_arg( 'mv_error', $result->get_error_code(), $url );
		} elseif ( $done ) {
			$url = add_query_arg( 'mv_done', $done, $url );
		}
		wp_safe_redirect( $url );
		exit;
	}

	private static function notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$error    = sanitize_key( $_GET['mv_error'] ?? '' );
		$messages = array(
			'not_enough'    => __( 'You don’t have enough coins.', 'wp-mangaverse' ),
			'price_changed' => __( 'The price has changed. Please check it and try again.', 'wp-mangaverse' ),
			'members_only'  => __( 'This chapter is for members only.', 'wp-mangaverse' ),
			'unavailable'   => __( 'That is not available right now.', 'wp-mangaverse' ),
			'busy'          => __( 'Something went wrong and you were not charged. Please try again.', 'wp-mangaverse' ),
		);
		if ( isset( $messages[ $error ] ) ) {
			echo '<p class="mv-coin-notice mv-coin-notice--error" role="alert">' . esc_html( $messages[ $error ] ) . '</p>';
		} elseif ( 'joined' === sanitize_key( $_GET['mv_done'] ?? '' ) ) {
			echo '<p class="mv-coin-notice" role="status">' . esc_html__( 'Welcome! Your membership is active.', 'wp-mangaverse' ) . '</p>';
		}
		// phpcs:enable
	}

	private static function coins( int $amount ): string {
		/* translators: %s: number of coins. */
		return sprintf( _n( '%s coin', '%s coins', $amount, 'wp-mangaverse' ), number_format_i18n( $amount ) );
	}

	private static function form( string $action, string $nonce, array $fields, string $label, bool $secondary = false ): void {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( 'mangaverse_' . $action ); ?>">
			<?php wp_nonce_field( $nonce, '_wpnonce', true ); ?>
			<?php foreach ( $fields as $name => $value ) : ?><input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( (string) $value ); ?>"><?php endforeach; ?>
			<button type="submit" class="wp-element-button<?php echo $secondary ? ' mv-coin-secondary' : ''; ?>"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}

	/** Below the "locked" message in the reader. @param array<string, mixed> $chapter Chapter metadata. */
	public static function render_unlock( array $chapter ): void {
		$price   = (int) $chapter['coin_price'];
		$plan    = Wallet::plan();
		$user    = get_current_user_id();
		$balance = $user ? Wallet::balance( $user ) : 0;
		$here    = RewriteRules::chapter_url( (int) $chapter['series_id'], (string) $chapter['slug'] );
		if ( ! $price && ! $plan ) {
			return;
		}
		?>
		<section class="mv-unlock" aria-label="<?php esc_attr_e( 'Unlock this chapter', 'wp-mangaverse' ); ?>">
			<?php self::notice(); ?>
			<?php if ( ! $user ) : ?>
				<p><?php echo esc_html( $price ? sprintf( /* translators: %s: price. */ __( 'Unlock it for %s.', 'wp-mangaverse' ), self::coins( $price ) ) : __( 'It is for members only.', 'wp-mangaverse' ) ); ?></p>
				<p><a class="wp-element-button" href="<?php echo esc_url( wp_login_url( $here ) ); ?>"><?php esc_html_e( 'Log in to continue', 'wp-mangaverse' ); ?></a></p>
				<?php if ( get_option( 'users_can_register' ) ) : ?><p><a href="<?php echo esc_url( wp_registration_url() ); ?>"><?php esc_html_e( 'Create an account', 'wp-mangaverse' ); ?></a></p><?php endif; ?>
			<?php else : ?>
				<p><?php echo esc_html( sprintf( /* translators: %s: balance. */ __( 'You have %s.', 'wp-mangaverse' ), self::coins( $balance ) ) ); ?></p>
				<div class="mv-unlock__options">
					<?php
					if ( $price && $balance >= $price ) {
						/* translators: %s: price. */
						self::form( 'unlock', 'mangaverse_unlock_' . $chapter['id'], array( 'chapter' => $chapter['id'], 'price' => $price ), sprintf( __( 'Unlock for %s', 'wp-mangaverse' ), self::coins( $price ) ) );
					}
					if ( $plan && $balance >= $plan['price'] ) {
						/* translators: 1: number of days, 2: price. */
						self::form( 'join', 'mangaverse_join', array( 'price' => $plan['price'], 'until' => 0 ), sprintf( __( 'Read everything for %1$d days: %2$s', 'wp-mangaverse' ), $plan['days'], self::coins( $plan['price'] ) ), $price && $balance >= $price );
					}
					?>
				</div>
				<?php if ( ( $price && $balance < $price ) || ( $plan && $balance < $plan['price'] ) ) : ?>
					<p class="mv-unlock__hint">
						<?php
						if ( $price && $balance < $price ) {
							/* translators: %s: price. */
							echo esc_html( sprintf( __( 'This chapter costs %s.', 'wp-mangaverse' ), self::coins( $price ) ) ) . ' ';
						}
						if ( $plan && $balance < $plan['price'] ) {
							/* translators: 1: number of days, 2: price. */
							echo esc_html( sprintf( __( 'A membership opens every chapter for %1$d days and costs %2$s.', 'wp-mangaverse' ), $plan['days'], self::coins( $plan['price'] ) ) );
						}
						?>
					</p>
					<?php if ( self::url() && WooCommerce::packs() ) : ?><p><a class="wp-element-button" href="<?php echo esc_url( self::url() ); ?>"><?php esc_html_e( 'Get coins', 'wp-mangaverse' ); ?></a></p><?php endif; ?>
				<?php endif; ?>
			<?php endif; ?>
		</section>
		<?php
	}

	public static function render(): string {
		ChapterList::enqueue_style();
		$user  = get_current_user_id();
		$plan  = Wallet::plan();
		$packs = WooCommerce::packs();
		ob_start();
		?>
		<div class="mangaverse-library mangaverse-coins">
			<?php self::notice(); ?>
			<?php if ( $user ) : ?>
				<?php $until = Wallet::member_until( $user ); $balance = Wallet::balance( $user ); ?>
				<div class="mangaverse-coins__balance">
					<p><span><?php esc_html_e( 'Your balance', 'wp-mangaverse' ); ?></span><strong><?php echo esc_html( self::coins( $balance ) ); ?></strong></p>
					<?php if ( $until ) : ?><p><span><?php esc_html_e( 'Member until', 'wp-mangaverse' ); ?></span><strong><?php echo esc_html( wp_date( get_option( 'date_format' ), $until ) ); ?></strong></p><?php endif; ?>
				</div>
			<?php else : ?>
				<p class="mangaverse-library__guest"><a href="<?php echo esc_url( wp_login_url( (string) get_permalink() ) ); ?>"><?php esc_html_e( 'Log in', 'wp-mangaverse' ); ?></a> <?php esc_html_e( 'to see your coins.', 'wp-mangaverse' ); ?></p>
			<?php endif; ?>

			<?php if ( $plan ) : ?>
				<section>
					<h2><?php esc_html_e( 'Membership', 'wp-mangaverse' ); ?></h2>
					<div class="mangaverse-coins__plan">
						<p><strong><?php echo esc_html( sprintf( /* translators: %d: number of days. */ _n( 'Read every locked chapter for %d day', 'Read every locked chapter for %d days', $plan['days'], 'wp-mangaverse' ), $plan['days'] ) ); ?></strong><br><?php echo esc_html( self::coins( $plan['price'] ) ); ?>. <?php esc_html_e( 'It ends by itself; nothing renews automatically.', 'wp-mangaverse' ); ?></p>
						<?php
						if ( $user && $balance >= $plan['price'] ) {
							self::form( 'join', 'mangaverse_join', array( 'price' => $plan['price'], 'until' => $until ), $until ? __( 'Extend membership', 'wp-mangaverse' ) : __( 'Become a member', 'wp-mangaverse' ) );
						} elseif ( $user ) {
							/* translators: %s: missing coins. */
							echo '<p>' . esc_html( sprintf( __( 'You need %s more.', 'wp-mangaverse' ), self::coins( $plan['price'] - $balance ) ) ) . '</p>';
						}
						?>
					</div>
				</section>
			<?php endif; ?>

			<section>
				<h2><?php esc_html_e( 'Get coins', 'wp-mangaverse' ); ?></h2>
				<?php if ( $packs ) : ?>
					<ul class="mangaverse-coins__packs">
						<?php foreach ( $packs as $pack ) : ?>
							<li>
								<strong><?php echo esc_html( self::coins( WooCommerce::product_coins( $pack ) ) ); ?></strong>
								<span><?php echo wp_kses_post( $pack->get_price_html() ); ?></span>
								<a class="wp-element-button" href="<?php echo esc_url( WooCommerce::buy_url( $pack ) ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: product name. */ __( 'Buy %s', 'wp-mangaverse' ), $pack->get_name() ) ); ?>"><?php esc_html_e( 'Buy', 'wp-mangaverse' ); ?></a>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php else : ?>
					<p><?php esc_html_e( 'Coins are not on sale right now.', 'wp-mangaverse' ); ?></p>
				<?php endif; ?>
			</section>

			<?php if ( $user && ( $entries = Wallet::history( $user ) ) ) : ?>
				<section>
					<h2><?php esc_html_e( 'History', 'wp-mangaverse' ); ?></h2>
					<ul class="mangaverse-coins__history">
						<?php foreach ( $entries as $entry ) : ?>
							<li><span><?php echo esc_html( self::describe( $entry ) ); ?><small><?php echo esc_html( wp_date( get_option( 'date_format' ), (int) $entry->created ) ); ?></small></span><b><?php echo esc_html( ( $entry->delta > 0 ? '+' : '−' ) . number_format_i18n( abs( (int) $entry->delta ) ) ); ?></b></li>
						<?php endforeach; ?>
					</ul>
				</section>
			<?php endif; ?>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	private static function describe( object $entry ): string {
		if ( 'unlock' === $entry->reason ) {
			$chapter = ChapterEditor::get( (int) $entry->chapter_id );
			if ( $chapter ) {
				$number = rtrim( rtrim( $chapter->chapter_number, '0' ), '.' );
				/* translators: 1: series title, 2: chapter number. */
				return sprintf( __( 'Unlocked %1$s, chapter %2$s', 'wp-mangaverse' ), html_entity_decode( get_the_title( (int) $chapter->series_id ), ENT_QUOTES, 'UTF-8' ), $number );
			}
			return __( 'Unlocked a chapter', 'wp-mangaverse' );
		}
		return array(
			/* translators: %d: order number. */
			'purchase'   => sprintf( __( 'Bought coins, order %d', 'wp-mangaverse' ), (int) $entry->order_id ),
			/* translators: %d: order number. */
			'refund'     => sprintf( __( 'Refund, order %d', 'wp-mangaverse' ), (int) $entry->order_id ),
			'membership' => __( 'Membership', 'wp-mangaverse' ),
			'adjust'     => __( 'Adjusted by the site', 'wp-mangaverse' ),
		)[ $entry->reason ] ?? $entry->reason;
	}
}
