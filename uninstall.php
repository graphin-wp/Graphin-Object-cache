<?php
// Suppression de l'extension : on retire le drop-in s'il est à nous et les fichiers et la base du cache.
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
	$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
	foreach ( $it as $f ) {
		$f->isDir() ? @rmdir( $f->getPathname() ) : @unlink( $f->getPathname() ); // phpcs:ignore
	}
	@rmdir( $dir ); // phpcs:ignore
}
delete_option( 'goc_last_result' );
