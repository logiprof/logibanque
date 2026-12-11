<?php
/**
 * Mises à jour automatiques depuis GitHub : https://github.com/logiprof/LogiBanque
 *
 * WordPress lit l'en-tête « Update URI » de l'extension et demande au filtre
 * update_plugins_github.com si une version plus récente existe. La dernière
 * « release » GitHub (avec logibanque.zip) ou, à défaut, la dernière étiquette
 * vX.Y.Z, ou à défaut la version écrite dans logibanque.php sur la branche main,
 * fournit le numéro de version et l'archive à installer.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LB_Updater {

	const REPO  = 'logiprof/LogiBanque';
	const CACHE  = 'logibanque_github_release';
	const BRANCH = 'main';

	public static function init() {
		add_filter( 'update_plugins_github.com', array( __CLASS__, 'check' ), 10, 4 );
		add_filter( 'plugins_api', array( __CLASS__, 'details' ), 20, 3 );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'flush' ), 10, 0 );
		add_filter( 'plugin_row_meta', array( __CLASS__, 'row_meta' ), 10, 2 );
		add_filter( 'upgrader_source_selection', array( __CLASS__, 'fix_folder' ), 10, 4 );
	}

	private static function get( $path ) {
		$res = wp_remote_get(
			'https://api.github.com/repos/' . self::REPO . $path,
			array(
				'timeout' => 10,
				'headers' => array(
					'Accept'     => 'application/vnd.github+json',
					'User-Agent' => 'LogiBanque/' . LB_VERSION . '; ' . home_url(),
				),
			)
		);
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			return null;
		}
		return json_decode( wp_remote_retrieve_body( $res ), true );
	}

	/**
	 * Dernière version publiée sur GitHub, gardée 6 heures.
	 * 1. Une « release » avec le fichier logibanque.zip ;
	 * 2. l'étiquette vX.Y.Z la plus récente, installée depuis l'archive GitHub ;
	 * 3. la version de logibanque.php sur la branche main.
	 * La plus récente des trois l'emporte.
	 */
	public static function release( $force = false ) {
		$r = $force ? false : get_site_transient( self::CACHE );
		if ( false !== $r ) {
			return $r ? $r : null;
		}
		$r = array();
		$d = self::get( '/releases/latest' );
		if ( is_array( $d ) && ! empty( $d['tag_name'] ) ) {
			foreach ( (array) ( $d['assets'] ?? array() ) as $a ) {
				if ( 'logibanque.zip' === ( $a['name'] ?? '' ) ) {
					$r = array(
						'version' => ltrim( (string) $d['tag_name'], 'vV' ),
						'package' => (string) $a['browser_download_url'],
						'url'     => (string) ( $d['html_url'] ?? 'https://github.com/' . self::REPO ),
						'notes'   => (string) ( $d['body'] ?? '' ),
						'date'    => (string) ( $d['published_at'] ?? '' ),
					);
				}
			}
		}
		$tags = self::get( '/tags?per_page=100' );
		if ( is_array( $tags ) ) {
			$best = '';
			foreach ( $tags as $t ) {
				$v = ltrim( (string) ( $t['name'] ?? '' ), 'vV' );
				if ( preg_match( '/^\d+\.\d+(\.\d+)?$/', $v ) && ( '' === $best || version_compare( $v, ltrim( $best, 'vV' ), '>' ) ) ) {
					$best = (string) $t['name'];
				}
			}
			if ( $best && ( ! $r || version_compare( ltrim( $best, 'vV' ), $r['version'], '>' ) ) ) {
				$r = array(
					'version' => ltrim( $best, 'vV' ),
					'package' => 'https://github.com/' . self::REPO . '/archive/refs/tags/' . rawurlencode( $best ) . '.zip',
					'url'     => 'https://github.com/' . self::REPO . '/tree/' . rawurlencode( $best ),
					'notes'   => '',
					'date'    => '',
				);
			}
		}
		// 3. Sinon (ou si elle est plus récente) : la version écrite dans logibanque.php sur la branche main.
		$f = self::get( '/contents/logibanque.php?ref=' . self::BRANCH );
		if ( is_array( $f ) && ! empty( $f['content'] ) ) {
			$php = base64_decode( str_replace( array( "\n", "\r" ), '', (string) $f['content'] ) );
			if ( preg_match( '/^[ \t\/*#@]*Version:\s*([0-9][0-9.]*)/mi', (string) $php, $m ) && ( ! $r || version_compare( $m[1], $r['version'], '>' ) ) ) {
				$r = array(
					'version' => $m[1],
					'package' => 'https://github.com/' . self::REPO . '/archive/refs/heads/' . self::BRANCH . '.zip',
					'url'     => 'https://github.com/' . self::REPO . '/commits/' . self::BRANCH,
					'notes'   => '',
					'date'    => '',
				);
			}
		}
		// En cas d'échec, on réessaie dans 1 heure seulement.
		set_site_transient( self::CACHE, $r ? $r : '', $r ? 6 * HOUR_IN_SECONDS : HOUR_IN_SECONDS );
		return $r ? $r : null;
	}

	/** L'archive GitHub se décompresse dans « LogiBanque-main » : on la renomme « logibanque ». */
	public static function fix_folder( $source, $remote_source, $upgrader, $hook_extra = array() ) {
		global $wp_filesystem;
		if ( ( $hook_extra['plugin'] ?? '' ) !== plugin_basename( LB_FILE ) || ! $wp_filesystem ) {
			return $source;
		}
		$want = trailingslashit( $remote_source ) . 'logibanque/';
		if ( untrailingslashit( $source ) === untrailingslashit( $want ) ) {
			return $source;
		}
		if ( ! $wp_filesystem->exists( trailingslashit( $source ) . 'logibanque.php' ) ) {
			return new WP_Error( 'logibanque_zip', 'Archive LogiBanque invalide : logibanque.php introuvable.' );
		}
		return $wp_filesystem->move( $source, $want, true ) ? $want : new WP_Error( 'logibanque_move', 'Impossible de renommer le dossier de mise à jour.' );
	}

	public static function check( $update, $plugin_data, $plugin_file, $locales ) {
		if ( plugin_basename( LB_FILE ) !== $plugin_file ) {
			return $update;
		}
		$r = self::release();
		if ( ! $r || version_compare( $r['version'], LB_VERSION, '<=' ) ) {
			return $update;
		}
		return array(
			'id'           => 'https://github.com/' . self::REPO,
			'slug'         => 'logibanque',
			'version'      => $r['version'],
			'url'          => $r['url'],
			'package'      => $r['package'],
			'requires'     => '6.5',
			'requires_php' => '8.1',
			'icons'        => array( 'svg' => LB_URL . 'assets/icone.svg' ),
		);
	}

	/** Fenêtre « Afficher les détails » de la page Extensions. */
	public static function details( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || 'logibanque' !== ( $args->slug ?? '' ) ) {
			return $result;
		}
		$r = self::release();
		return (object) array(
			'name'          => 'LogiBanque',
			'slug'          => 'logibanque',
			'version'       => $r ? $r['version'] : LB_VERSION,
			'author'        => 'LogiProf',
			'homepage'      => 'https://github.com/' . self::REPO,
			'requires'      => '6.5',
			'requires_php'  => '8.1',
			'last_updated'  => $r ? $r['date'] : '',
			'download_link' => $r ? $r['package'] : '',
			'sections'      => array(
				'description' => 'Banque de questions commune à tous les jeux de LogiProf : classement des questions Sensei et questions propres, domaines, charges, mots-clés et statistiques communes.',
				'changelog'   => $r && $r['notes'] ? wpautop( esc_html( $r['notes'] ) ) : 'Voir les versions sur GitHub.',
			),
		);
	}

	public static function flush() {
		delete_site_transient( self::CACHE );
	}

	public static function row_meta( $links, $file ) {
		if ( plugin_basename( LB_FILE ) === $file ) {
			$links[] = '<a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=lb_check_update' ), 'lb_check_update' ) ) . '">Rechercher une mise à jour</a>';
		}
		return $links;
	}
}

add_action(
	'admin_post_lb_check_update',
	function () {
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( 'Accès refusé.' );
		}
		check_admin_referer( 'lb_check_update' );
		LB_Updater::release( true );
		delete_site_transient( 'update_plugins' );
		wp_update_plugins();
		wp_safe_redirect( admin_url( 'plugins.php' ) );
		exit;
	}
);
