<?php
/**
 * Graph'in Object Cache (drop-in)
 *
 * Cache objet persistant pour WordPress, sans serveur Redis :
 * APCu quand l'extension est active, sinon des fichiers (un par clé, sans verrou),
 * ou une base SQLite locale si on la choisit.
 * Installé et retiré par l'extension « Graph'in Object Cache ».
 *
 * Interrupteur d'urgence : define( 'GOC_DISABLE', true ); dans wp-config.php
 * (le cache redevient non persistant, le site continue de fonctionner).
 *
 * @package graphin-object-cache
 * Graphin-Object-Cache-Drop-In: 1.2.0
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'GOC_DROPIN_VERSION' ) ) {
	define( 'GOC_DROPIN_VERSION', '1.2.0' );
}

/* ── Fonctions de l'API wp_cache_* ─────────────────────────────────── */

function wp_cache_init() {
	$GLOBALS['wp_object_cache'] = new WP_Object_Cache();
}

function wp_cache_add( $key, $data, $group = '', $expire = 0 ) {
	return $GLOBALS['wp_object_cache']->add( $key, $data, $group, (int) $expire );
}

function wp_cache_add_multiple( array $data, $group = '', $expire = 0 ) {
	return $GLOBALS['wp_object_cache']->add_multiple( $data, $group, (int) $expire );
}

function wp_cache_replace( $key, $data, $group = '', $expire = 0 ) {
	return $GLOBALS['wp_object_cache']->replace( $key, $data, $group, (int) $expire );
}

function wp_cache_set( $key, $data, $group = '', $expire = 0 ) {
	return $GLOBALS['wp_object_cache']->set( $key, $data, $group, (int) $expire );
}

function wp_cache_set_multiple( array $data, $group = '', $expire = 0 ) {
	return $GLOBALS['wp_object_cache']->set_multiple( $data, $group, (int) $expire );
}

function wp_cache_get( $key, $group = '', $force = false, &$found = null ) {
	return $GLOBALS['wp_object_cache']->get( $key, $group, $force, $found );
}

function wp_cache_get_multiple( $keys, $group = '', $force = false ) {
	return $GLOBALS['wp_object_cache']->get_multiple( $keys, $group, $force );
}

function wp_cache_delete( $key, $group = '' ) {
	return $GLOBALS['wp_object_cache']->delete( $key, $group );
}

function wp_cache_delete_multiple( array $keys, $group = '' ) {
	return $GLOBALS['wp_object_cache']->delete_multiple( $keys, $group );
}

function wp_cache_incr( $key, $offset = 1, $group = '' ) {
	return $GLOBALS['wp_object_cache']->incr( $key, $offset, $group );
}

function wp_cache_decr( $key, $offset = 1, $group = '' ) {
	return $GLOBALS['wp_object_cache']->decr( $key, $offset, $group );
}

function wp_cache_flush() {
	return $GLOBALS['wp_object_cache']->flush();
}

function wp_cache_flush_runtime() {
	return $GLOBALS['wp_object_cache']->flush_runtime();
}

function wp_cache_flush_group( $group ) {
	return $GLOBALS['wp_object_cache']->flush_group( $group );
}

function wp_cache_supports( $feature ) {
	return in_array( $feature, array( 'add_multiple', 'set_multiple', 'get_multiple', 'delete_multiple', 'flush_runtime', 'flush_group' ), true );
}

function wp_cache_close() {
	return $GLOBALS['wp_object_cache']->close();
}

function wp_cache_add_global_groups( $groups ) {
	$GLOBALS['wp_object_cache']->add_global_groups( $groups );
}

function wp_cache_add_non_persistent_groups( $groups ) {
	$GLOBALS['wp_object_cache']->add_non_persistent_groups( $groups );
}

function wp_cache_switch_to_blog( $blog_id ) {
	$GLOBALS['wp_object_cache']->switch_to_blog( $blog_id );
}

function wp_cache_reset() {
	_deprecated_function( __FUNCTION__, '3.5.0', 'wp_cache_switch_to_blog()' );
	return false;
}

/* ── Stockages ─────────────────────────────────────────────────────── */

/** Stockage APCu : mémoire partagée de PHP. */
class GOC_Store_APCu {
	public $name = 'apcu';

