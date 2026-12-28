<?php
/** Run from public root: tools\wp.cmd eval-file wp-content/plugins/wp-mangaverse/tests/coins-integration.php. Order checks need WooCommerce. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { exit( 1 ); }

use WP_Mangaverse\Core\Access;
use WP_Mangaverse\Core\ChapterEditor;
use WP_Mangaverse\Core\Wallet;
use WP_Mangaverse\Database\Tables;
use WP_Mangaverse\Integrations\WooCommerce;
use WP_Mangaverse\Settings;
use WP_Mangaverse\Storage\StorageManager;

global $wpdb;
$clean_path = static function ( array $dirs ): array { $dirs['basedir'] = wp_normalize_path( realpath( $dirs['basedir'] ) ); return $dirs; };
add_filter( 'upload_dir', $clean_path );
add_filter( 'pre_wp_mail', '__return_true' );
$driver = StorageManager::instance()->driver( 'local' );
$settings = Settings::instance()->all();
$users = $orders = $products = $chapters = array();
$series = $checks = 0;
$failure = null;
$original = get_current_user_id();
$assert = static function ( bool $condition, string $label ) use ( &$checks ): void {
	if ( ! $condition ) { throw new RuntimeException( 'FAIL: ' . $label ); }
	$checks++;
	WP_CLI::log( 'PASS: ' . $label );
};
$code = static fn( $result ): string => is_wp_error( $result ) ? $result->get_error_code() : ( true === $result ? 'ok' : 'bad' );
$pages = static function ( int $id, bool $personal ): array { $response = rest_do_request( new WP_REST_Request( 'GET', '/wp-mangaverse/v1' . ( $personal ? '/me' : '' ) . '/chapters/' . $id . '/pages' ) ); return array( $response->get_status(), $response->get_data() ); };
try {
	foreach ( array( 'reader', 'other', 'editor' ) as $name ) { $users[ $name ] = wp_insert_user( array( 'user_login' => 'mv-coins-' . $name . '-' . wp_generate_password( 8, false ), 'user_email' => 'mv-' . $name . '-' . wp_generate_password( 6, false ) . '@example.test', 'user_pass' => wp_generate_password( 24 ), 'role' => 'editor' === $name ? 'editor' : 'subscriber' ) ); }
	$reader = $users['reader'];
	$series = wp_insert_post( array( 'post_type' => 'manga_series', 'post_status' => 'publish', 'post_title' => 'Mangaverse coins fixture', 'post_author' => $users['editor'] ) );
	foreach ( array( 1 => 10, 2 => 0, 3 => 500 ) as $number => $price ) {
		$wpdb->insert( Tables::name( 'chapters' ), array( 'series_id' => $series, 'chapter_number' => $number, 'slug' => 'c' . $number, 'status' => 'published', 'page_count' => 1, 'coin_price' => $price ) );
		$chapters[ $number ] = $id = (int) $wpdb->insert_id;
		$file = wp_tempnam( 'mv' ); file_put_contents( $file, 'x' ); $driver->store( "{$series}/{$id}/001.webp", $file ); unlink( $file );
		$wpdb->insert( Tables::name( 'pages' ), array( 'chapter_id' => $id, 'page_index' => 1, 'object_key' => "{$series}/{$id}/001.webp", 'width' => 1, 'height' => 1 ) );
	}
	wp_set_current_user( $users['editor'] );
	foreach ( $chapters as $id ) { ChapterEditor::update( $id, array( 'is_locked' => 1 ) ); }
	$key = $wpdb->get_var( $wpdb->prepare( 'SELECT object_key FROM ' . Tables::name( 'pages' ) . ' WHERE chapter_id = %d', $chapters[1] ) );
	$assert( ! $driver->exists( "{$series}/{$chapters[1]}/001.webp" ) && $driver->exists( $key ) && 1 === preg_match( "~^{$series}/{$chapters[1]}-[a-z0-9]{24}/001\.webp$~", $key ), 'locking moves images to an unguessable address' );
	$assert( is_file( wp_upload_dir()['basedir'] . '/manga/' . $series . '/index.html' ), 'folder listing is blocked' );

	wp_set_current_user( $reader );
	$assert( 403 === $pages( $chapters[1], true )[0] && 403 === $pages( $chapters[1], false )[0], 'unpaid reader is refused' );
	$assert( ! str_contains( wp_json_encode( rest_do_request( new WP_REST_Request( 'GET', '/wp-mangaverse/v1/series/' . $series . '/chapters' ) )->get_data() ), basename( dirname( $key ) ) ), 'public API never reveals the address' );
	$assert( 'not_enough' === $code( Wallet::unlock( $reader, $chapters[1], 10 ) ) && 0 === Wallet::balance( $reader ), 'cannot unlock without coins' );
	Wallet::adjust( $reader, 25 );
	$assert( 'price_changed' === $code( Wallet::unlock( $reader, $chapters[1], 5 ) ) && 25 === Wallet::balance( $reader ), 'a raised price needs new consent' );
	$assert( 'ok' === $code( Wallet::unlock( $reader, $chapters[1], 10 ) ) && 15 === Wallet::balance( $reader ), 'unlock takes the price' );
	$assert( 'ok' === $code( Wallet::unlock( $reader, $chapters[1], 10 ) ) && 15 === Wallet::balance( $reader ), 'unlocking again is free' );
	[ $status, $data ] = $pages( $chapters[1], true );
	$assert( 200 === $status && str_contains( $data['pages'][0]['url'], $key ) && 403 === $pages( $chapters[1], false )[0], 'buyer gets the pages; the cached public route stays closed' );
	$assert( 'members_only' === $code( Wallet::unlock( $reader, $chapters[2], 0 ) ) && 'not_enough' === $code( Wallet::unlock( $reader, $chapters[3], 500 ) ), 'members-only and unaffordable chapters stay locked' );
	$progress = new WP_REST_Request( 'PUT', '/wp-mangaverse/v1/me/history/' . $series );
	foreach ( array( 'chapter_id' => $chapters[1], 'page_index' => 1, 'expected_revision' => 0 ) as $name => $value ) { $progress->set_param( $name, $value ); }
	$assert( 200 === rest_do_request( $progress )->get_status(), 'progress syncs in an unlocked chapter' );
	wp_set_current_user( $users['other'] );
	$assert( 403 === $pages( $chapters[1], true )[0] && 404 === rest_do_request( $progress )->get_status(), 'another reader gets nothing from that purchase' );
	wp_set_current_user( 0 );
	$assert( 401 === $pages( $chapters[1], true )[0] && 'busy' === $code( Wallet::unlock( 0, $chapters[1], 10 ) ), 'guests are refused' );
	wp_set_current_user( $users['editor'] );
	$assert( 200 === $pages( $chapters[3], true )[0], 'editors can check locked chapters' );

	Settings::instance()->update( array( 'membership_price' => 0 ) );
	$assert( 'unavailable' === $code( Wallet::join( $reader, 999, 0 ) ), 'no membership while it is off' );
	Settings::instance()->update( array( 'membership_price' => 40, 'membership_days' => 30 ) );
	$assert( 'not_enough' === $code( Wallet::join( $reader, 40, 0 ) ) && ! Wallet::member_until( $reader ), 'membership needs enough coins' );
	Wallet::adjust( $reader, 65 );
	$assert( 'ok' === $code( Wallet::join( $reader, 40, 0 ) ) && 40 === Wallet::balance( $reader ) && abs( Wallet::member_until( $reader ) - time() - 30 * DAY_IN_SECONDS ) < 10, 'coins buy a membership' );
	wp_set_current_user( $reader );
	$assert( 200 === $pages( $chapters[2], true )[0] && 200 === $pages( $chapters[3], true )[0], 'members read every locked chapter' );
	$assert( 'ok' === $code( Wallet::join( $reader, 40, 0 ) ) && 40 === Wallet::balance( $reader ), 'a repeated click is not charged again' );
	$assert( 'ok' === $code( Wallet::join( $reader, 40, Wallet::member_until( $reader ) ) ) && 0 === Wallet::balance( $reader ) && abs( Wallet::member_until( $reader ) - time() - 60 * DAY_IN_SECONDS ) < 10, 'renewing early adds to the time left' );
	update_user_meta( $reader, Wallet::MEMBER_META, time() - 5 );
	$assert( 403 === $pages( $chapters[3], true )[0] && 200 === $pages( $chapters[1], true )[0], 'after it ends only bought chapters stay open' );

	if ( WooCommerce::is_active() ) {
		$pack = new WC_Product_Simple(); $pack->set_name( 'Mangaverse coin fixture' ); $pack->set_regular_price( '5' ); $pack->set_virtual( true ); $pack->update_meta_data( WooCommerce::META, 100 ); $products[] = $pack->save();
		$plain = new WC_Product_Simple(); $plain->set_name( 'Mangaverse plain fixture' ); $plain->set_regular_price( '7' ); $products[] = $plain->save();
		$start = Wallet::balance( $reader );
		$gained = static fn(): int => Wallet::balance( $reader ) - $start;
		$make = static function ( array $lines, string $method = 'bacs' ) use ( &$orders, $reader ): WC_Order {
			$order = wc_create_order( array( 'customer_id' => $reader ) );
			foreach ( $lines as [ $product, $quantity ] ) { $item = $order->get_item( $order->add_product( $product, $quantity ) ); WooCommerce::keep_amount( $item, '', array(), $order ); $item->save(); }
			$order->set_payment_method( $method ); $order->calculate_totals(); $order->save(); $orders[] = $order->get_id();
			return wc_get_order( $order->get_id() );
		};
		$order = $make( array( array( $pack, 2 ), array( $plain, 1 ) ) );
		$order->update_status( 'on-hold' );
		$assert( 0 === $gained(), 'waiting for payment gives nothing' );
		$pack->update_meta_data( WooCommerce::META, 999 ); $pack->save();
		$order->payment_complete( 'x' );
		$assert( 200 === $gained(), 'paid order gives the advertised coins' );
		WooCommerce::settle( $order->get_id() ); wc_get_order( $order->get_id() )->update_status( 'completed' );
		$assert( 200 === $gained(), 'repeated events never add coins twice' );
		$items = wc_get_order( $order->get_id() )->get_items(); $first = array_key_first( $items );
		wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => 5, 'line_items' => array( $first => array( 'qty' => 1, 'refund_total' => 5 ) ) ) );
		$assert( 100 === $gained(), 'refunding one of two packs takes back half' );
		wc_get_order( $order->get_id() )->update_status( 'cancelled' );
		$assert( 0 === $gained(), 'cancelling takes back the rest' );
		$pack->update_meta_data( WooCommerce::META, 100 ); $pack->save();
		$order = $make( array( array( $pack, 1 ) ), 'cod' );
		$order->update_status( 'processing' );
		$assert( 0 === $gained(), 'cash on delivery gives nothing before it is paid' );
		$order->update_status( 'completed' );
		$assert( 100 === $gained(), 'and coins once completed' );
		$order = $make( array( array( $pack, 1 ) ) ); $order->payment_complete( 'y' );
		$assert( 'completed' === wc_get_order( $order->get_id() )->get_status(), 'coin-only orders complete by themselves' );
		Wallet::adjust( $reader, -Wallet::balance( $reader ) );
		wc_get_order( $order->get_id() )->update_status( 'refunded' );
		$assert( -100 === Wallet::balance( $reader ) && 'not_enough' === $code( Wallet::unlock( $reader, $chapters[3], 500 ) ), 'refunding spent coins leaves a debt' );
		$order = $make( array( array( $plain, 1 ) ) ); $order->payment_complete( 'z' );
		$assert( -100 === Wallet::balance( $reader ), 'normal products give no coins' );
	} else { WP_CLI::warning( 'WooCommerce is not active: order checks skipped.' ); }
	$assert( 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Tables::name( 'unlocks' ) . ' WHERE user_id = %d AND chapter_id <> %d', $reader, $chapters[1] ) ), 'only the paid chapter was recorded' );
} catch ( Throwable $error ) {
	$failure = $error;
} finally {
	wp_set_current_user( $original );
	Settings::instance()->update( $settings );
	require_once ABSPATH . 'wp-admin/includes/user.php';
	foreach ( $orders as $id ) { $order = wc_get_order( $id ); if ( $order ) { $order->delete( true ); } }
	foreach ( $products as $id ) { wp_delete_post( $id, true ); }
	if ( $series ) { wp_delete_post( $series, true ); }
	foreach ( $users as $id ) { $wpdb->delete( Tables::name( 'coin_ledger' ), array( 'user_id' => $id ) ); $wpdb->delete( Tables::name( 'unlocks' ), array( 'user_id' => $id ) ); wp_delete_user( $id ); }
	remove_filter( 'pre_wp_mail', '__return_true' );
	remove_filter( 'upload_dir', $clean_path );
}
if ( $failure ) { WP_CLI::error( $failure->getMessage() ); }
WP_CLI::success( $checks . ' coin checks passed; temporary fixtures removed.' );
