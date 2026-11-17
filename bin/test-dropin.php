<?php
/**
 * Tests du drop-in, sans WordPress : php bin/test-dropin.php
 *
 * Passe chaque stockage disponible (fichiers, SQLite, APCu) par des tests fonctionnels,
 * une panne d'écriture simulée (aucune valeur périmée ne doit survivre) et un test de
 * cohérence avec plusieurs processus en parallèle.
 */
// phpcs:disable WordPress

if ( 'cli' !== PHP_SAPI ) {
	exit;
}

$mode = isset( $argv[1] ) ? $argv[1] : 'all';

/* ── Lanceur : un processus par stockage ───────────────────────────── */
if ( 'all' === $mode ) {
	$fail   = 0;
	$stores = array( 'files', 'sqlite' );
	if ( function_exists( 'apcu_enabled' ) && apcu_enabled() ) {
		$stores[] = 'apcu';
	}
	foreach ( $stores as $store ) {
		echo "\n=== Stockage : $store ===\n";
		passthru( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' unit ' . $store, $code );
		$fail += $code ? 1 : 0;
		passthru( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' parallel ' . $store, $code );
		$fail += $code ? 1 : 0;
	}
	echo $fail ? "\nÉCHEC ($fail série(s) en erreur)\n" : "\nTout est réussi.\n";
	exit( $fail ? 1 : 0 );
}

/* ── Environnement WordPress minimal ───────────────────────────────── */
$store = isset( $argv[2] ) ? $argv[2] : 'files';
$base  = sys_get_temp_dir() . '/goc-test-' . $store;
if ( 'parallel-child' !== $mode && 'unit' === $mode && is_dir( $base ) ) {
	exec( 'rm -rf ' . escapeshellarg( $base ) );
}
@mkdir( $base, 0777, true );

define( 'ABSPATH', $base . '/' );
define( 'WP_CONTENT_DIR', $base . '/wp-content' );
define( 'DB_NAME', 'test' );
define( 'GOC_BACKEND', $store );
if ( 'sqlite' === $store ) {
	define( 'GOC_SQLITE_PATH', $base . '/wp-content/cache/sqlite/cache.sqlite' );
}
$table_prefix = 'wp_';
$blog_id      = 1;
@mkdir( WP_CONTENT_DIR, 0777, true );

function is_multisite() {
	return false;
}
function wp_suspend_cache_addition() {
	return false;
}
function _deprecated_function() {}

require dirname( __DIR__ ) . '/drop-in/object-cache.php';

/* ── Aides ─────────────────────────────────────────────────────────── */
$tests = 0;
$bad   = 0;
function ok( $cond, $label ) {
	global $tests, $bad;
	++$tests;
	if ( $cond ) {
		echo "OK    $label\n";
	} else {
		++$bad;
		echo "ÉCHEC $label\n";
	}
}
function new_request() {
	wp_cache_init(); // un nouvel objet de cache = une nouvelle requête
}