	public static function available() {
		return function_exists( 'apcu_fetch' ) && function_exists( 'apcu_enabled' ) && apcu_enabled();
	}

	public function get( $key, &$found ) {
		$value = apcu_fetch( $key, $found );
		return $found ? $value : false;
	}

	public function get_many( array $keys ) {
		$values = apcu_fetch( $keys );
		return is_array( $values ) ? $values : array();
	}

	public function set( $key, $value, $ttl ) {
		return (bool) apcu_store( $key, $value, $ttl );
	}

	public function add( $key, $value, $ttl ) {
		return (bool) apcu_add( $key, $value, $ttl );
	}

	public function delete( $key ) {
		return (bool) apcu_delete( $key );
	}

	public function purge_prefix( $prefix ) {
		if ( class_exists( 'APCUIterator' ) ) {
			apcu_delete( new APCUIterator( '/^' . preg_quote( $prefix, '/' ) . '/', APC_ITER_KEY ) );
		}
		return true;
	}

	public function maintenance() {}

	/** Rien à faire : APCu ne laisse pas d'entrée périmée quand une écriture échoue (voir WP_Object_Cache::set). */
	public function emergency_reset() {}

	public function close() {}
}

/**
 * Stockage fichiers : un fichier par clé, écrit puis renommé (atomique), sans aucun verrou.
 * Pensé pour les hébergements mutualisés sans APCu, dont les disques réseau rendent les verrous
 * de fichiers (SQLite) lents et peu fiables. Les lectures ne bloquent jamais les écritures.
 */
class GOC_Store_Files {
	public $name = 'files';
	private $root;
	private $now;
	private $sites = array();

	public static function root_path() {
		if ( defined( 'GOC_FILES_PATH' ) ) {
			return rtrim( GOC_FILES_PATH, '/' );
		}
		return WP_CONTENT_DIR . '/cache/graphin-object-cache/files';
	}

