<?php
/**
 * Coins, chapter unlocks and membership.
 *
 * The ledger is append-only and its sum is the balance. Every change for a user
 * runs under a database lock, so double clicks and parallel requests cannot
 * spend the same coins twice.
 *
 * @package WP_Mangaverse
 */

namespace WP_Mangaverse\Core;

use WP_Mangaverse\Database\Tables;
use WP_Mangaverse\Settings;

defined( 'ABSPATH' ) || exit;

final class Wallet {

	/** User meta: end of the membership as a UTC timestamp. */
	public const MEMBER_META = 'mangaverse_member_until';

	public static function balance( int $user_id ): int {
		global $wpdb;
		$table = Tables::name( Tables::COIN_LEDGER );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(delta), 0) FROM {$table} WHERE user_id = %d", $user_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/** @return object[] Newest first. */
	public static function history( int $user_id, int $limit = 20 ): array {
		global $wpdb;
		$table = Tables::name( Tables::COIN_LEDGER );
		return $wpdb->get_results( $wpdb->prepare( "SELECT *, UNIX_TIMESTAMP(created_at) AS created FROM {$table} WHERE user_id = %d ORDER BY id DESC LIMIT %d", $user_id, $limit ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	public static function member_until( int $user_id ): int {
		$until = (int) get_user_meta( $user_id, self::MEMBER_META, true );
		return $until > time() ? $until : 0;
	}

	/** @return array{price:int,days:int}|null The membership on offer, if any. */
	public static function plan(): ?array {
		$price = (int) Settings::instance()->get( 'membership_price', 0 );
		$days  = (int) Settings::instance()->get( 'membership_days', 30 );
		return $price > 0 && $days > 0 ? array( 'price' => $price, 'days' => $days ) : null;
	}

	/** Manual correction by an administrator. */
	public static function adjust( int $user_id, int $coins ): bool|\WP_Error {
		return self::locked( $user_id, static fn(): bool => self::record( $user_id, $coins, 'adjust' ) );
	}

	/**
	 * Brings the coins credited for an order to the given total. Safe to repeat.
	 *
	 * The balance may drop below zero when spent coins are refunded.
	 */
	public static function settle_order( int $user_id, int $order_id, int $coins ): bool|\WP_Error {
		return self::locked( $user_id, static function () use ( $user_id, $order_id, $coins ): bool {
			global $wpdb;
			$table = Tables::name( Tables::COIN_LEDGER );
			$delta = $coins - (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(delta), 0) FROM {$table} WHERE user_id = %d AND order_id = %d", $user_id, $order_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			return 0 === $delta || self::record( $user_id, $delta, $delta > 0 ? 'purchase' : 'refund', $order_id );
		} );
	}

	/** @param int $expected Price the reader agreed to. */
	public static function unlock( int $user_id, int $chapter_id, int $expected ): bool|\WP_Error {
		return self::locked( $user_id, static function () use ( $user_id, $chapter_id, $expected ): bool|\WP_Error {
			global $wpdb;
			$chapter = ChapterEditor::get( $chapter_id );
			if ( ! $chapter || ! Access::is_public( $chapter ) ) {
				return new \WP_Error( 'unavailable', __( 'This chapter is unavailable.', 'wp-mangaverse' ) );
			}
			if ( Access::can_read( $chapter, $user_id ) ) {
				return true; // Already theirs: never charge twice.
			}
			$price = (int) $chapter->coin_price;
			if ( $price <= 0 ) {
				return new \WP_Error( 'members_only', __( 'This chapter is for members only.', 'wp-mangaverse' ) );
			}
			$error = self::cannot_pay( $user_id, $price, $expected );
			if ( $error ) {
				return $error;
			}
			return $wpdb->insert( Tables::name( Tables::UNLOCKS ), array( 'user_id' => $user_id, 'series_id' => (int) $chapter->series_id, 'chapter_id' => $chapter_id, 'unlock_type' => 'coin', 'coin_spent' => $price ) )
				&& self::record( $user_id, -$price, 'unlock', null, $chapter_id );
		} );
	}

	/**
	 * Starts a membership, or extends a running one.
	 *
	 * @param int $expected Price the reader agreed to.
	 * @param int $seen     Membership end shown to them, 0 for none. If it has changed,
	 *                      this is a repeated click and nothing is charged.
	 */
	public static function join( int $user_id, int $expected, int $seen ): bool|\WP_Error {
		return self::locked( $user_id, static function () use ( $user_id, $expected, $seen ): bool|\WP_Error {
			if ( self::member_until( $user_id ) > $seen ) {
				return true;
			}
			$plan = self::plan();
			if ( ! $plan ) {
				return new \WP_Error( 'unavailable', __( 'Membership is not available right now.', 'wp-mangaverse' ) );
			}
			$error = self::cannot_pay( $user_id, $plan['price'], $expected );
			if ( $error ) {
				return $error;
			}
			$until = max( time(), self::member_until( $user_id ) ) + $plan['days'] * DAY_IN_SECONDS;
			return self::record( $user_id, -$plan['price'], 'membership' ) && false !== update_user_meta( $user_id, self::MEMBER_META, $until );
		} );
	}

	private static function cannot_pay( int $user_id, int $price, int $expected ): ?\WP_Error {
		if ( $price > $expected ) {
			return new \WP_Error( 'price_changed', __( 'The price has changed. Please check it and try again.', 'wp-mangaverse' ) );
		}
		return self::balance( $user_id ) < $price ? new \WP_Error( 'not_enough', __( 'You don’t have enough coins.', 'wp-mangaverse' ) ) : null;
	}

	private static function record( int $user_id, int $delta, string $reason, ?int $order_id = null, ?int $chapter_id = null ): bool {
		global $wpdb;
		return (bool) $wpdb->insert( Tables::name( Tables::COIN_LEDGER ), array( 'user_id' => $user_id, 'delta' => $delta, 'reason' => $reason, 'order_id' => $order_id, 'chapter_id' => $chapter_id ) );
	}

	/** Runs a change alone for this user, and only completely. */
	private static function locked( int $user_id, callable $change ): bool|\WP_Error {
		global $wpdb;
		$busy = new \WP_Error( 'busy', __( 'Something went wrong and you were not charged. Please try again.', 'wp-mangaverse' ) );
		$name = substr( 'mv_wallet_' . md5( DB_NAME . $wpdb->prefix ), 0, 40 ) . '_' . $user_id;
		if ( $user_id < 1 || '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $name ) ) ) {
			return $busy;
		}
		// Another request may have changed the membership while this one waited.
		wp_cache_delete( $user_id, 'user_meta' );
		$wpdb->query( 'START TRANSACTION' );
		try {
			$result = $change();
		} catch ( \Throwable $error ) {
			$result = false;
		}
		$wpdb->query( true === $result ? 'COMMIT' : 'ROLLBACK' );
		if ( true !== $result ) {
			wp_cache_delete( $user_id, 'user_meta' );
		}
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		return false === $result ? $busy : $result;
	}
}