/* ── Tests fonctionnels ────────────────────────────────────────────── */
if ( 'unit' === $mode ) {
	new_request();
	ok( $GLOBALS['wp_object_cache']->backend === $store, "le stockage actif est « $store » (obtenu : " . $GLOBALS['wp_object_cache']->backend . ')' );

	wp_cache_set( 'a', array( 'x' => 1 ), 'g' );
	new_request();
	$v = wp_cache_get( 'a', 'g', false, $found );
	ok( $found && $v === array( 'x' => 1 ), 'une valeur survit à une nouvelle requête' );

	wp_cache_set( 'f', false, 'g' );
	new_request();
	wp_cache_get( 'f', 'g', false, $found );
	ok( true === $found, 'la valeur false est bien « trouvée »' );

	wp_cache_set( 'o', (object) array( 'n' => 1 ), 'g' );
	new_request();
	$o = wp_cache_get( 'o', 'g' );
	ok( is_object( $o ) && 1 === $o->n, 'un objet est restitué' );

	ok( false === wp_cache_add( 'a', 'autre', 'g' ), 'add refuse une clé existante' );
	new_request();
	ok( false === wp_cache_add( 'a', 'autre', 'g' ), 'add refuse une clé existante (autre requête)' );
	ok( true === wp_cache_add( 'neuve', 'v', 'g' ), 'add accepte une clé libre' );
	new_request();
	ok( 'v' === wp_cache_get( 'neuve', 'g' ), 'la clé ajoutée est relue' );

	ok( true === wp_cache_replace( 'a', 'remplacé', 'g' ), 'replace sur clé existante' );
	ok( false === wp_cache_replace( 'absente', 'x', 'g' ), 'replace sur clé absente' );

	wp_cache_delete( 'a', 'g' );
	new_request();
	wp_cache_get( 'a', 'g', false, $found );
	ok( false === $found, 'delete efface aussi pour les requêtes suivantes' );

	wp_cache_set( 'n', 5, 'g' );
	ok( 7 === wp_cache_incr( 'n', 2, 'g' ), 'incr' );
	ok( 6 === wp_cache_decr( 'n', 1, 'g' ), 'decr' );

	wp_cache_set( 't', 'court', 'g', 1 );
	new_request();
	ok( 'court' === wp_cache_get( 't', 'g' ), 'une valeur avec durée est lisible avant l\'expiration' );
	sleep( 2 );
	new_request();
	wp_cache_get( 't', 'g', false, $found );
	ok( false === $found, 'une valeur expirée n\'est plus servie' );

	wp_cache_add_non_persistent_groups( 'np' );
	wp_cache_set( 'k', 'v', 'np' );
	ok( 'v' === wp_cache_get( 'k', 'np' ), 'groupe non persistant : lisible dans la requête' );
	new_request();
	wp_cache_add_non_persistent_groups( 'np' );
	wp_cache_get( 'k', 'np', false, $found );
	ok( false === $found, 'groupe non persistant : absent à la requête suivante' );

	wp_cache_set( 'p1', 'un', 'groupe1' );
	wp_cache_set( 'p2', 'deux', 'groupe2' );
	wp_cache_flush_group( 'groupe1' );
	new_request();
	wp_cache_get( 'p1', 'groupe1', false, $found );
	ok( false === $found, 'flush_group vide le groupe' );
	ok( 'deux' === wp_cache_get( 'p2', 'groupe2' ), 'flush_group laisse les autres groupes' );

	wp_cache_set( 'avant', 'v', 'g' );
	wp_cache_flush();
	new_request();
	wp_cache_get( 'avant', 'g', false, $found );
	ok( false === $found, 'flush vide tout' );
	wp_cache_set( 'apres', 'v', 'g' );
	new_request();
	ok( 'v' === wp_cache_get( 'apres', 'g' ), 'le cache refonctionne après un flush' );

	wp_cache_set_multiple( array( 'm1' => 1, 'm2' => 2 ), 'g' );
	new_request();
	$m = wp_cache_get_multiple( array( 'm1', 'm2', 'm3' ), 'g' );
	ok( 1 === $m['m1'] && 2 === $m['m2'] && false === $m['m3'], 'set_multiple / get_multiple' );

	// Panne d'écriture : aucune valeur périmée ne doit rester lisible.
	if ( 'files' === $store ) {
		wp_cache_set( 'panne', 'ancienne', 'g' );
		new_request();
		$cache = $GLOBALS['wp_object_cache'];
		$ref   = new ReflectionMethod( $cache, 'store_key' );
		$ref->setAccessible( true );
		$sk   = $ref->invoke( $cache, 'panne', 'g' );
		$st   = new ReflectionProperty( $cache, 'store' );
		$st->setAccessible( true );
		$obj  = $st->getValue( $cache );
		$pm   = new ReflectionMethod( $obj, 'path' );
		$pm->setAccessible( true );
		$path = $pm->invoke( $obj, $sk );
		unlink( $path );
		mkdir( $path ); // un dossier à la place du fichier : ni renommage ni suppression possibles
		file_put_contents( $path . '/x', 'x' );
		wp_cache_set( 'panne', 'nouvelle', 'g' );
		ok( 'runtime' === $cache->backend, 'après une écriture impossible, le stockage est coupé pour la requête' );
		new_request();
		wp_cache_get( 'panne', 'g', false, $found );
		ok( false === $found, 'après une écriture impossible, plus aucune valeur périmée ne survit' );
		wp_cache_set( 'reprise', 'ok', 'g' );
		new_request();
		ok( 'ok' === wp_cache_get( 'reprise', 'g' ), 'le cache repart tout seul à la requête suivante' );
	}

	echo "\n$tests tests, $bad en échec\n";
	exit( $bad ? 1 : 0 );
}