	public static function available() {
		$root = self::root_path();
		if ( ! is_dir( $root ) ) {
			$base = dirname( $root );
			if ( ! is_dir( $base ) ) {
				@mkdir( $base, 0755, true ); // phpcs:ignore
				@file_put_contents( $base . '/index.php', "<?php\n// Silence.\n" ); // phpcs:ignore
				@file_put_contents( $base . '/.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore
			}
			@mkdir( $root, 0755, true ); // phpcs:ignore
		}
		return is_dir( $root ) && is_writable( $root );
	}

	public function __construct() {
		if ( ! self::available() ) {
			throw new RuntimeException( 'Dossier du cache non accessible en écriture.' );
		}
		$this->root = self::root_path();
		$this->now  = time();
	}

	/** Dossier d'une génération : « goc:<site>:<génération>:… » donne « <site>_<génération> ». */
	private function bucket( $key ) {
		$parts = explode( ':', $key, 4 );
		if ( count( $parts ) < 3 || 'goc' !== $parts[0] ) {
			return 'misc';
		}
		$site = preg_replace( '/[^A-Za-z0-9]/', '', $parts[1] );
		$this->sites[ $site ] = true;
		return $site . '_' . preg_replace( '/[^A-Za-z0-9]/', '', $parts[2] );
	}

	private function path( $key ) {
		$h = sha1( $key );
		return $this->root . '/' . $this->bucket( $key ) . '/' . substr( $h, 0, 2 ) . '/' . $h . '.dat';
	}

	/** Lit le fichier d'une clé : [ trouvé, valeur ]. Un fichier périmé ou illisible compte comme absent. */
	private function read( $path ) {
		$raw = @file_get_contents( $path ); // phpcs:ignore
		if ( false === $raw ) {
			return array( false, false );
		}
		$nl = strpos( $raw, "\n" );
		if ( false === $nl ) {
			@unlink( $path ); // phpcs:ignore
			return array( false, false );
		}
		$expires = (int) substr( $raw, 0, $nl );
		if ( $expires > 0 && $expires <= $this->now ) {
			return array( false, false );
		}
		$payload = substr( $raw, $nl + 1 );
		$value   = @unserialize( $payload ); // phpcs:ignore
		if ( false === $value && 'b:0;' !== $payload ) {
			@unlink( $path ); // phpcs:ignore
			return array( false, false );
		}
		return array( true, $value );
	}

	/** Supprime le fichier d'une clé ; s'il résiste, on le signale (une valeur périmée ne doit jamais rester). */
	private function discard( $path ) {
		if ( ! @unlink( $path ) && file_exists( $path ) ) { // phpcs:ignore
			throw new RuntimeException( "Entrée du cache impossible à supprimer : $path" );
		}
	}

	private function write_tmp( $path, $value, $ttl ) {
		$dir = dirname( $path );
		if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0755, true ) && ! is_dir( $dir ) ) { // phpcs:ignore
			return false;
		}
		$tmp     = $dir . '/.' . uniqid( 't', true ) . '.tmp';
		$payload = ( $ttl > 0 ? $this->now + $ttl : 0 ) . "\n" . serialize( $value ); // phpcs:ignore
		if ( false === @file_put_contents( $tmp, $payload ) ) { // phpcs:ignore
			@unlink( $tmp ); // phpcs:ignore
			return false;
		}
		return $tmp;
	}

	public function get( $key, &$found ) {
		list( $found, $value ) = $this->read( $this->path( $key ) );
		return $found ? $value : false;
	}

	public function get_many( array $keys ) {
		$out = array();
		foreach ( $keys as $key ) {
			list( $hit, $value ) = $this->read( $this->path( $key ) );
			if ( $hit ) {
				$out[ $key ] = $value;
			}
		}
		return $out;
	}

	public function set( $key, $value, $ttl ) {
		$path = $this->path( $key );
		$tmp  = $this->write_tmp( $path, $value, $ttl );
		if ( false === $tmp || ! @rename( $tmp, $path ) ) { // phpcs:ignore
			if ( $tmp ) {
				@unlink( $tmp ); // phpcs:ignore
			}
			$this->discard( $path ); // échec d'écriture : l'ancienne valeur ne doit pas survivre
			return false;
		}
		return true;
	}

	public function add( $key, $value, $ttl ) {
		$path = $this->path( $key );
		if ( is_file( $path ) ) {
			list( $hit ) = $this->read( $path );
			if ( $hit ) {
				return false;
			}
			$this->discard( $path );
		}
		$tmp = $this->write_tmp( $path, $value, $ttl );
		if ( false === $tmp ) {
			return false;
		}
		// link() échoue si la clé existe déjà : c'est la création exclusive, atomique, sans verrou.
		$ok = @link( $tmp, $path ); // phpcs:ignore
		if ( ! $ok && ! file_exists( $path ) ) {
			$ok = @rename( $tmp, $path ); // phpcs:ignore  Système de fichiers sans liens : on se contente du renommage.
		}
		@unlink( $tmp ); // phpcs:ignore
		return (bool) $ok;
	}

	public function delete( $key ) {
		$path = $this->path( $key );
		if ( @unlink( $path ) ) { // phpcs:ignore
			return true;
		}
		if ( file_exists( $path ) ) {
			throw new RuntimeException( "Entrée du cache impossible à supprimer : $path" );
		}
		return false;
	}

	/** Les clés sont hachées : seul le vidage d'une génération entière (dossier) est possible ici. */
	public function purge_prefix( $prefix ) {
		if ( preg_match( '/^goc:([A-Za-z0-9]+):([A-Za-z0-9]+):$/', $prefix, $m ) ) {
			$this->remove_tree( $this->root . '/' . $m[1] . '_' . $m[2], 2.0 );
		}
		return true;
	}

	private function remove_tree( $dir, $budget ) {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$limit = microtime( true ) + $budget;
		$it    = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $it as $f ) {
			if ( microtime( true ) > $limit ) {
				return; // le reste partira avec l'entretien
			}
			$f->isDir() ? @rmdir( $f->getPathname() ) : @unlink( $f->getPathname() ); // phpcs:ignore
		}
		@rmdir( $dir ); // phpcs:ignore
	}

	/** Entretien : de temps en temps, un sous-dossier est nettoyé (entrées expirées, anciennes ou restes d'écriture). */
	public function maintenance() {
		if ( mt_rand( 1, 100 ) !== 1 ) {
			return;
		}
		$buckets = (array) glob( $this->root . '/*', GLOB_ONLYDIR );
		if ( ! $buckets ) {
			return;
		}
		$dir = $buckets[ array_rand( $buckets ) ] . '/' . sprintf( '%02x', mt_rand( 0, 255 ) );
		foreach ( (array) glob( $dir . '/{,.}*', GLOB_BRACE ) as $f ) {
			if ( ! is_file( $f ) ) {
				continue;
			}
			$age = $this->now - (int) @filemtime( $f ); // phpcs:ignore
			if ( ( '.tmp' === substr( $f, -4 ) && $age > 3600 ) || $age > 14 * 86400 ) {
				@unlink( $f ); // phpcs:ignore
			}
		}
	}

	/** Dernier recours après un échec d'écriture ou de suppression : on vide tout ce site. */
	public function emergency_reset() {
		foreach ( array_keys( $this->sites ) as $site ) {
			foreach ( (array) glob( $this->root . '/' . $site . '_*', GLOB_ONLYDIR ) as $d ) {
				$this->remove_tree( $d, 3.0 );
			}
		}
	}

	public function close() {}
}

