<?php
/**
 * Sells coins through WooCommerce.
 *
 * Any product with a "Manga coins" amount is a coin pack. WooCommerce takes the
 * payment; coins follow the order: added once it is paid, taken back when it is
 * refunded or cancelled.
 *
 * @package WP_Mangaverse
 */

namespace WP_Mangaverse\Integrations;

use WP_Mangaverse\Core\Wallet;

defined( 'ABSPATH' ) || exit;

final class WooCommerce {

	/** Coins per unit, on products and copied to order items at checkout. */
	public const META = '_mangaverse_coins';

	public static function is_active(): bool {
		return class_exists( \WooCommerce::class );
	}

	/** Safe without WooCommerce: these hooks then never fire. */
	public static function register(): void {
		add_action( 'before_woocommerce_init', static function (): void {
			if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
				\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', WP_MANGAVERSE_FILE, true );
				\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', WP_MANGAVERSE_FILE, true );
			}
		} );
		add_action( 'woocommerce_product_options_general_product_data', array( self::class, 'product_field' ) );
		add_action( 'woocommerce_admin_process_product_object', array( self::class, 'save_product' ) );
		add_action( 'woocommerce_checkout_create_order_line_item', array( self::class, 'keep_amount' ), 10, 4 );
		add_filter( 'woocommerce_order_item_needs_processing', array( self::class, 'needs_processing' ), 10, 2 );
		add_filter( 'woocommerce_checkout_registration_required', array( self::class, 'require_account' ) );
		add_filter( 'woocommerce_checkout_registration_enabled', array( self::class, 'require_account' ) );
		foreach ( array( 'woocommerce_payment_complete', 'woocommerce_order_status_changed', 'woocommerce_order_refunded' ) as $hook ) {
			add_action( $hook, array( self::class, 'settle' ), 20 );
		}
		// This one passes the refund first and the order second.
		add_action( 'woocommerce_refund_deleted', static fn( $refund_id, $order_id ) => self::settle( $order_id ), 20, 2 );
		add_action( 'woocommerce_order_details_after_order_table', array( self::class, 'order_link' ) );
	}

	public static function product_field(): void {
		woocommerce_wp_text_input( array(
			'id'                => self::META,
			'label'             => __( 'Manga coins', 'wp-mangaverse' ),
			'type'              => 'number',
			'custom_attributes' => array( 'min' => '0', 'step' => '1' ),
			'desc_tip'          => true,
			'description'       => __( 'Coins the buyer receives for each one sold. Leave empty for normal products. Coin packs should be virtual.', 'wp-mangaverse' ),
		) );
	}

	/** WooCommerce has checked the nonce and permissions. */
	public static function save_product( \WC_Product $product ): void {
		$coins = absint( $_POST[ self::META ] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$coins ? $product->update_meta_data( self::META, $coins ) : $product->delete_meta_data( self::META );
	}

	public static function product_coins( $product ): int {
		return $product instanceof \WC_Product ? absint( $product->get_meta( self::META ) ) : 0;
	}

	/** Orders keep the amount that was advertised, even if the product changes later. */
	public static function keep_amount( \WC_Order_Item_Product $item, $key, $values, $order ): void {
		if ( $coins = self::product_coins( $item->get_product() ) ) {
			$item->update_meta_data( self::META, $coins );
		}
	}

	private static function item_coins( $item ): int {
		if ( ! $item instanceof \WC_Order_Item_Product ) {
			return 0;
		}
		$kept = $item->get_meta( self::META );
		return '' !== $kept ? absint( $kept ) : self::product_coins( $item->get_product() );
	}

	/** Orders holding only coins complete as soon as they are paid. */
	public static function needs_processing( bool $needed, $product ): bool {
		return self::product_coins( $product ) && $product->is_virtual() ? false : $needed;
	}

	/** Coins need an account to go to. */
	public static function require_account( bool $required ): bool {
		$cart = function_exists( 'WC' ) && WC()->cart ? WC()->cart->get_cart() : array();
		foreach ( $cart as $line ) {
			if ( self::product_coins( $line['data'] ?? null ) ) {
				return true;
			}
		}
		return $required;
	}

	/** Gives the buyer exactly the coins this order is worth right now. */
	public static function settle( $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || ! $order->get_customer_id() ) {
			return;
		}
		$ordered = $owed = 0;
		// "Processing" is not always paid (cash on delivery), so a payment date is required too.
		$paid = $order->get_date_paid() && $order->has_status( wc_get_is_paid_statuses() );
		foreach ( $order->get_items() as $item_id => $item ) {
			$coins = self::item_coins( $item );
			if ( ! $coins ) {
				continue;
			}
			$total    = $coins * $item->get_quantity();
			$ordered += $total;
			$returned = $coins * abs( $order->get_qty_refunded_for_item( $item_id ) );
			$price    = (float) $item->get_total();
			// Refunds by amount instead of quantity count proportionally.
			$by_money = $price > 0 ? (int) ceil( $total * min( 1, abs( (float) $order->get_total_refunded_for_item( $item_id ) ) / $price ) ) : 0;
			$owed    += max( 0, $total - max( $returned, $by_money ) );
		}
		if ( ! $ordered ) {
			return;
		}
		$result = Wallet::settle_order( $order->get_customer_id(), $order->get_id(), $paid ? $owed : 0 );
		if ( is_wp_error( $result ) ) {
			// Rare: the wallet was busy. The note tells the shop how to repeat it.
			$order->add_order_note( __( 'Manga coins could not be updated for this order. Change its status and back to try again.', 'wp-mangaverse' ) );
		}
	}

	/** @return \WC_Product[] Coin packs on sale, smallest first. */
	public static function packs(): array {
		if ( ! self::is_active() ) {
			return array();
		}
		$ids = get_posts( array( 'post_type' => 'product', 'post_status' => 'publish', 'posts_per_page' => 24, 'fields' => 'ids', 'meta_key' => self::META, 'meta_value' => 0, 'meta_compare' => '>', 'meta_type' => 'NUMERIC', 'orderby' => 'meta_value_num', 'order' => 'ASC' ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		return array_filter( array_map( 'wc_get_product', $ids ), static fn( $product ): bool => $product instanceof \WC_Product && $product->is_type( 'simple' ) && $product->is_purchasable() && $product->is_in_stock() );
	}

	public static function buy_url( \WC_Product $product ): string {
		return add_query_arg( 'add-to-cart', $product->get_id(), wc_get_checkout_url() );
	}

	/** @return int Number of products created. */
	public static function create_packs(): int {
		if ( ! self::is_active() || self::packs() ) {
			return 0;
		}
		foreach ( array( 100 => '1.99', 550 => '9.99', 1200 => '19.99' ) as $coins => $price ) {
			$product = new \WC_Product_Simple();
			/* translators: %s: number of coins. */
			$product->set_name( sprintf( __( '%s coins', 'wp-mangaverse' ), number_format_i18n( $coins ) ) );
			$product->set_regular_price( $price );
			$product->set_virtual( true );
			$product->set_short_description( __( 'Spend coins on locked chapters or a membership.', 'wp-mangaverse' ) );
			$product->update_meta_data( self::META, $coins );
			$product->save();
		}
		return 3;
	}

	public static function order_link( \WC_Order $order ): void {
		$url = \WP_Mangaverse\Frontend\CoinShop::url();
		foreach ( $order->get_items() as $item ) {
			if ( $url && self::item_coins( $item ) ) {
				echo '<p><a class="button" href="' . esc_url( $url ) . '">' . esc_html__( 'See my coins', 'wp-mangaverse' ) . '</a></p>';
				return;
			}
		}
	}
}
