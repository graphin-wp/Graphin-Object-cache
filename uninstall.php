<?php
// Suppression de l'extension : on retire le drop-in s'il est à nous et la base SQLite du cache.
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$target = WP_CONTENT_DIR . '/object-cache.php';
if ( file_exists( $target ) ) {
	$head = (string) @file_get_contents( $target, false, null, 0, 2048 ); // phpcs:ignore
	if ( false !== strpos( $head, 'Graphin-Object-Cache-Drop-In:' ) ) {
		@unlink( $target ); // phpcs:ignore
	}
}
$dir = WP_CONTENT_DIR . '/cache/graphin-object-cache';
if ( is_dir( $dir ) ) {
	foreach ( (array) glob( $dir . '/{,.}[!.,!..]*', GLOB_BRACE ) as $f ) {
		@unlink( $f ); // phpcs:ignore
	}
	@rmdir( $dir ); // phpcs:ignore
}
delete_option( 'goc_last_result' );