/** Stockage SQLite : une base locale dans wp-content/cache, sans serveur. */
class GOC_Store_SQLite {
	public $name = 'sqlite';
	private $db;
	private $now;

	public static function available() {
		return class_exists( 'PDO' ) && in_array( 'sqlite', PDO::getAvailableDrivers(), true );
	}

	public static function path() {
		if ( defined( 'GOC_SQLITE_PATH' ) ) {
			return GOC_SQLITE_PATH;
		}
		return WP_CONTENT_DIR . '/cache/graphin-object-cache/cache.sqlite';
	}

	public function __construct() {
		$path = self::path();
		$dir  = dirname( $path );
		if ( ! is_dir( $dir ) ) {
			@mkdir( $dir, 0755, true ); // phpcs:ignore
			@file_put_contents( $dir . '/index.php', "<?php\n// Silence.\n" ); // phpcs:ignore
			@file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore
		}
		try {
			$this->open( $path );
		} catch ( Throwable $e ) {
			// Base abîmée (coupure pendant une écriture) : on la recrée, c'est un cache.
			$this->db = null;
			@unlink( $path ); // phpcs:ignore
			$this->open( $path );
		}
		$this->now = time();
	}

	private function open( $path ) {
		$this->db = new PDO( 'sqlite:' . $path, null, null, array(
			PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
			PDO::ATTR_TIMEOUT => 2,
		) );
		// WAL est plus rapide mais exige un disque local ; les hébergements mutualisés
		// stockent souvent les fichiers sur un disque réseau, d'où TRUNCATE par défaut.
		$journal = defined( 'GOC_SQLITE_JOURNAL' ) ? strtoupper( GOC_SQLITE_JOURNAL ) : 'TRUNCATE';
		if ( ! in_array( $journal, array( 'WAL', 'TRUNCATE', 'DELETE' ), true ) ) {
			$journal = 'TRUNCATE';
		}
		$this->db->exec( 'PRAGMA journal_mode = ' . $journal );
		$this->db->exec( 'PRAGMA synchronous = NORMAL' );
		$this->db->exec( 'PRAGMA busy_timeout = 2000' );
		$this->db->exec( 'CREATE TABLE IF NOT EXISTS cache (k TEXT PRIMARY KEY, v BLOB NOT NULL, e INTEGER NOT NULL DEFAULT 0) WITHOUT ROWID' );
		$this->db->exec( 'CREATE INDEX IF NOT EXISTS cache_e ON cache (e)' );
		$this->db->query( 'SELECT 1 FROM cache LIMIT 1' );
	}

	public function get( $key, &$found ) {
		$st = $this->db->prepare( 'SELECT v FROM cache WHERE k = ? AND (e = 0 OR e > ?)' );
		$st->execute( array( $key, $this->now ) );
		$row = $st->fetchColumn();
		if ( false === $row ) {
			$found = false;
			return false;
		}
		$found = true;
		return unserialize( $row ); // phpcs:ignore
	}

	public function get_many( array $keys ) {
		$out = array();
		foreach ( array_chunk( $keys, 200 ) as $chunk ) {
			$in = implode( ',', array_fill( 0, count( $chunk ), '?' ) );
			$st = $this->db->prepare( "SELECT k, v FROM cache WHERE k IN ($in) AND (e = 0 OR e > ?)" );
			$st->execute( array_merge( $chunk, array( $this->now ) ) );
			foreach ( $st->fetchAll( PDO::FETCH_NUM ) as $row ) {
				$out[ $row[0] ] = unserialize( $row[1] ); // phpcs:ignore
			}
		}
		return $out;
	}

