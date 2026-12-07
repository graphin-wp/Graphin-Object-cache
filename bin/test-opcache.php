<?php
/**
 * Tests du diagnostic OPcache, sans WordPress : php bin/test-opcache.php
 *
 * Vérifie les phrases de lecture sur des relevés fabriqués (saturation, limite de fichiers,
 * désactivé, illisible, sain), puis le relevé réel de ce PHP et l'affichage complet du bloc.
 */
// phpcs:disable WordPress

if ( 'cli' !== PHP_SAPI ) {
	exit;
}

/* ── WordPress minimal ─────────────────────────────────────────────── */
define( 'ABSPATH', __DIR__ . '/' );
define( 'WP_CONTENT_DIR', sys_get_temp_dir() );
function add_filter() {}
function add_action() {}
function register_activation_hook() {}
function register_deactivation_hook() {}
function is_admin() { return false; }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $s ) { return esc_html( $s ); }
function number_format_i18n( $n ) { return number_format( (float) $n, 0, ',', ' ' ); }
function size_format( $b, $d = 0 ) { return round( $b / 1048576, $d ) . ' Mo'; }
function wp_date( $f, $t ) { return date( $f, $t ); }

require dirname( __DIR__ ) . '/graphin-object-cache.php';

$fail = 0;
function check( $label, $ok ) {
	global $fail;
	echo ( $ok ? '  ok   ' : '  ÉCHEC ' ) . $label . "\n";
	if ( ! $ok ) {
		$fail++;
	}
}
function levels( $report ) {
	return array_map( function ( $v ) { return $v['level']; }, GOC_Plugin::opcache_verdict( $report ) );
}
function text( $report ) {
	return implode( ' | ', array_map( function ( $v ) { return $v['text']; }, GOC_Plugin::opcache_verdict( $report ) ) );
}
function on( $mem, $st, $extra = array() ) {
	return array(
		'state'  => 'on',
		'ini'    => array(),
		'status' => array_merge(
			array(
				'opcache_enabled'   => true,
				'cache_full'        => false,
				'memory_usage'      => array_merge( array( 'used_memory' => 60e6, 'free_memory' => 70e6, 'wasted_memory' => 0, 'current_wasted_percentage' => 0 ), $mem ),
				'opcache_statistics' => array_merge( array( 'num_cached_scripts' => 4000, 'num_cached_keys' => 4500, 'max_cached_keys' => 16229, 'hits' => 90000, 'misses' => 800, 'oom_restarts' => 0, 'hash_restarts' => 0, 'manual_restarts' => 0 ), $st ),
			),
			$extra
		),
	);
}

echo "\n=== Lecture des relevés ===\n";
check( 'absent : avertissement', array( 'warn' ) === levels( array( 'state' => 'absent' ) ) );
check( 'désactivé : alerte', array( 'bad' ) === levels( array( 'state' => 'off' ) ) );
check( 'désactivé : cite le réglage de l\'hébergeur', false !== strpos( text( array( 'state' => 'off' ) ), 'hébergeur' ) );
check( 'illisible : avertissement, ne dit pas « plein »', array( 'warn' ) === levels( array( 'state' => 'restricted' ) ) && false === stripos( text( array( 'state' => 'restricted' ) ), 'Le cache est plein' ) );
check( 'sain : un seul message ok', array( 'ok' ) === levels( on( array(), array() ) ) );
check( 'redémarrages par manque de mémoire : alerte avec le nombre', ( function () {
	$r = on( array( 'free_memory' => 1e6 ), array( 'oom_restarts' => 37 ) );
	return 'bad' === levels( $r )[0] && false !== strpos( text( $r ), '37 fois' );
} )() );
check( 'cache plein sans redémarrage : alerte', 'bad' === levels( on( array(), array(), array( 'cache_full' => true ) ) )[0] );
check( 'moins de 5 % libres : avertissement', ( function () {
	$r = on( array( 'used_memory' => 127e6, 'free_memory' => 3e6 ), array() );
	return array( 'warn' ) === levels( $r );
} )() );
check( 'limite de fichiers atteinte : alerte', ( function () {
	$r = on( array(), array( 'num_cached_keys' => 16200, 'max_cached_keys' => 16229 ) );
	return 'bad' === levels( $r )[0] && false !== strpos( text( $r ), '16200 sur 16229' );
} )() );
check( 'fichiers à 85 % de la limite : avertissement', array( 'warn' ) === levels( on( array(), array( 'num_cached_keys' => 13800, 'max_cached_keys' => 16229 ) ) ) );
check( 'mémoire perdue à 6 % : avertissement', array( 'warn' ) === levels( on( array( 'current_wasted_percentage' => 6.2 ), array() ) ) );
check( 'taux de réussite 50 % sur 10 000 lectures : avertissement', array( 'warn' ) === levels( on( array(), array( 'hits' => 5000, 'misses' => 5000 ) ) ) );
check( 'taux bas mais trop peu de lectures : pas d\'avertissement', array( 'ok' ) === levels( on( array(), array( 'hits' => 1, 'misses' => 40 ) ) ) );
check( 'saturation + limite de fichiers : deux messages', 2 === count( levels( on( array( 'free_memory' => 0 ), array( 'oom_restarts' => 3, 'num_cached_keys' => 16229, 'max_cached_keys' => 16229 ) ) ) ) );
check( 'relevé sans statistiques : pas d\'erreur PHP', array( 'ok' ) === levels( array( 'state' => 'on', 'ini' => array(), 'status' => array() ) ) );

echo "\n=== Relevé réel de ce PHP ===\n";
$real = GOC_Plugin::opcache_report();
echo '  état : ' . $real['state'] . ( 'on' === $real['state'] ? '' : ' (opcache.enable_cli = ' . var_export( ini_get( 'opcache.enable_cli' ), true ) . ')' ) . "\n";
check( 'l\'état est l\'une des quatre valeurs', in_array( $real['state'], array( 'absent', 'off', 'restricted', 'on' ), true ) );
check( 'les réglages sont lus', array_key_exists( 'memory_consumption', $real['ini'] ) && array_key_exists( 'restrict_api', $real['ini'] ) );
check( 'le verdict réel renvoie au moins un message', count( GOC_Plugin::opcache_verdict( $real ) ) >= 1 );

echo "\n=== Affichage du bloc ===\n";
$render = function ( $report ) {
	$m = new ReflectionMethod( 'GOC_Plugin', 'render_opcache' );
	$m->setAccessible( true );
	ob_start();
	$m->invoke( null );
	return ob_get_clean();
};
$html = $render( $real );
check( 'le bloc s\'affiche sans erreur et contient le titre', false !== strpos( $html, 'Cache du code PHP (OPcache)' ) );
check( 'il indique le nombre de fichiers PHP chargés', 1 === preg_match( '/\d+ fichiers PHP chargés/', $html ) );
check( 'aucune balise <script> dans la sortie', false === stripos( $html, '<script' ) );

echo $fail ? "\nÉCHEC ($fail test(s))\n" : "\nTout est réussi.\n";
exit( $fail ? 1 : 0 );
