<?php
/**
 * Plugin Name:       Graph'in Object Cache
 * Description:       Cache objet persistant sans serveur Redis : APCu quand le serveur l'offre, sinon des fichiers sans verrou (SQLite en option). Un préfixe par site, un vidage en un clic, un retrait propre à la désactivation.
 * Version:           1.2.1
 * Author:            Graph'in
 * Author URI:        https://www.graph-in.fr/
 * Requires at least: 6.1
 * Requires PHP:      7.4
 * License:           GPL-2.0-or-later
 * Text Domain:       graphin-object-cache
 * Update URI:         https://github.com/graphin-wp/Graphin-Object-cache
 */

defined( 'ABSPATH' ) || exit;

define( 'GOC_VERSION', '1.2.1' );
define( 'GOC_FILE', __FILE__ );
define( 'GOC_SOURCE', __DIR__ . '/drop-in/object-cache.php' );
define( 'GOC_TARGET', WP_CONTENT_DIR . '/object-cache.php' );
define( 'GOC_MARKER', 'Graphin-Object-Cache-Drop-In:' );

class GOC_Plugin {

	public static function init() {
		register_activation_hook( GOC_FILE, array( __CLASS__, 'activate' ) );
		register_deactivation_hook( GOC_FILE, array( __CLASS__, 'deactivate' ) );

		if ( is_admin() ) {
			add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
			add_action( 'admin_init', array( __CLASS__, 'maybe_upgrade_dropin' ) );
			add_action( 'admin_post_goc_flush', array( __CLASS__, 'handle_flush' ) );
			add_action( 'admin_post_goc_install', array( __CLASS__, 'handle_install' ) );
			add_action( 'admin_post_goc_remove', array( __CLASS__, 'handle_remove' ) );
			add_action( 'admin_post_goc_backend', array( __CLASS__, 'handle_backend' ) );
			add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
			add_filter( 'plugin_action_links_' . plugin_basename( GOC_FILE ), array( __CLASS__, 'action_links' ) );
		}
	}

	/* ── Drop-in ─────────────────────────────────────────────────────── */

	/** Version du drop-in installé : null si absent, 'other' s'il appartient à une autre extension. */
	public static function installed_version() {
		if ( ! file_exists( GOC_TARGET ) ) {
			return null;
		}
		$head = (string) @file_get_contents( GOC_TARGET, false, null, 0, 2048 ); // phpcs:ignore
		if ( preg_match( '/' . preg_quote( GOC_MARKER, '/' ) . '\s*([0-9.]+)/', $head, $m ) ) {
			return $m[1];
		}
		return 'other';
	}

	public static function source_version() {
		$head = (string) @file_get_contents( GOC_SOURCE, false, null, 0, 2048 ); // phpcs:ignore
		return preg_match( '/' . preg_quote( GOC_MARKER, '/' ) . '\s*([0-9.]+)/', $head, $m ) ? $m[1] : '0';
	}

	/* ── Diagnostic OPcache ──────────────────────────────────────────── */

	/**
	 * Relevé d'OPcache (le cache du code PHP) tel que ce serveur le laisse lire.
	 * 'state' vaut 'absent' (extension non chargée), 'off' (désactivé), 'restricted'
	 * (statistiques illisibles depuis le site) ou 'on'.
	 */
	public static function opcache_report() {
		$ini = array();
		foreach ( array( 'enable', 'memory_consumption', 'max_accelerated_files', 'interned_strings_buffer', 'validate_timestamps', 'revalidate_freq', 'restrict_api' ) as $key ) {
			$value       = ini_get( 'opcache.' . $key );
			$ini[ $key ] = ( false === $value ) ? null : $value;
		}
		$report = array(
			'state'  => 'absent',
			'ini'    => $ini,
			'status' => null,
		);
		if ( ! function_exists( 'opcache_get_status' ) ) {
			return $report;
		}
		if ( ! filter_var( $ini['enable'], FILTER_VALIDATE_BOOLEAN ) ) {
			$report['state'] = 'off';
			return $report;
		}
		$status = @opcache_get_status( false ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! is_array( $status ) ) {
			$report['state'] = 'restricted';
			return $report;
		}
		if ( isset( $status['opcache_enabled'] ) && ! $status['opcache_enabled'] ) {
			$report['state'] = 'off';
			return $report;
		}
		$report['state']  = 'on';
		$report['status'] = $status;
		return $report;
	}