	public function set( $key, $value, $ttl ) {
		$st = $this->db->prepare( 'INSERT OR REPLACE INTO cache (k, v, e) VALUES (?, ?, ?)' );
		$st->bindValue( 1, $key );
		$st->bindValue( 2, serialize( $value ), PDO::PARAM_LOB ); // phpcs:ignore
		$st->bindValue( 3, $ttl > 0 ? $this->now + $ttl : 0, PDO::PARAM_INT );
		return $st->execute();
	}

	public function add( $key, $value, $ttl ) {
		$this->db->prepare( 'DELETE FROM cache WHERE k = ? AND e > 0 AND e <= ?' )->execute( array( $key, $this->now ) );
		$st = $this->db->prepare( 'INSERT OR IGNORE INTO cache (k, v, e) VALUES (?, ?, ?)' );
		$st->bindValue( 1, $key );
		$st->bindValue( 2, serialize( $value ), PDO::PARAM_LOB ); // phpcs:ignore
		$st->bindValue( 3, $ttl > 0 ? $this->now + $ttl : 0, PDO::PARAM_INT );
		$st->execute();
		return $st->rowCount() > 0;
	}

	public function delete( $key ) {
		$st = $this->db->prepare( 'DELETE FROM cache WHERE k = ?' );
		$st->execute( array( $key ) );
		return $st->rowCount() > 0;
	}

	public function purge_prefix( $prefix ) {
		$like = str_replace( array( '\\', '%', '_' ), array( '\\\\', '\\%', '\\_' ), $prefix ) . '%';
		$this->db->prepare( "DELETE FROM cache WHERE k LIKE ? ESCAPE '\\'" )->execute( array( $like ) );
		return true;
	}

	/** Purge des entrées expirées, de temps en temps seulement. */
	public function maintenance() {
		if ( mt_rand( 1, 500 ) === 1 ) {
			$this->db->prepare( 'DELETE FROM cache WHERE e > 0 AND e <= ?' )->execute( array( $this->now ) );
		}
	}

	/** Dernier recours après un échec d'écriture : on supprime la base (c'est un cache) pour qu'aucune valeur périmée ne survive. */
	public function emergency_reset() {
		$this->db = null;
		foreach ( array( '', '-journal', '-wal', '-shm' ) as $suffix ) {
			@unlink( self::path() . $suffix ); // phpcs:ignore
		}
	}

	public function close() {
		$this->db = null;
	}
}

/* ── Cache objet ───────────────────────────────────────────────────── */

class WP_Object_Cache {

	/** Cache de la requête en cours : [groupe][clé] => valeur. */
	private $cache = array();

	private $global_groups         = array();
	private $non_persistent_groups = array();

	private $blog_prefix = '';
	private $multisite   = false;
	private $site_salt   = '';

	/** Numéros de génération : changer le numéro rend les anciennes clés invisibles. */
	private $generation  = null;
	private $group_gens  = array();

	/** @var GOC_Store_APCu|GOC_Store_SQLite|null */
	private $store = null;

	public $backend   = 'runtime';
	public $last_error = '';

	public $cache_hits   = 0;
	public $cache_misses = 0;

	public function __construct() {
		global $blog_id, $table_prefix;

		$this->multisite   = function_exists( 'is_multisite' ) && is_multisite();
		$this->blog_prefix = $this->multisite ? (int) $blog_id . ':' : '';

		$salt = defined( 'WP_CACHE_KEY_SALT' ) && WP_CACHE_KEY_SALT ? WP_CACHE_KEY_SALT : '';
		$this->site_salt = 'goc:' . substr( md5( $salt . ABSPATH . ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . $table_prefix ), 0, 12 ) . ':';

		if ( defined( 'GOC_DISABLE' ) && GOC_DISABLE ) {
			return;
		}

		// Choix fait dans Outils > Cache objet (écrit à l'installation), sauf constante GOC_BACKEND.
		// Automatique : APCu s'il existe, sinon fichiers. SQLite n'est utilisé que sur demande,
		// car ses verrous de fichiers sont lents sur les disques réseau des hébergements mutualisés.
		$wanted = defined( 'GOC_BACKEND' ) ? GOC_BACKEND : 'auto'; // goc:backend
		$order  = array(
			'apcu'   => array( 'apcu', 'files' ),
			'sqlite' => array( 'sqlite', 'files' ),
			'files'  => array( 'files' ),
		);
		$order  = isset( $order[ $wanted ] ) ? $order[ $wanted ] : array( 'apcu', 'files' );
		foreach ( $order as $name ) {
			try {
				if ( 'apcu' === $name && GOC_Store_APCu::available() ) {
					$this->store = new GOC_Store_APCu();
				} elseif ( 'sqlite' === $name && GOC_Store_SQLite::available() ) {
					$this->store = new GOC_Store_SQLite();
				} elseif ( 'files' === $name ) {
					$this->store = new GOC_Store_Files();
				}
			} catch ( Throwable $e ) {
				$this->store      = null;
				$this->last_error = $e->getMessage();
			}
			if ( $this->store ) {
				break;
			}
		}
		if ( $this->store ) {
			$this->backend = $this->store->name;
		}
	}

