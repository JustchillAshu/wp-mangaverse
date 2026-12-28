<?php
/** Temporary fixtures for real browser tests. Run through WP-CLI eval-file. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { exit( 1 ); }
global $wpdb;
$chapters = WP_Mangaverse\Database\Tables::name( 'chapters' );
$pages = WP_Mangaverse\Database\Tables::name( 'pages' );
$driver = WP_Mangaverse\Storage\StorageManager::instance()->driver( 'local' );
$cleanup = static function ( int $id ) use ( $wpdb, $chapters, $pages, $driver ): void {
	if ( ! get_post_meta( $id, '_mv_reader_fixture', true ) ) { throw new RuntimeException( 'Not an owned reader fixture.' ); }
	$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$chapters} WHERE series_id = %d", $id ) );
	foreach ( $ids as $chapter_id ) { $wpdb->delete( $pages, array( 'chapter_id' => $chapter_id ) ); }
	$wpdb->delete( $chapters, array( 'series_id' => $id ) );
	$wpdb->delete(WP_Mangaverse\Database\Tables::name('history'),array('series_id'=>$id));
	$wpdb->delete(WP_Mangaverse\Database\Tables::name('bookmarks'),array('series_id'=>$id));
	$users=get_users(array('meta_key'=>'_mv_reader_fixture_user','meta_value'=>(string)$id,'fields'=>'ID'));
	if($users){require_once ABSPATH.'wp-admin/includes/user.php';foreach($users as $user_id){wp_delete_user((int)$user_id);}}
	$driver->delete( 'mv-reader-fixture-' . $id . '.png' );
	$driver->delete( 'mv-reader-fixture-' . $id . '-next.png' );
	foreach(get_posts(array('post_type'=>'page','post_status'=>'any','posts_per_page'=>-1,'fields'=>'ids','meta_key'=>'_mv_reader_fixture_page','meta_value'=>(string)$id)) as $page_id){wp_delete_post($page_id,true);}
	wp_delete_post( $id, true );
};
if ( 'cleanup' === ( $args[0] ?? '' ) ) { $cleanup( (int) ( $args[1] ?? 0 ) ); WP_CLI::success( 'Reader fixtures removed.' ); return; }
if(in_array($args[0]??'',array('hide-open','restore-open'),true)){
	$target=(int)($args[1]??0);if(!get_post_meta($target,'_mv_reader_fixture',true))WP_CLI::error('Not an owned fixture.');
	$wpdb->update($chapters,array('status'=>'hide-open'===$args[0]?'private':'published'),array('series_id'=>$target,'slug'=>'open'));
	WP_CLI::success('Fixture visibility updated.');return;
}
$id = wp_insert_post( array( 'post_type' => 'manga_series', 'post_status' => 'publish', 'post_title' => 'Mangaverse reader fixture ' . wp_generate_uuid4(), 'meta_input' => array( '_mv_reader_fixture' => 1 ) ), true );
if ( is_wp_error( $id ) ) { WP_CLI::error( $id->get_error_message() ); }
try {
	$key = 'mv-reader-fixture-' . $id . '.png';
	$temp = wp_tempnam( 'mv-reader.png' );
	try {
		// Generate a valid opaque RGB fixture, including CRCs, for both decoders.
		$chunk = static fn( string $type, string $data ): string => pack( 'N', strlen( $data ) ) . $type . $data . pack( 'N', crc32( $type . $data ) );
		$png = "\x89PNG\r\n\x1a\n" . $chunk( 'IHDR', pack( 'NNCCCCC', 2, 2, 8, 2, 0, 0, 0 ) ) . $chunk( 'IDAT', gzcompress( "\0" . str_repeat( "\xff", 6 ) . "\0" . str_repeat( "\xff", 6 ) ) ) . $chunk( 'IEND', '' );
		file_put_contents( $temp, $png );
		if ( ! $driver->store( $key, $temp, 'image/png' ) ) { throw new RuntimeException( 'Image fixture write failed.' ); }
		if ( ! $driver->store( 'mv-reader-fixture-' . $id . '-next.png', $temp, 'image/png' ) ) { throw new RuntimeException( 'Next image fixture write failed.' ); }
	} finally { if ( is_file( $temp ) ) { unlink( $temp ); } }
	$out = array( 'seriesId' => $id, 'imageUrl' => $driver->url( $key ) );
	foreach ( array( 'open', 'next', 'locked', 'empty', 'private' ) as $index => $slug ) {
		$page_count = 'open' === $slug ? 500 : ( 'next' === $slug ? 2 : 0 );
		if ( ! $wpdb->insert( $chapters, array( 'series_id' => $id, 'chapter_number' => $index + 1, 'slug' => $slug, 'title' => 'Reader test', 'status' => 'private' === $slug ? 'private' : 'published', 'is_locked' => 'locked' === $slug ? 1 : 0, 'page_count' => $page_count ) ) ) { throw new RuntimeException( 'Chapter fixture write failed.' ); }
		$chapter_id = (int) $wpdb->insert_id;
		$out[ $slug . 'Url' ] = add_query_arg( 'mangaverse_chapter', $slug, get_permalink( $id ) );
		if ( $page_count ) {
			$out[ 'open' === $slug ? 'chapterId' : 'nextId' ] = $chapter_id;
			for ( $page = 1; $page <= $page_count; $page++ ) {
				if ( ! $wpdb->insert( $pages, array( 'chapter_id' => $chapter_id, 'page_index' => $page, 'object_key' => 'next' === $slug ? 'mv-reader-fixture-' . $id . '-next.png' : $key, 'mime_type' => 'image/png', 'width' => 800, 'height' => 1600 ) ) ) { throw new RuntimeException( 'Page fixture write failed.' ); }
			}
		}
	}
	if('create-sync'===($args[0]??'')){
		$out['accounts']=array();
		$page_id=wp_insert_post(array('post_type'=>'page','post_status'=>'publish','post_title'=>'Mangaverse library fixture '.$id,'post_content'=>'<!-- wp:mangaverse/library /-->','meta_input'=>array('_mv_reader_fixture_page'=>$id)));
		$out['libraryUrl']=get_permalink($page_id);$out['seriesUrl']=get_permalink($id);
		foreach(array('a','b','denied') as $name){
			$user_id=wp_insert_user(array('user_login'=>'mv-reader-'.$id.'-'.$name,'user_pass'=>wp_generate_password(32,true,true),'role'=>'subscriber','meta_input'=>array('_mv_reader_fixture_user'=>$id)));
			if(is_wp_error($user_id))throw new RuntimeException('User fixture failed.');
			if('denied'===$name)(new WP_User($user_id))->add_cap('read',false);
			$expires=time()+HOUR_IN_SECONDS;$token=WP_Session_Tokens::get_instance($user_id)->create($expires);
			$cookies=array();foreach(array(AUTH_COOKIE=>'auth',LOGGED_IN_COOKIE=>'logged_in') as $cookie=>$scheme){$cookies[]=array('name'=>$cookie,'value'=>wp_generate_auth_cookie($user_id,$expires,$scheme,$token),'domain'=>wp_parse_url(home_url(),PHP_URL_HOST),'path'=>'/','httpOnly'=>true,'secure'=>false,'sameSite'=>'Lax');}
			$out['accounts'][$name]=array('id'=>$user_id,'cookies'=>$cookies);
		}
	}
	WP_CLI::line( wp_json_encode( $out ) );
} catch ( Throwable $error ) { $cleanup( $id ); WP_CLI::error( $error->getMessage() ); }