	/**
	 * Lecture du relevé en phrases : une liste de messages, chacun avec un niveau (ok, warn, bad).
	 * Sans appel à WordPress, pour pouvoir être testée seule (bin/test-opcache.php).
	 */
	public static function opcache_verdict( $report ) {
		$say = function ( $level, $text ) {
			return array( 'level' => $level, 'text' => $text );
		};
		switch ( $report['state'] ) {
			case 'absent':
				return array( $say( 'warn', "L'extension OPcache n'est pas chargée sur ce serveur : PHP relit et recompile chaque fichier à chaque requête." ) );
			case 'off':
				return array( $say( 'bad', "OPcache est désactivé sur ce serveur (opcache.enable = 0) : PHP relit et recompile chaque fichier à chaque requête. Le réglage est celui de l'hébergeur." ) );
			case 'restricted':
				return array( $say( 'warn', "OPcache ne laisse pas lire ses statistiques depuis ce site (accès restreint par l'hébergeur, ou cache inactif pour ce processus). Impossible de dire s'il est plein." ) );
		}

		$s     = is_array( $report['status'] ) ? $report['status'] : array();
		$st    = isset( $s['opcache_statistics'] ) ? $s['opcache_statistics'] : array();
		$mem   = isset( $s['memory_usage'] ) ? $s['memory_usage'] : array();
		$free  = isset( $mem['free_memory'] ) ? (float) $mem['free_memory'] : 0;
		$total = $free + ( isset( $mem['used_memory'] ) ? (float) $mem['used_memory'] : 0 ) + ( isset( $mem['wasted_memory'] ) ? (float) $mem['wasted_memory'] : 0 );
		$free_pct   = $total > 0 ? 100 * $free / $total : 100;
		$wasted_pct = isset( $mem['current_wasted_percentage'] ) ? (float) $mem['current_wasted_percentage'] : 0;
		$oom        = isset( $st['oom_restarts'] ) ? (int) $st['oom_restarts'] : 0;
		$hash       = isset( $st['hash_restarts'] ) ? (int) $st['hash_restarts'] : 0;
		$keys       = isset( $st['num_cached_keys'] ) ? (int) $st['num_cached_keys'] : 0;
		$max_keys   = isset( $st['max_cached_keys'] ) ? (int) $st['max_cached_keys'] : 0;
		$key_pct    = $max_keys > 0 ? 100 * $keys / $max_keys : 0;
		$hits       = isset( $st['hits'] ) ? (int) $st['hits'] : 0;
		$misses     = isset( $st['misses'] ) ? (int) $st['misses'] : 0;
		$rate       = ( $hits + $misses ) > 0 ? 100 * $hits / ( $hits + $misses ) : 100;

		$out = array();
		if ( $oom > 0 ) {
			$out[] = $say( 'bad', sprintf( "La mémoire d'OPcache a manqué %d fois : il s'est vidé entièrement puis a tout recompilé. C'est le signe d'un cache trop petit pour le code chargé.", $oom ) );
		} elseif ( ! empty( $s['cache_full'] ) ) {
			$out[] = $say( 'bad', "Le cache est plein : les fichiers qui n'y tiennent plus sont recompilés à chaque requête." );
		} elseif ( $free_pct < 5 ) {
			$out[] = $say( 'warn', sprintf( "Il reste moins de 5 %% de mémoire libre (%.1f %%).", $free_pct ) );
		}
		if ( $hash > 0 || $key_pct >= 95 ) {
			$out[] = $say( 'bad', sprintf( "La limite du nombre de fichiers est atteinte (%d sur %d, opcache.max_accelerated_files) : les fichiers en trop ne sont pas gardés.", $keys, $max_keys ) );
		} elseif ( $key_pct >= 80 ) {
			$out[] = $say( 'warn', sprintf( "Le nombre de fichiers approche la limite (%d sur %d).", $keys, $max_keys ) );
		}
		if ( $wasted_pct >= 5 ) {
			$out[] = $say( 'warn', sprintf( "%.1f %% de la mémoire est perdue en anciennes versions de fichiers : OPcache va redémarrer de lui-même.", $wasted_pct ) );
		}
		if ( ( $hits + $misses ) >= 1000 && $rate < 90 ) {
			$out[] = $say( 'warn', sprintf( "Taux de réussite bas : %.1f %% des lectures de fichiers viennent du cache (au-dessus de 95 %% sur un site sain). Normal juste après un redémarrage.", $rate ) );
		}
		if ( ! $out ) {
			$out[] = $say( 'ok', 'Rien d\'anormal : de la place restante, des fichiers qui restent en cache.' );
		}
		return $out;
	}