	public function __get( $name ) {
		return isset( $this->$name ) ? $this->$name : null;
	}

	/* — Clés — */

	private function group( $group ) {
		return ( '' === $group || null === $group ) ? 'default' : (string) $group;
	}

	private function persistent( $group ) {
		return $this->store && ! isset( $this->non_persistent_groups[ $group ] );
	}

	private function generation() {
		if ( null === $this->generation ) {
			$hit = false;
			$gen = $this->store_get( $this->site_salt . 'gen', $hit );
			if ( ! $hit || ! is_int( $gen ) ) {
				$gen = time();
				$this->guard( 'set', $this->site_salt . 'gen', $gen, 0 );
			}
			$this->generation = $gen;
		}
		return $this->generation;
	}

	private function group_generation( $group ) {
		if ( ! isset( $this->group_gens[ $group ] ) ) {
			$hit = false;
			$gen = $this->store_get( $this->site_salt . $this->generation() . ':ggen:' . $group, $hit );
			$this->group_gens[ $group ] = ( $hit && is_int( $gen ) ) ? $gen : 0;
		}
		return $this->group_gens[ $group ];
	}

	private function store_key( $key, $group ) {
		$prefix = isset( $this->global_groups[ $group ] ) ? '' : $this->blog_prefix;
		return $this->site_salt . $this->generation() . ':' . $group . '.' . $this->group_generation( $group ) . ':' . $prefix . $key;
	}

	private function runtime_key( $key, $group ) {
		$prefix = ( $this->multisite && ! isset( $this->global_groups[ $group ] ) ) ? $this->blog_prefix : '';
		return $prefix . $key;
	}

	private function valid_key( $key ) {
		if ( is_int( $key ) ) {
			return true;
		}
		if ( is_string( $key ) && '' !== trim( $key ) ) {
			return true;
		}
		return false;
	}

	private function ttl( $expire ) {
		$expire = (int) $expire;
		return $expire > 0 ? $expire : 0;
	}

	/** Appel protégé au stockage : une panne du stockage ne doit jamais casser une page. */
	private function guard( $method, ...$args ) {
		if ( ! $this->store ) {
			return false;
		}
		try {
			return $this->store->$method( ...$args );
		} catch ( Throwable $e ) {
			$this->last_error = $e->getMessage();
			// Une écriture ou une suppression qui échoue peut laisser une valeur périmée dans le cache :
			// on vide alors le stockage de ce site, c'est la seule façon d'être sûr de ne jamais la relire.
			if ( in_array( $method, array( 'set', 'add', 'delete', 'purge_prefix' ), true ) ) {
				try {
					$this->store->emergency_reset();
				} catch ( Throwable $e2 ) {
					$this->last_error .= ' / ' . $e2->getMessage();
				}
			}
			$this->store   = null;
			$this->backend = 'runtime';
			return false;
		}
	}

	private static function copy( $data ) {
		return is_object( $data ) ? clone $data : $data;
	}

	/* — Lecture — */

