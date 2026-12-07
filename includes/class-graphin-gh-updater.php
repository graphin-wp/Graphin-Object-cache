<?php
/**
 * Mises à jour d'un module Graph'in depuis les releases GitHub du dépôt graphin-wp/<module>.
 *
 * Source de référence : ~/claude-config/projets/graphin-mises-a-jour/class-graphin-gh-updater.php
 * Une copie identique vit dans chaque module (includes/class-graphin-gh-updater.php).
 * Le nom de classe porte un numéro de version : si deux modules embarquent des versions différentes,
 * chacun garde la sienne sans collision.
 *
 * Passe par le mécanisme standard de WordPress : bouton « Mettre à jour », mises à jour automatiques
 * et pilotage par la console fonctionnent sans rien de plus.
 *
 * Garde-fous :
 *  - le zip n'est installé que si son empreinte SHA-256 correspond au fichier .sha256 de la release ;
 *  - l'installation automatique n'a lieu que 24 h après la publication (bouton manuel : tout de suite) ;
 *  - GRAPHIN_AUTOUPDATE à false dans wp-config.php coupe l'automatique sur le site ;
 *  - filtre « graphin_updater_auto » (slug, bool) pour couper un seul module ;
 *  - la version distante doit être strictement supérieure, et PHP / WordPress assez récents ;
 *  - cache de 6 h, lecture conditionnelle (ETag) et repli sans l'API si GitHub limite les requêtes.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Graphin_GH_Updater_V1' ) ) {

	class Graphin_GH_Updater_V1 {

		/** Délai avant l'installation automatique d'une release, en secondes. */
		const MATURITY = 86400;

		/** @var array Réglages : repo, slug, basename, version, name, description, requires_php, requires_wp. */
		private $cfg;

		/**
		 * @param array $cfg repo « graphin-wp/graphin-code », slug « graphin-code », basename « graphin-code/graphin-code.php »,
		 *                   version courante, name, description, requires_php, requires_wp.
		 */
		public static function boot( array $cfg ) {
			$u = new self( $cfg );
			add_filter( 'pre_set_site_transient_update_plugins', array( $u, 'check' ) );
			add_filter( 'plugins_api', array( $u, 'info' ), 20, 3 );
			add_filter( 'upgrader_source_selection', array( $u, 'fix_folder' ), 10, 4 );
			add_filter( 'upgrader_pre_download', array( $u, 'verify_download' ), 10, 4 );
			add_filter( 'auto_update_plugin', array( $u, 'auto' ), 20, 2 );
			add_action( 'upgrader_process_complete', array( $u, 'flush' ), 10, 0 );
			return $u;
		}

		public function __construct( array $cfg ) {
			$this->cfg = $cfg + array(
				'name'         => $cfg['slug'],
				'description'  => '',
				'requires_php' => '7.2',
				'requires_wp'  => '5.6',
			);
		}

		/* ── Fonctions pures (testées sans WordPress) ──────────────────────── */

		/** « v1.2.3 » → « 1.2.3 ». */
		public static function clean_tag( $tag ) {
			return ltrim( trim( (string) $tag ), 'vV' );
		}

		/** Adresse du zip parmi les fichiers d'une release, ou ''. */
		public static function pick_package( $assets, $slug ) {
			if ( is_array( $assets ) ) {
				foreach ( $assets as $a ) {
					if ( isset( $a['name'], $a['browser_download_url'] ) && $slug . '.zip' === $a['name'] ) {
						return (string) $a['browser_download_url'];
					}
				}
			}
			return '';
		}

		/** Empreinte SHA-256 lue dans le contenu d'un fichier .sha256 (« hash » ou « hash  nom »), ou ''. */
		public static function parse_sha( $body ) {
			if ( preg_match( '/\b([a-f0-9]{64})\b/i', (string) $body, $m ) ) {
				return strtolower( $m[1] );
			}
			return '';
		}

		/** Vrai si la release est publiée depuis assez longtemps pour l'installation automatique. */
		public static function is_mature( $published, $now ) {
			$t = strtotime( (string) $published );
			return $t && ( $now - $t ) >= self::MATURITY;
		}

		/** Vrai si la version distante doit être proposée. */
		public static function is_newer( $remote, $current ) {
			return '' !== $remote && version_compare( $remote, $current, '>' );
		}

		/* ── Lecture de la release ─────────────────────────────────────────── */

		private function key() {
			return 'ggh_' . substr( md5( $this->cfg['repo'] ), 0, 12 );
		}

		public function flush() {
			delete_site_transient( $this->key() );
		}

		/** @return array version, package, notes, published, url (vide si rien de lisible). */
		private function release() {
			$cached = get_site_transient( $this->key() );
			if ( is_array( $cached ) && isset( $cached['data'] ) ) {
				return $cached['data'];
			}
			$old  = is_array( $cached ) ? $cached : array();
			$repo = $this->cfg['repo'];

			$headers = array(
				'Accept'     => 'application/vnd.github+json',
				'User-Agent' => $this->cfg['slug'] . '/' . $this->cfg['version'],
			);
			if ( ! empty( $old['etag'] ) && ! empty( $old['last'] ) ) {
				$headers['If-None-Match'] = $old['etag'];
			}
			$res  = wp_remote_get( 'https://api.github.com/repos/' . $repo . '/releases/latest', array( 'timeout' => 8, 'headers' => $headers ) );
			$code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
			$data = array();
			$etag = '';

			if ( 304 === $code && ! empty( $old['last'] ) ) {
				$data = $old['last'];
				$etag = $old['etag'];
			} elseif ( 200 === $code ) {
				$json = json_decode( wp_remote_retrieve_body( $res ), true );
				if ( is_array( $json ) && ! empty( $json['tag_name'] ) ) {
					$package = self::pick_package( isset( $json['assets'] ) ? $json['assets'] : array(), $this->cfg['slug'] );
					if ( '' !== $package ) {
						$data = array(
							'version'   => self::clean_tag( $json['tag_name'] ),
							'package'   => $package,
							'notes'     => isset( $json['body'] ) ? (string) $json['body'] : '',
							'published' => isset( $json['published_at'] ) ? (string) $json['published_at'] : '',
							'url'       => isset( $json['html_url'] ) ? (string) $json['html_url'] : 'https://github.com/' . $repo,
						);
						$etag = (string) wp_remote_retrieve_header( $res, 'etag' );
					}
				}
			} else {
				$data = $this->release_fallback();
			}

			set_site_transient(
				$this->key(),
				array( 'data' => $data, 'last' => $data, 'etag' => $etag ),
				$data ? 6 * HOUR_IN_SECONDS : HOUR_IN_SECONDS
			);
			return $data;
		}

		/** Repli sans l'API (limite de requêtes atteinte) : on suit la redirection de « releases/latest ». */
		private function release_fallback() {
			$repo = $this->cfg['repo'];
			$res  = wp_remote_head( 'https://github.com/' . $repo . '/releases/latest', array( 'timeout' => 8, 'redirection' => 0 ) );
			if ( is_wp_error( $res ) ) {
				return array();
			}
			$loc = (string) wp_remote_retrieve_header( $res, 'location' );
			if ( ! preg_match( '#/releases/tag/([^/?\s]+)$#', $loc, $m ) ) {
				return array();
			}
			$tag = rawurldecode( $m[1] );
			return array(
				'version'   => self::clean_tag( $tag ),
				'package'   => 'https://github.com/' . $repo . '/releases/download/' . rawurlencode( $tag ) . '/' . $this->cfg['slug'] . '.zip',
				'notes'     => '',
				'published' => '', // inconnue : pas d'installation automatique, bouton manuel seulement.
				'url'       => 'https://github.com/' . $repo . '/releases/tag/' . rawurlencode( $tag ),
			);
		}

		/* ── Branchements WordPress ────────────────────────────────────────── */

		private function env_ok() {
			return version_compare( PHP_VERSION, $this->cfg['requires_php'], '>=' )
				&& version_compare( get_bloginfo( 'version' ), $this->cfg['requires_wp'], '>=' );
		}

		public function check( $transient ) {
			if ( ! is_object( $transient ) ) {
				return $transient;
			}
			$r = $this->release();
			if ( empty( $r['version'] ) || empty( $r['package'] ) ) {
				return $transient;
			}
			$item = (object) array(
				'id'           => 'github.com/' . $this->cfg['repo'],
				'slug'         => $this->cfg['slug'],
				'plugin'       => $this->cfg['basename'],
				'new_version'  => $r['version'],
				'url'          => 'https://github.com/' . $this->cfg['repo'],
				'package'      => $r['package'],
				'tested'       => get_bloginfo( 'version' ),
				'requires_php' => $this->cfg['requires_php'],
				'icons'        => array(),
				'banners'      => array(),
			);
			if ( self::is_newer( $r['version'], $this->cfg['version'] ) && $this->env_ok() ) {
				if ( ! isset( $transient->response ) || ! is_array( $transient->response ) ) {
					$transient->response = array();
				}
				$transient->response[ $this->cfg['basename'] ] = $item;
			} else {
				if ( ! isset( $transient->no_update ) || ! is_array( $transient->no_update ) ) {
					$transient->no_update = array();
				}
				$transient->no_update[ $this->cfg['basename'] ] = $item;
			}
			return $transient;
		}

		public function info( $result, $action, $args ) {
			if ( 'plugin_information' !== $action || ! isset( $args->slug ) || $this->cfg['slug'] !== $args->slug ) {
				return $result;
			}
			$r = $this->release();
			return (object) array(
				'name'          => $this->cfg['name'],
				'slug'          => $this->cfg['slug'],
				'version'       => ! empty( $r['version'] ) ? $r['version'] : $this->cfg['version'],
				'author'        => '<a href="https://www.graph-in.fr">Graph’in</a>',
				'homepage'      => 'https://github.com/' . $this->cfg['repo'],
				'requires'      => $this->cfg['requires_wp'],
				'requires_php'  => $this->cfg['requires_php'],
				'tested'        => get_bloginfo( 'version' ),
				'last_updated'  => ! empty( $r['published'] ) ? $r['published'] : '',
				'download_link' => ! empty( $r['package'] ) ? $r['package'] : '',
				'sections'      => array(
					'description' => $this->cfg['description'],
					'changelog'   => ! empty( $r['notes'] ) ? nl2br( esc_html( $r['notes'] ) ) : 'Voir les releases sur GitHub.',
				),
			);
		}

		/** Installation automatique : activée par défaut, 24 h après la publication, coupable par constante ou filtre. */
		public function auto( $update, $item ) {
			$slug = isset( $item->slug ) ? $item->slug : '';
			if ( $slug !== $this->cfg['slug'] ) {
				return $update;
			}
			if ( defined( 'GRAPHIN_AUTOUPDATE' ) && ! GRAPHIN_AUTOUPDATE ) {
				return false;
			}
			if ( ! apply_filters( 'graphin_updater_auto', true, $slug ) ) {
				return false;
			}
			$r = $this->release();
			return ! empty( $r['published'] ) && self::is_mature( $r['published'], time() );
		}

		/** Refuse un zip dont l'empreinte ne correspond pas au fichier .sha256 de la release. */
		public function verify_download( $reply, $package, $upgrader, $hook_extra = array() ) {
			$r = $this->release();
			if ( empty( $r['package'] ) || $package !== $r['package'] ) {
				return $reply;
			}
			if ( ! function_exists( 'download_url' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}
			$sha = wp_safe_remote_get( $package . '.sha256', array( 'timeout' => 10 ) );
			$expected = is_wp_error( $sha ) || 200 !== (int) wp_remote_retrieve_response_code( $sha )
				? '' : self::parse_sha( wp_remote_retrieve_body( $sha ) );
			if ( '' === $expected ) {
				return new WP_Error( 'graphin_no_sha', 'Mise à jour refusée : empreinte SHA-256 introuvable pour ' . $this->cfg['slug'] . '.' );
			}
			$tmp = download_url( $package, 300 );
			if ( is_wp_error( $tmp ) ) {
				return $tmp;
			}
			if ( ! hash_equals( $expected, (string) hash_file( 'sha256', $tmp ) ) ) {
				@unlink( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				return new WP_Error( 'graphin_bad_sha', 'Mise à jour refusée : l’empreinte du fichier téléchargé ne correspond pas (' . $this->cfg['slug'] . ').' );
			}
			return $tmp;
		}

		/** Une archive GitHub peut contenir un dossier « depot-sha » : on le renomme au nom du plugin. */
		public function fix_folder( $source, $remote_source, $upgrader, $hook_extra = array() ) {
			global $wp_filesystem;
			$is_ours = ( isset( $hook_extra['plugin'] ) && $this->cfg['basename'] === $hook_extra['plugin'] );
			if ( ! $is_ours || ! $wp_filesystem ) {
				return $source;
			}
			$wanted = trailingslashit( $remote_source ) . $this->cfg['slug'] . '/';
			if ( untrailingslashit( $source ) === untrailingslashit( $wanted ) ) {
				return $source;
			}
			return $wp_filesystem->move( $source, $wanted, true ) ? $wanted : $source;
		}
	}
}