	/** Un stockage persistant est-il disponible sur ce serveur ? */
	public static function backends() {
		$apcu   = function_exists( 'apcu_fetch' ) && function_exists( 'apcu_enabled' ) && apcu_enabled();
		$sqlite = class_exists( 'PDO' ) && in_array( 'sqlite', PDO::getAvailableDrivers(), true );
		$files  = is_dir( WP_CONTENT_DIR ) && is_writable( WP_CONTENT_DIR );
		return array( 'apcu' => $apcu, 'sqlite' => $sqlite, 'files' => $files );
	}

	public static function install_dropin() {
		$current = self::installed_version();
		if ( 'other' === $current ) {
			return new WP_Error( 'goc_other', "Un autre cache objet est déjà en place (wp-content/object-cache.php). Retirez-le d'abord." );
		}
		$b = self::backends();
		if ( ! $b['apcu'] && ! $b['sqlite'] && ! $b['files'] ) {
			return new WP_Error( 'goc_backend', "Aucun stockage n'est disponible sur ce serveur (APCu, fichiers, SQLite) : impossible d'activer le cache objet." );
		}
		if ( ! is_writable( WP_CONTENT_DIR ) ) {
			return new WP_Error( 'goc_write', "Le dossier wp-content n'est pas accessible en écriture." );
		}
		// Le stockage choisi dans l'écran d'administration est écrit dans le drop-in,
		// car le drop-in se charge avant la base de données et ne peut pas lire les options.
		$choice = get_option( 'goc_backend', 'auto' );
		if ( ! in_array( $choice, array( 'auto', 'apcu', 'files', 'sqlite' ), true ) ) {
			$choice = 'auto';
		}
		$code = (string) file_get_contents( GOC_SOURCE ); // phpcs:ignore
		$code = str_replace( "GOC_BACKEND : 'auto'; // goc:backend", "GOC_BACKEND : '" . $choice . "'; // goc:backend", $code );
		// Copie atomique : on écrit un fichier temporaire, puis on le renomme.
		$tmp = GOC_TARGET . '.goc-tmp';
		if ( false === @file_put_contents( $tmp, $code ) ) { // phpcs:ignore
			return new WP_Error( 'goc_copy', 'Copie du drop-in impossible.' );
		}
		if ( ! @rename( $tmp, GOC_TARGET ) ) { // phpcs:ignore
			@unlink( $tmp ); // phpcs:ignore
			return new WP_Error( 'goc_copy', 'Mise en place du drop-in impossible.' );
		}
		if ( function_exists( 'opcache_invalidate' ) ) {
			@opcache_invalidate( GOC_TARGET, true ); // phpcs:ignore
		}
		return true;
	}

	public static function remove_dropin() {
		if ( in_array( self::installed_version(), array( null, 'other' ), true ) ) {
			return false;
		}
		wp_cache_flush();
		$ok = @unlink( GOC_TARGET ); // phpcs:ignore
		if ( function_exists( 'opcache_invalidate' ) ) {
			@opcache_invalidate( GOC_TARGET, true ); // phpcs:ignore
		}
		return $ok;
	}

	/* ── Cycle de vie ────────────────────────────────────────────────── */

	public static function activate() {
		$r = self::install_dropin();
		update_option( 'goc_last_result', is_wp_error( $r ) ? $r->get_error_message() : 'ok', false );
	}

	public static function deactivate() {
		self::remove_dropin();
		delete_option( 'goc_last_result' );
	}

	/** Après une mise à jour de l'extension, le drop-in suit sa version. */
	public static function maybe_upgrade_dropin() {
		$cur = self::installed_version();
		if ( $cur && 'other' !== $cur && version_compare( $cur, self::source_version(), '<' ) ) {
			self::install_dropin();
		}
	}

	/* ── Administration ──────────────────────────────────────────────── */