	public function get( $key, $group = 'default', $force = false, &$found = null ) {
		$group = $this->group( $group );
		if ( ! $this->valid_key( $key ) ) {
			$found = false;
			return false;
		}
		$rk = $this->runtime_key( $key, $group );

		if ( ! $force && isset( $this->cache[ $group ] ) && array_key_exists( $rk, $this->cache[ $group ] ) ) {
			$found = true;
			$this->cache_hits++;
			return self::copy( $this->cache[ $group ][ $rk ] );
		}

		if ( $this->persistent( $group ) ) {
			$hit   = false;
			$value = $this->store_get( $this->store_key( $key, $group ), $hit );
			if ( $hit ) {
				$this->cache[ $group ][ $rk ] = $value;
				$found = true;
				$this->cache_hits++;
				return self::copy( $value );
			}
		}

		$found = false;
		$this->cache_misses++;
		return false;
	}

	private function store_get( $store_key, &$hit ) {
		if ( ! $this->store ) {
			$hit = false;
			return false;
		}
		try {
			$hit = false;
			return $this->store->get( $store_key, $hit );
		} catch ( Throwable $e ) {
			$this->last_error = $e->getMessage();
			$this->store      = null;
			$this->backend    = 'runtime';
			$hit              = false;
			return false;
		}
	}

	public function get_multiple( $keys, $group = 'default', $force = false ) {
		$group  = $this->group( $group );
		$values = array();
		$fetch  = array();

		foreach ( (array) $keys as $key ) {
			if ( ! $this->valid_key( $key ) ) {
				$values[ $key ] = false;
				continue;
			}
			$rk = $this->runtime_key( $key, $group );
			if ( ! $force && isset( $this->cache[ $group ] ) && array_key_exists( $rk, $this->cache[ $group ] ) ) {
				$values[ $key ] = self::copy( $this->cache[ $group ][ $rk ] );
				$this->cache_hits++;
			} elseif ( $this->persistent( $group ) ) {
				$fetch[ $this->store_key( $key, $group ) ] = $key;
				$values[ $key ] = false;
			} else {
				$values[ $key ] = false;
				$this->cache_misses++;
			}
		}

		if ( $fetch && $this->store ) {
			try {
				$got = $this->store->get_many( array_keys( $fetch ) );
			} catch ( Throwable $e ) {
				$this->last_error = $e->getMessage();
				$this->store      = null;
				$this->backend    = 'runtime';
				$got              = array();
			}
			foreach ( $fetch as $sk => $key ) {
				if ( array_key_exists( $sk, $got ) ) {
					$this->cache[ $group ][ $this->runtime_key( $key, $group ) ] = $got[ $sk ];
					$values[ $key ] = self::copy( $got[ $sk ] );
					$this->cache_hits++;
				} else {
					$this->cache_misses++;
				}
			}
		}
		return $values;
	}

	/* — Écriture — */

	public function set( $key, $data, $group = 'default', $expire = 0 ) {
		$group = $this->group( $group );
		if ( ! $this->valid_key( $key ) ) {
			return false;
		}
		$data = self::copy( $data );
		$this->cache[ $group ][ $this->runtime_key( $key, $group ) ] = $data;
		if ( $this->persistent( $group ) ) {
			$sk = $this->store_key( $key, $group );
			if ( false === $this->guard( 'set', $sk, $data, $this->ttl( $expire ) ) && $this->store ) {
				$this->guard( 'delete', $sk ); // écriture refusée (APCu plein, par exemple) : l'ancienne valeur ne doit pas rester
			}
		}
		return true;
	}

	public function set_multiple( array $data, $group = '', $expire = 0 ) {
		$out = array();
		foreach ( $data as $key => $value ) {
			$out[ $key ] = $this->set( $key, $value, $group, $expire );
		}
		return $out;
	}

	public function add( $key, $data, $group = 'default', $expire = 0 ) {
		if ( function_exists( 'wp_suspend_cache_addition' ) && wp_suspend_cache_addition() ) {
			return false;
		}
		$group = $this->group( $group );
		if ( ! $this->valid_key( $key ) ) {
			return false;
		}
		$rk = $this->runtime_key( $key, $group );
		if ( isset( $this->cache[ $group ] ) && array_key_exists( $rk, $this->cache[ $group ] ) ) {
			return false;
		}
		$data = self::copy( $data );
		if ( $this->persistent( $group ) ) {
			$ok = $this->guard( 'add', $this->store_key( $key, $group ), $data, $this->ttl( $expire ) );
			if ( ! $ok && $this->store ) {
				return false; // la clé existe déjà dans le stockage
			}
		}
		$this->cache[ $group ][ $rk ] = $data;
		return true;
	}

