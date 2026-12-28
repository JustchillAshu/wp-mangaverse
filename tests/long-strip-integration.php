<?php
/** Run from public root: tools\wp.cmd eval-file wp-content/plugins/wp-mangaverse/tests/long-strip-integration.php */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { exit( 1 ); }

$base = get_temp_dir() . 'mv-strip-' . wp_generate_password( 8, false );
$checks = 0;
$failure = null;
$assert = static function ( bool $condition, string $label ) use ( &$checks ): void {
	if ( ! $condition ) { throw new RuntimeException( 'FAIL: ' . $label ); }
	$checks++;
	WP_CLI::log( 'PASS: ' . $label );
};
// Red rises steadily from top to bottom, so any lost, repeated or reordered rows show up.
$make = static function ( int $width, int $height ) use ( $base ): string {
	$image = imagecreatetruecolor( $width, $height );
	for ( $y = 0; $y < $height; $y++ ) { imageline( $image, 0, $y, $width, $y, imagecolorallocate( $image, intdiv( $y * 255, $height ), 90, 90 ) ); }
	imagejpeg( $image, $base . '.jpg', 95 );
	return $base . '.jpg';
};
$red = static function ( array $page, int $y ): int {
	$image = imagecreatefromstring( file_get_contents( $page['path'] ) );
	return ( imagecolorat( $image, 20, $y ) >> 16 ) & 255;
};
$optimizer = new WP_Mangaverse\Media\ImageOptimizer();
$options = array( 'format' => 'webp', 'quality' => 90, 'max_dimension' => 2560 );
$run = static function ( string $source, array $extra = array() ) use ( $optimizer, $options, $base ): array {
	$pages = $optimizer->optimize_pages( $source, $base . '-out', $extra + $options );
	if ( is_wp_error( $pages ) ) { throw new RuntimeException( $pages->get_error_message() ); }
	return $pages;
};
try {
	$strip = $make( 800, 20000 );
	foreach ( array( 'imagick', 'gd' ) as $engine ) {
		if ( 'imagick' === $engine && ! class_exists( 'Imagick' ) ) { continue; }
		$pages = $run( $strip, array( 'engine' => $engine ) );
		$assert( array( 800 ) === array_values( array_unique( array_column( $pages, 'width' ) ) ) && $engine === $pages[0]['engine'], $engine . ': strip keeps its full width' );
		$assert( 20000 === array_sum( array_column( $pages, 'height' ) ) && max( array_column( $pages, 'height' ) ) <= 2560, $engine . ': slices cover the whole strip within the limit' );
		$top = 0;
		$smooth = true;
		foreach ( $pages as $page ) {
			$size = getimagesize( $page['path'] );
			$smooth = $smooth && $size[1] === $page['height'] && abs( $red( $page, 4 ) - ( $top + 4 ) * 255 / 20000 ) < 8 && abs( $red( $page, $page['height'] - 5 ) - ( $top + $page['height'] - 5 ) * 255 / 20000 ) < 8;
			$top += $page['height'];
		}
		$assert( $smooth, $engine . ': slices are in order with nothing lost' );
	}
	$pages = $run( $make( 3000, 9000 ) );
	$assert( 3 === count( $pages ) && array( 2560 ) === array_values( array_unique( array_column( $pages, 'width' ) ) ), 'oversized strip is sliced and limited by width' );
	$pages = $run( $make( 800, 20000 ), array( 'format' => 'original' ) );
	$assert( 8 === count( $pages ) && 'jpeg' === $pages[0]['format'], 'strip is sliced when keeping the original format' );
	$pages = $run( $make( 800, 2400 ) );
	$assert( 1 === count( $pages ) && 2400 === $pages[0]['height'], 'tall image within the limit stays whole' );
	$pages = $run( $make( 3000, 4500 ) );
	$assert( 1 === count( $pages ) && 2560 === $pages[0]['height'], 'ordinary large page is resized, not cut' );
	file_put_contents( $base . '.jpg', "\xFF\xD8\xFFbroken image data" );
	$assert( is_wp_error( $optimizer->optimize_pages( $base . '.jpg', $base . '-out', $options ) ), 'corrupt image is rejected' );
} catch ( Throwable $error ) {
	$failure = $error;
} finally {
	foreach ( glob( $base . '*' ) ?: array() as $file ) { unlink( $file ); }
}
if ( $failure ) { WP_CLI::error( $failure->getMessage() ); }
WP_CLI::success( $checks . ' long-strip checks passed; temporary files removed.' );