/* ── Cohérence avec plusieurs processus ────────────────────────────── */
if ( 'parallel' === $mode ) {
	$state = $base . '/state';
	@mkdir( $state, 0777, true );
	array_map( 'unlink', glob( $state . '/*' ) );
	file_put_contents( $state . '/latest', '0' );
	$procs = array();
	$n     = 8;
	for ( $i = 0; $i < $n; $i++ ) {
		$role  = ( 0 === $i ) ? 'writer' : ( 1 === $i ? 'flusher' : 'reader' ); // un seul écrivain : deux écrivains concurrents se doublent légitimement
		$cmd   = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' parallel-child ' . $store . ' ' . $role . ' ' . $i;
		$procs[] = popen( $cmd, 'r' );
	}
	$stale = 0;
	$reads = 0;
	$errs  = 0;
	foreach ( $procs as $p ) {
		$out = stream_get_contents( $p );
		pclose( $p );
		if ( preg_match( '/reads=(\d+) stale=(\d+) errors=(\d+)/', $out, $m ) ) {
			$reads += (int) $m[1];
			$stale += (int) $m[2];
			$errs  += (int) $m[3];
		}
	}
	ok( $reads > 100, "des lectures ont eu lieu ($reads)" );
	ok( 0 === $stale, "aucune lecture périmée sur $reads lectures en parallèle (périmées : $stale)" );
	ok( 0 === $errs, "aucune erreur ($errs)" );
	echo "\n$tests tests, $bad en échec\n";
	exit( $bad ? 1 : 0 );
}

if ( 'parallel-child' === $mode ) {
	$role   = $argv[3];
	$state  = $base . '/state';
	$end    = microtime( true ) + 4.0;
	$reads  = 0;
	$stale  = 0;
	$errors = 0;
	$n      = 0;
	while ( microtime( true ) < $end ) {
		new_request();
		try {
			if ( 'writer' === $role ) {
				// Version croissante : on l'écrit dans le cache, puis on publie qu'elle est « au moins » celle-ci.
				$latest = (int) @file_get_contents( $state . '/latest' );
				$v      = $latest + 1;
				wp_cache_delete( 'k', 'g' );
				wp_cache_set( 'k', $v, 'g' );
				if ( $v > (int) @file_get_contents( $state . '/latest' ) ) {
					@file_put_contents( $state . '/latest', (string) $v );
				}
			} elseif ( 'flusher' === $role ) {
				usleep( 150000 );
				wp_cache_flush();
			} else {
				$before = (int) @file_get_contents( $state . '/latest' );
				$val    = wp_cache_get( 'k', 'g', false, $found );
				++$reads;
				// Une valeur trouvée plus ancienne que ce qui était déjà publié = valeur périmée.
				if ( $found && (int) $val < $before ) {
					++$stale;
				}
			}
		} catch ( Throwable $e ) {
			++$errors;
		}
		++$n;
	}
	echo "reads=$reads stale=$stale errors=$errors ops=$n\n";
	exit( 0 );
}