	public function add_multiple( array $data, $group = '', $expire = 0 ) {
		$out = array();
		foreach ( $data as $key => $value ) {
			$out[ $key ] = $this->add( $key, $value, $group, $expire );
		}
		return $out;
	}

	public function replace( $key, $data, $group = 'default', $expire = 0 ) {
		$group = $this->group( $group );
		$found = false;
		$this->get( $key, $group, false, $found );
		if ( ! $found ) {
			return false;
		}
		return $this->set( $key, $data, $group, $expire );
	}

	public function delete( $key, $group = 'default', $deprecated = false ) {
		$group = $this->group( $group );
		if ( ! $this->valid_key( $key ) ) {
			return false;
		}
		$rk      = $this->runtime_key( $key, $group );
		$existed = isset( $this->cache[ $group ] ) && array_key_exists( $rk, $this->cache[ $group ] );
		unset( $this->cache[ $group ][ $rk ] );
		if ( $this->persistent( $group ) ) {
			$existed = $this->guard( 'delete', $this->store_key( $key, $group ) ) || $existed;
		}
		return $existed;
	}

	public function delete_multiple( array $keys, $group = '' ) {
		$out = array();
		foreach ( $keys as $key ) {
			$out[ $key ] = $this->delete( $key, $group );
		}
		return $out;
	}

	public function incr( $key, $offset = 1, $group = 'default' ) {
		$group = $this->group( $group );
		$found = false;
		$value = $this->get( $key, $group, false, $found );
		if ( ! $found ) {
			return false;
		}
		if ( ! is_numeric( $value ) ) {
			$value = 0;
		}
		$value = max( 0, (int) $value + (int) $offset );
		$this->set( $key, $value, $group );
		return $value;
	}

	public function decr( $key, $offset = 1, $group = 'default' ) {
		return $this->incr( $key, - (int) $offset, $group );
	}

	/* — Vidage — */

	/** Vide le cache de ce site seulement (les autres sites du serveur ne sont pas touchés). */
	public function flush() {
		$old              = $this->generation();
		$this->cache      = array();
		$this->group_gens = array();
		$gen              = max( time(), $old + 1 );
		$this->generation = $gen;
		$this->guard( 'set', $this->site_salt . 'gen', $gen, 0 );
		// Les anciennes entrées ne sont plus lisibles ; on libère la place quand le stockage le permet.
		$this->guard( 'purge_prefix', $this->site_salt . $old . ':' );
		return true;
	}

	public function flush_runtime() {
		$this->cache = array();
		return true;
	}

	public function flush_group( $group ) {
		$group = $this->group( $group );
		unset( $this->cache[ $group ] );
		$old  = $this->group_generation( $group );
		$next = $old + 1;
		$this->group_gens[ $group ] = $next;
		$this->guard( 'set', $this->site_salt . $this->generation() . ':ggen:' . $group, $next, 0 );
		$this->guard( 'purge_prefix', $this->site_salt . $this->generation() . ':' . $group . '.' . $old . ':' );
		return true;
	}

	/* — Groupes et multisite — */

	public function add_global_groups( $groups ) {
		foreach ( (array) $groups as $g ) {
			$this->global_groups[ $g ] = true;
		}
	}

	public function add_non_persistent_groups( $groups ) {
		foreach ( (array) $groups as $g ) {
			$this->non_persistent_groups[ $g ] = true;
		}
	}

	public function switch_to_blog( $blog_id ) {
		$this->blog_prefix = $this->multisite ? (int) $blog_id . ':' : '';
	}

	public function close() {
		if ( $this->store ) {
			try {
				$this->store->maintenance();
				$this->store->close();
			} catch ( Throwable $e ) {
				$this->last_error = $e->getMessage();
			}
		}
		return true;
	}

	/** Statistiques pour l'écran d'administration et la console. */
	public function goc_stats() {
		return array(
			'backend' => $this->backend,
			'hits'    => $this->cache_hits,
			'misses'  => $this->cache_misses,
			'error'   => $this->last_error,
			'version' => GOC_DROPIN_VERSION,
		);
	}

	public function stats() {
		echo '<p><strong>Graph\'in Object Cache</strong> (' . esc_html( $this->backend ) . ') : ' . (int) $this->cache_hits . ' succès, ' . (int) $this->cache_misses . " échecs</p>\n";
	}
}