	public static function menu() {
		add_management_page( "Cache objet Graph'in", 'Cache objet', 'manage_options', 'graphin-object-cache', array( __CLASS__, 'page' ) );
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'tools.php?page=graphin-object-cache' ) ) . '">Réglages</a>' );
		return $links;
	}

	public static function notices() {
		$r = get_option( 'goc_last_result' );
		if ( $r && 'ok' !== $r && current_user_can( 'manage_options' ) ) {
			echo '<div class="notice notice-error"><p><strong>Graph\'in Object Cache :</strong> ' . esc_html( $r ) . '</p></div>';
		}
		if ( isset( $_GET['page'], $_GET['goc'] ) && 'graphin-object-cache' === $_GET['page'] ) { // phpcs:ignore
			$msg = array(
				'flushed'   => 'Cache objet vidé.',
				'installed' => 'Drop-in installé.',
				'removed'   => 'Drop-in retiré : le cache objet est désactivé.',
				'saved'     => 'Stockage enregistré.',
				'error'     => 'Action impossible : ' . esc_html( (string) get_option( 'goc_last_result' ) ),
			);
			$key = sanitize_key( $_GET['goc'] ); // phpcs:ignore
			if ( isset( $msg[ $key ] ) ) {
				$class = 'error' === $key ? 'notice-error' : 'notice-success';
				echo '<div class="notice ' . esc_attr( $class ) . ' is-dismissible"><p>' . $msg[ $key ] . '</p></div>'; // phpcs:ignore
			}
		}
	}

	private static function action_url( $action ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=' . $action ), $action );
	}

	private static function back( $code ) {
		wp_safe_redirect( admin_url( 'tools.php?page=graphin-object-cache&goc=' . $code ) );
		exit;
	}

	public static function handle_flush() {
		check_admin_referer( 'goc_flush' );
		current_user_can( 'manage_options' ) || wp_die( 'Accès refusé.' );
		wp_cache_flush();
		self::back( 'flushed' );
	}

	public static function handle_install() {
		check_admin_referer( 'goc_install' );
		current_user_can( 'manage_options' ) || wp_die( 'Accès refusé.' );
		$r = self::install_dropin();
		update_option( 'goc_last_result', is_wp_error( $r ) ? $r->get_error_message() : 'ok', false );
		self::back( is_wp_error( $r ) ? 'error' : 'installed' );
	}

	public static function handle_backend() {
		check_admin_referer( 'goc_backend' );
		current_user_can( 'manage_options' ) || wp_die( 'Accès refusé.' );
		$choice = isset( $_POST['goc_backend'] ) ? sanitize_key( wp_unslash( $_POST['goc_backend'] ) ) : 'auto';
		update_option( 'goc_backend', in_array( $choice, array( 'auto', 'apcu', 'files', 'sqlite' ), true ) ? $choice : 'auto', false );
		$installed = self::installed_version();
		if ( $installed && 'other' !== $installed ) {
			wp_cache_flush();
			$r = self::install_dropin();
			if ( is_wp_error( $r ) ) {
				update_option( 'goc_last_result', $r->get_error_message(), false );
				self::back( 'error' );
			}
		}
		self::back( 'saved' );
	}

	public static function handle_remove() {
		check_admin_referer( 'goc_remove' );
		current_user_can( 'manage_options' ) || wp_die( 'Accès refusé.' );
		self::remove_dropin();
		self::back( 'removed' );
	}

	/** Bloc « Cache du code PHP (OPcache) » de l'écran : relevé, lecture en phrases, réglages. */
	private static function render_opcache() {
		$report  = self::opcache_report();
		$verdict = self::opcache_verdict( $report );
		$colors  = array( 'ok' => '#1a7f37', 'warn' => '#b26200', 'bad' => '#b32d2e' );
		$ini     = $report['ini'];

		echo '<h2 style="margin-top:28px">Cache du code PHP (OPcache)</h2>';
		echo '<p class="description" style="max-width:760px">OPcache garde en mémoire les fichiers PHP déjà compilés. Sur un hébergement mutualisé, il peut être partagé avec les autres sites du même hébergement, et son réglage appartient à l\'hébergeur.</p>';
		foreach ( $verdict as $v ) {
			echo '<p style="max-width:760px;border-left:4px solid ' . esc_attr( $colors[ $v['level'] ] ) . ';padding:4px 10px;margin:8px 0"><strong>' . esc_html( $v['text'] ) . '</strong></p>';
		}

		echo '<table class="widefat striped" style="max-width:760px"><tbody>';
		$row = function ( $k, $v ) {
			echo '<tr><th style="width:260px">' . esc_html( $k ) . '</th><td>' . esc_html( $v ) . '</td></tr>';
		};
		$num = function ( $n ) {
			return number_format_i18n( (float) $n );
		};

		if ( 'on' === $report['state'] ) {
			$s    = $report['status'];
			$st   = isset( $s['opcache_statistics'] ) ? $s['opcache_statistics'] : array();
			$mem  = isset( $s['memory_usage'] ) ? $s['memory_usage'] : array();
			$used = isset( $mem['used_memory'] ) ? (float) $mem['used_memory'] : 0;
			$free = isset( $mem['free_memory'] ) ? (float) $mem['free_memory'] : 0;
			$lost = isset( $mem['wasted_memory'] ) ? (float) $mem['wasted_memory'] : 0;
			$all  = $used + $free + $lost;
			$row( 'État', 'Actif' );
			if ( $all > 0 ) {
				$row( 'Mémoire', size_format( $used, 1 ) . ' utilisés sur ' . size_format( $all, 1 ) . ' (' . round( 100 * $free / $all, 1 ) . ' % libres, ' . size_format( $lost, 1 ) . ' perdus)' );
			}
			$row( 'Fichiers en cache', $num( isset( $st['num_cached_scripts'] ) ? $st['num_cached_scripts'] : 0 ) . ' fichiers (' . $num( isset( $st['num_cached_keys'] ) ? $st['num_cached_keys'] : 0 ) . ' clés sur ' . $num( isset( $st['max_cached_keys'] ) ? $st['max_cached_keys'] : 0 ) . ' possibles)' );
			$hits   = isset( $st['hits'] ) ? (int) $st['hits'] : 0;
			$misses = isset( $st['misses'] ) ? (int) $st['misses'] : 0;
			$row( 'Lectures de fichiers', $num( $hits ) . ' servies par le cache, ' . $num( $misses ) . ' manquées' . ( ( $hits + $misses ) ? ' (' . round( 100 * $hits / ( $hits + $misses ), 1 ) . ' %)' : '' ) );
			$row( 'Vidages complets', $num( isset( $st['oom_restarts'] ) ? $st['oom_restarts'] : 0 ) . ' par manque de mémoire, ' . $num( isset( $st['hash_restarts'] ) ? $st['hash_restarts'] : 0 ) . ' par manque de clés, ' . $num( isset( $st['manual_restarts'] ) ? $st['manual_restarts'] : 0 ) . ' demandés' );
			if ( ! empty( $st['start_time'] ) ) {
				$row( 'Actif depuis', wp_date( 'j M Y H:i', (int) $st['start_time'] ) );
			}
			if ( ! empty( $st['last_restart_time'] ) ) {
				$row( 'Dernier vidage complet', wp_date( 'j M Y H:i', (int) $st['last_restart_time'] ) );
			}
		} else {
			$row( 'État', array( 'absent' => 'Extension non chargée', 'off' => 'Désactivé', 'restricted' => 'Statistiques illisibles depuis le site' )[ $report['state'] ] );
		}

		$row( 'Réglage : mémoire', null === $ini['memory_consumption'] ? 'inconnu' : $ini['memory_consumption'] . ' Mo (opcache.memory_consumption)' );
		$row( 'Réglage : fichiers', null === $ini['max_accelerated_files'] ? 'inconnu' : $num( $ini['max_accelerated_files'] ) . ' (opcache.max_accelerated_files)' );
		$row( 'Réglage : relecture', null === $ini['validate_timestamps'] ? 'inconnu' : ( filter_var( $ini['validate_timestamps'], FILTER_VALIDATE_BOOLEAN ) ? 'vérifie les fichiers modifiés toutes les ' . (int) $ini['revalidate_freq'] . ' s' : 'ne revérifie jamais les fichiers' ) );
		if ( ! empty( $ini['restrict_api'] ) ) {
			$row( 'Réglage : accès aux statistiques', 'limité au dossier ' . $ini['restrict_api'] );
		}

		$files = get_included_files();
		$bytes = 0;
		foreach ( $files as $f ) {
			$bytes += (int) @filesize( $f ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		$row( 'Cette page d\'administration', $num( count( $files ) ) . ' fichiers PHP chargés (' . size_format( $bytes, 1 ) . ' de code source)' );
		echo '</tbody></table>';
	}

	public static function page() {
		global $wp_object_cache;
		$installed = self::installed_version();
		$b         = self::backends();
		$stats     = ( is_object( $wp_object_cache ) && method_exists( $wp_object_cache, 'goc_stats' ) ) ? $wp_object_cache->goc_stats() : null;
		$labels    = array( 'apcu' => 'APCu (mémoire de PHP)', 'files' => 'Fichiers (un par clé, sans verrou)', 'sqlite' => 'SQLite (fichier local)', 'runtime' => 'Aucun (cache limité à la requête)' );

		echo '<div class="wrap"><h1>Cache objet Graph\'in</h1>';
		echo '<table class="widefat striped" style="max-width:760px"><tbody>';
		$row = function ( $k, $v ) {
			echo '<tr><th style="width:260px">' . esc_html( $k ) . '</th><td>' . $v . '</td></tr>'; // phpcs:ignore
		};
		if ( null === $installed ) {
			$row( 'Drop-in', '<strong>Absent</strong> : le cache objet n\'est pas actif.' );
		} elseif ( 'other' === $installed ) {
			$row( 'Drop-in', '<strong>Un autre cache objet est en place</strong> : il n\'appartient pas à cette extension.' );
		} else {
			$row( 'Drop-in', 'Installé, version ' . esc_html( $installed ) );
		}
		$row( 'APCu sur ce serveur', $b['apcu'] ? 'Disponible' : 'Non disponible' );
		$row( 'Fichiers sur ce serveur', $b['files'] ? 'Disponible' : 'Non disponible' );
		$row( 'SQLite sur ce serveur', $b['sqlite'] ? 'Disponible' : 'Non disponible' );
		if ( $stats ) {
			$row( 'Stockage utilisé', esc_html( $labels[ $stats['backend'] ] ?? $stats['backend'] ) );
			$total = $stats['hits'] + $stats['misses'];
			$ratio = $total ? round( 100 * $stats['hits'] / $total ) . ' %' : 'n/a';
			$row( 'Cette page', (int) $stats['hits'] . ' lectures servies par le cache, ' . (int) $stats['misses'] . ' manquées (' . $ratio . ')' );
			if ( $stats['error'] ) {
				$row( 'Dernière erreur', '<code>' . esc_html( $stats['error'] ) . '</code>' );
			}
		}
		$row( 'WordPress voit un cache persistant', wp_using_ext_object_cache() ? 'Oui' : 'Non' );
		echo '</tbody></table>';

		self::render_opcache();

		echo '<p style="margin-top:16px">';
		if ( $installed && 'other' !== $installed ) {
			echo '<a class="button button-primary" href="' . esc_url( self::action_url( 'goc_flush' ) ) . '">Vider le cache objet</a> ';
			echo '<a class="button" href="' . esc_url( self::action_url( 'goc_remove' ) ) . '" onclick="return confirm(\'Retirer le drop-in et désactiver le cache objet ?\')">Retirer le drop-in</a>';
		} elseif ( null === $installed ) {
			echo '<a class="button button-primary" href="' . esc_url( self::action_url( 'goc_install' ) ) . '">Installer le drop-in</a>';
		}
		echo '</p>';
		$choice = get_option( 'goc_backend', 'auto' );
		echo '<h2>Stockage</h2><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'goc_backend' );
		echo '<input type="hidden" name="action" value="goc_backend">';
		$opts = array(
			'auto'   => 'Automatique : APCu si disponible, sinon fichiers',
			'files'  => 'Fichiers uniquement (conseillé sur un hébergement mutualisé réparti sur plusieurs serveurs)',
			'apcu'   => 'APCu uniquement (serveur unique)',
			'sqlite' => 'SQLite uniquement (disque local seulement : ses verrous sont lents sur un disque réseau)',
		);
		foreach ( $opts as $k => $label ) {
			echo '<p><label><input type="radio" name="goc_backend" value="' . esc_attr( $k ) . '"' . checked( $choice, $k, false ) . '> ' . esc_html( $label ) . '</label></p>';
		}
		submit_button( 'Enregistrer le stockage', 'secondary', 'submit', false );
		echo '</form>';
		echo '<p class="description" style="max-width:760px">En cas de souci, ajoutez <code>define( \'GOC_DISABLE\', true );</code> dans wp-config.php : le site repasse sans cache persistant, sans rien casser. Désactiver l\'extension retire le drop-in.</p>';
		echo '</div>';
	}
}

require_once __DIR__ . '/includes/class-graphin-gh-updater.php';
Graphin_GH_Updater_V1::boot( array(
	'repo'         => 'graphin-wp/Graphin-Object-cache',
	'slug'         => 'graphin-object-cache',
	'basename'     => 'graphin-object-cache/graphin-object-cache.php',
	'version'      => GOC_VERSION,
	'name'         => "Graph'in Object Cache",
	'description'  => 'Cache objet persistant sans serveur Redis : APCu ou fichiers sans verrou.',
	'requires_php' => '7.4',
	'requires_wp'  => '6.1',
) );

GOC_Plugin::init();
