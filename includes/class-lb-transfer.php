<?php
/**
 * Sauvegarde complète de LogiQ et reprise sur un autre site (même sans Sensei).
 *
 * Export : un fichier .zip avec
 * - manifest.json (format, version, site d'origine, date, nombres, listes d'exclusion appliquées) ;
 * - modules, questions, motscles, stats, contenus (fr, de, it) en JSON, une ligne par enregistrement ;
 * - propres.jsonl : les questions propres (article lb_question et ses métadonnées), pour les modifier ensuite ;
 * - images/… : les images des questions (fichiers de la médiathèque), si demandé.
 *
 * Import : en plusieurs étapes (page ouverte, barre d'avancement) pour ne pas dépasser le temps
 * permis par l'hébergement : tables, images ajoutées à la médiathèque, adresses des images
 * remplacées, questions propres recréées. Les traductions et leur état (à relire, relue) sont gardés.
 *
 * Le fichier contient tout le matériel de cours : à garder privé.
 *
 * @package LogiBanque
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LB_Transfer {

	const FORMAT = 'logiq-sauvegarde';
	const JOB    = 'lb_import_job';
	const REPORT = 'lb_import_report';
	const TABLES = array( 'modules', 'questions', 'motscles', 'stats', 'contenus' );
	const IMG    = array( 'jpg', 'jpeg', 'jpe', 'png', 'gif', 'webp', 'avif' );

	/** Pendant un import : les crochets de l'éditeur ne refont pas la copie des questions propres. */
	public static $importing = false;

	public static function init() {
		add_action( 'admin_post_lb_export_full', array( __CLASS__, 'do_export' ) );
		add_action( 'admin_post_lb_import_full', array( __CLASS__, 'do_import_start' ) );
		add_action( 'admin_post_lb_import_cancel', array( __CLASS__, 'do_import_cancel' ) );
		add_action( 'wp_ajax_lb_import_step', array( __CLASS__, 'ajax_step' ) );
		add_action( 'admin_post_lb_bundle', array( __CLASS__, 'do_bundle' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_bundle' ), 5 );
		add_action( 'admin_notices', array( __CLASS__, 'bundle_notice' ) );
	}

	/* ---------- Dossiers de travail ---------- */

	private static function base_dir() {
		$u = wp_upload_dir( null, false );
		return trailingslashit( $u['basedir'] ) . 'logiq-tmp';
	}

	/** Dossier où déposer un gros fichier par FTP. */
	public static function drop_dir() {
		$u = wp_upload_dir( null, false );
		return trailingslashit( $u['basedir'] ) . 'logiq-import';
	}

	/** Nouveau dossier de travail au nom imprévisible, fermé au web (les dossiers oubliés de plus d'un jour sont effacés). */
	private static function work_dir() {
		$base = self::base_dir();
		$job  = get_option( self::JOB );
		foreach ( (array) glob( $base . '/*', GLOB_ONLYDIR ) as $old ) {
			if ( $old && filemtime( $old ) < time() - DAY_IN_SECONDS && ( ! $job || wp_normalize_path( $old ) !== wp_normalize_path( $job['dir'] ) ) ) {
				self::rrmdir( $old );
			}
		}
		wp_mkdir_p( $base );
		self::protect( $base );
		$dir = $base . '/' . wp_generate_password( 32, false, false );
		wp_mkdir_p( $dir );
		self::protect( $dir );
		return $dir;
	}

	private static function protect( $dir ) {
		if ( ! file_exists( $dir . '/index.php' ) ) {
			file_put_contents( $dir . '/index.php', "<?php\n// Silence.\n" ); // phpcs:ignore
		}
		if ( ! file_exists( $dir . '/.htaccess' ) ) {
			file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore
		}
	}

	private static function rrmdir( $dir ) {
		if ( ! $dir || ! is_dir( $dir ) || 0 !== strpos( wp_normalize_path( $dir ), wp_normalize_path( self::base_dir() ) . '/' ) ) {
			return;
		}
		$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $it as $f ) {
			$f->isDir() ? @rmdir( $f->getPathname() ) : @unlink( $f->getPathname() ); // phpcs:ignore
		}
		@rmdir( $dir ); // phpcs:ignore
	}

	/* ---------- Export ---------- */

	public static function do_export() {
		LB_Admin::check( 'lb_export_full' );
		if ( ! class_exists( 'ZipArchive' ) ) {
			LB_Admin::back( 'lb-import', 'Export impossible : l’extension PHP « zip » manque sur ce serveur (demandez-la à l’hébergeur).' );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 600 ); // phpcs:ignore
		}
		$with_img = ! empty( $_GET['images'] ); // phpcs:ignore WordPress.Security.NonceVerification
		$dir      = self::work_dir();
		$file     = $dir . '/export.zip';
		$zip      = new ZipArchive();
		if ( true !== $zip->open( $file, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			self::rrmdir( $dir );
			LB_Admin::back( 'lb-import', 'Export impossible : le fichier n’a pas pu être créé dans le dossier des téléversements.' );
		}
		$counts = array();
		$urls   = array();
		foreach ( self::TABLES as $t ) {
			$counts[ $t ] = self::dump_table( $t, $dir . "/$t.jsonl", $urls, $with_img );
			$zip->addFile( $dir . "/$t.jsonl", "$t.jsonl" );
		}
		$counts['propres'] = self::dump_own( $dir . '/propres.jsonl' );
		$zip->addFile( $dir . '/propres.jsonl', 'propres.jsonl' );

		$images = array();
		if ( $with_img ) {
			foreach ( array_keys( $urls ) as $url ) {
				$rel = self::upload_rel( $url );
				if ( $rel && ! isset( $images[ $url ] ) ) {
					$path = trailingslashit( wp_upload_dir( null, false )['basedir'] ) . $rel;
					if ( is_file( $path ) && self::is_img( $path ) ) {
						$zip->addFile( $path, 'images/' . $rel );
						$images[ $url ] = $rel;
					}
				}
			}
		}
		$counts['images'] = count( $images );
		$manifest = array(
			'format'     => self::FORMAT,
			'version'    => 1,
			'logiq'      => LB_VERSION,
			'db'         => LB_DB::DB_VERSION,
			'site'       => home_url(),
			'date'       => gmdate( 'c' ),
			'nombres'    => $counts,
			'listes'     => (array) get_option( LB_Sync::LISTS, array() ),
			'images'     => $images,
		);
		$zip->addFromString( 'manifest.json', wp_json_encode( $manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ) );
		$zip->close();

		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="logiq-sauvegarde-' . wp_date( 'Y-m-d' ) . ( $with_img ? '' : '-sans-images' ) . '.zip"' );
		header( 'Content-Length: ' . filesize( $file ) );
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		readfile( $file ); // phpcs:ignore
		self::rrmdir( $dir );
		exit;
	}

	/**
	 * Une table en JSON, une ligne par enregistrement, lue par paquets.
	 *
	 * @param array $urls     Reçoit les adresses des images (contenus).
	 * @param bool  $with_img Chercher les images.
	 */
	private static function dump_table( $t, $path, &$urls, $with_img ) {
		global $wpdb;
		$table = LB_DB::t( $t );
		$fh    = fopen( $path, 'w' ); // phpcs:ignore
		$n     = 0;
		$step  = 500;
		for ( $off = 0; ; $off += $step ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table LIMIT %d OFFSET %d", $step, $off ), ARRAY_A ); // phpcs:ignore
			if ( ! $rows ) {
				break;
			}
			foreach ( $rows as $r ) {
				if ( 'contenus' === $t && $with_img ) {
					foreach ( self::find_urls( $r ) as $u ) {
						$urls[ $u ] = 1;
					}
				}
				fwrite( $fh, wp_json_encode( $r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "\n" ); // phpcs:ignore
				++$n;
			}
			if ( count( $rows ) < $step ) {
				break;
			}
		}
		fclose( $fh ); // phpcs:ignore
		return $n;
	}

	/** Questions propres : article et métadonnées (sans les métadonnées internes de WordPress). */
	private static function dump_own( $path ) {
		global $wpdb;
		$fh  = fopen( $path, 'w' ); // phpcs:ignore
		$n   = 0;
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status IN ('publish','draft','pending','private')", LB_Content::CPT ) ); // phpcs:ignore
		foreach ( (array) $ids as $id ) {
			$p    = get_post( $id );
			$meta = array();
			foreach ( (array) get_post_meta( $id ) as $k => $vals ) {
				if ( 0 === strpos( $k, '_edit_' ) || '_wp_old_slug' === $k ) {
					continue;
				}
				$meta[ $k ] = maybe_unserialize( $vals[0] );
			}
			$media = (int) ( $meta['_question_media'] ?? 0 );
			$row   = array(
				'ID'           => (int) $p->ID,
				'post_title'   => $p->post_title,
				'post_content' => $p->post_content,
				'post_status'  => $p->post_status,
				'post_date'    => $p->post_date,
				'meta'         => $meta,
				'media_url'    => ( $media && wp_attachment_is_image( $media ) ) ? (string) wp_get_attachment_image_url( $media, 'large' ) : '',
			);
			fwrite( $fh, wp_json_encode( $row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "\n" ); // phpcs:ignore
			++$n;
		}
		fclose( $fh ); // phpcs:ignore
		return $n;
	}

	/** Adresses d'images du site dans une ligne de contenu (champ image et balises img). */
	private static function find_urls( $r ) {
		$out = array();
		if ( ! empty( $r['image'] ) ) {
			$out[] = (string) $r['image'];
		}
		foreach ( array( 'contenu', 'explication' ) as $f ) {
			if ( ! empty( $r[ $f ] ) && false !== stripos( $r[ $f ], '<img' ) && preg_match_all( '/<img[^>]+src=["\']([^"\']+)["\']/i', $r[ $f ], $m ) ) {
				foreach ( $m[1] as $u ) {
					$out[] = html_entity_decode( $u, ENT_QUOTES, 'UTF-8' );
				}
				if ( preg_match_all( '/srcset=["\']([^"\']+)["\']/i', $r[ $f ], $s ) ) {
					foreach ( $s[1] as $set ) {
						foreach ( explode( ',', $set ) as $part ) {
							$u = strtok( trim( $part ), ' ' );
							if ( $u ) {
								$out[] = html_entity_decode( $u, ENT_QUOTES, 'UTF-8' );
							}
						}
					}
				}
			}
		}
		return array_values( array_filter( $out, array( __CLASS__, 'upload_rel' ) ) );
	}

	/** Chemin relatif dans le dossier des téléversements de ce site, ou '' si l'adresse n'y mène pas. */
	public static function upload_rel( $url ) {
		$base = wp_upload_dir( null, false )['baseurl'];
		$path = wp_parse_url( $url, PHP_URL_PATH );
		$bp   = wp_parse_url( $base, PHP_URL_PATH );
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! $path || ! $bp || ( $host && wp_parse_url( $base, PHP_URL_HOST ) !== $host ) ) {
			return '';
		}
		$bp = trailingslashit( $bp );
		if ( 0 !== strpos( $path, $bp ) ) {
			return '';
		}
		$rel = rawurldecode( substr( $path, strlen( $bp ) ) );
		return self::safe_rel( $rel ) ? $rel : '';
	}

	/** Chemin relatif sans « .. », sans racine, avec une extension d'image permise. */
	private static function safe_rel( $rel ) {
		$rel = (string) $rel;
		if ( '' === $rel || '/' === $rel[0] || '\\' === $rel[0] || false !== strpos( $rel, '..' ) || false !== strpos( $rel, "\0" ) || preg_match( '/^[a-z]:/i', $rel ) ) {
			return false;
		}
		return in_array( strtolower( pathinfo( $rel, PATHINFO_EXTENSION ) ), self::IMG, true );
	}

	private static function is_img( $path ) {
		$c = wp_check_filetype( $path );
		return $c['ext'] && in_array( strtolower( $c['ext'] ), self::IMG, true );
	}

	/* ---------- Import : préparation ---------- */

	public static function do_import_start() {
		LB_Admin::check( 'lb_import_full' );
		if ( get_option( self::JOB ) ) {
			LB_Admin::back( 'lb-import', 'Un import est déjà en cours : terminez-le ou annulez-le.' );
		}
		if ( ! class_exists( 'ZipArchive' ) ) {
			LB_Admin::back( 'lb-import', 'Import impossible : l’extension PHP « zip » manque sur ce serveur (demandez-la à l’hébergeur).' );
		}
		$vider = ! empty( $_POST['vider'] ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( $vider && empty( $_POST['vider_ok'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			LB_Admin::back( 'lb-import', 'Pour vider la banque avant l’import, cochez aussi la case de confirmation.' );
		}
		// Fichier envoyé, ou fichier déposé par FTP dans uploads/logiq-import/.
		$src   = '';
		$depot = sanitize_file_name( wp_unslash( $_POST['depot'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! empty( $_FILES['zip']['tmp_name'] ) && is_uploaded_file( $_FILES['zip']['tmp_name'] ) ) { // phpcs:ignore
			$src = $_FILES['zip']['tmp_name']; // phpcs:ignore
		} elseif ( $depot && '.zip' === strtolower( substr( $depot, -4 ) ) && is_file( self::drop_dir() . '/' . $depot ) ) {
			$src = self::drop_dir() . '/' . $depot;
		} elseif ( ! empty( $_FILES['zip']['error'] ) && UPLOAD_ERR_NO_FILE !== (int) $_FILES['zip']['error'] ) { // phpcs:ignore
			LB_Admin::back( 'lb-import', 'Le fichier n’a pas pu être envoyé (taille maximale : ' . size_format( wp_max_upload_size() ) . '). Déposez-le par FTP dans wp-content/uploads/logiq-import/ puis choisissez-le dans la liste.' );
		}
		if ( ! $src ) {
			LB_Admin::back( 'lb-import', 'Choisissez un fichier de sauvegarde LogiQ (.zip).' );
		}
		$r = self::start_job( $src, $vider );
		if ( is_wp_error( $r ) ) {
			LB_Admin::back( 'lb-import', $r->get_error_message() );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=lb-import#lb-import-full' ) );
		exit;
	}

	/**
	 * Prépare un import (extraction contrôlée, travail en attente) ; les étapes se font ensuite par la page ouverte.
	 *
	 * @param string $src   Fichier zip.
	 * @param bool   $vider Vider la banque avant.
	 * @param array  $extra Données gardées dans le travail (ex. clé de la banque incluse).
	 * @return true|WP_Error
	 */
	public static function start_job( $src, $vider, $extra = array() ) {
		if ( get_option( self::JOB ) ) {
			return new WP_Error( 'en_cours', 'Un import est déjà en cours : terminez-le ou annulez-le.' );
		}
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'zip', 'Import impossible : l’extension PHP « zip » manque sur ce serveur (demandez-la à l’hébergeur).' );
		}
		$dir = self::work_dir();
		$m   = self::extract( $src, $dir );
		if ( is_wp_error( $m ) ) {
			self::rrmdir( $dir );
			return $m;
		}
		$imgs = array();
		foreach ( (array) ( $m['images'] ?? array() ) as $url => $rel ) {
			if ( is_string( $url ) && self::safe_rel( $rel ) && is_file( "$dir/images/$rel" ) ) {
				$imgs[] = array( (string) $url, (string) $rel );
			}
		}
		$job = array_merge(
			array(
				'dir'     => $dir,
				'vider'   => (bool) $vider,
				'site'    => esc_url_raw( (string) ( $m['site'] ?? '' ) ),
				'date'    => (string) ( $m['date'] ?? '' ),
				'nombres' => (array) ( $m['nombres'] ?? array() ),
				'listes'  => (array) ( $m['listes'] ?? array() ),
				'images'  => $imgs,
				'etape'   => 'tables',
				'table'   => 0,
				'ligne'   => 0,
				'img'     => 0,
				'map'     => array(), // ancienne adresse => array( nouvelle adresse, id de la pièce jointe )
				'faits'   => array(),
				'notes'   => array(),
				'debut'   => current_time( 'mysql' ),
			),
			$extra
		);
		update_option( self::JOB, $job, false );
		delete_option( self::REPORT );
		return true;
	}

	/* ---------- Banque incluse dans l'extension (LogiQ autonome) ---------- */

	/**
	 * Sauvegarde rangée dans le dossier banque/ de l'extension (édition autonome), ou ''.
	 * Le fichier porte un nom aléatoire et le dossier a un .htaccess et un index.php : il ne se télécharge pas par son adresse.
	 */
	public static function bundle_file() {
		$files = glob( LB_DIR . 'banque/*.zip' );
		return $files ? (string) $files[0] : '';
	}

	/** Clé de la banque incluse : change avec le fichier. */
	public static function bundle_key( $file = null ) {
		$file = $file ? $file : self::bundle_file();
		return $file ? basename( $file ) . '-' . filesize( $file ) : '';
	}

	/** Manifeste de la banque incluse (date, nombres), ou array(). */
	public static function bundle_manifest() {
		$file = self::bundle_file();
		if ( ! $file || ! class_exists( 'ZipArchive' ) ) {
			return array();
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $file ) ) {
			return array();
		}
		$m = json_decode( (string) $zip->getFromName( 'manifest.json' ), true );
		$zip->close();
		return is_array( $m ) ? $m : array();
	}

	/**
	 * Première ouverture de l'administration avec la banque incluse : si la banque de ce site est vide,
	 * l'import de la banque incluse est préparé tout seul (il se fait page Importer / exporter ouverte).
	 */
	public static function maybe_bundle() {
		$key = self::bundle_key();
		if ( ! $key || ! lb_can_manage() || get_option( self::JOB ) || get_option( 'lb_bundle_done' ) === $key ) {
			return;
		}
		global $wpdb;
		$n = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . LB_DB::t( 'questions' ) ); // phpcs:ignore
		if ( $n > 0 ) {
			return; // banque déjà remplie : import seulement sur demande (bouton)
		}
		$r = self::start_job( self::bundle_file(), false, array( 'bundle' => $key ) );
		if ( is_wp_error( $r ) ) {
			update_option( 'lb_bundle_error', $r->get_error_message(), false );
		}
	}

	public static function do_bundle() {
		LB_Admin::check( 'lb_bundle' );
		$file = self::bundle_file();
		if ( ! $file ) {
			LB_Admin::back( 'lb-import', 'Cette extension ne contient pas de banque.' );
		}
		if ( ! empty( $_POST['ignorer'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			update_option( 'lb_bundle_done', self::bundle_key(), false );
			LB_Admin::back( 'lb-import', 'La banque incluse ne sera pas importée.' );
		}
		$vider = ! empty( $_POST['vider'] ); // phpcs:ignore WordPress.Security.NonceVerification
		$r     = self::start_job( $file, $vider, array( 'bundle' => self::bundle_key() ) );
		if ( is_wp_error( $r ) ) {
			LB_Admin::back( 'lb-import', $r->get_error_message() );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=lb-import#lb-import-full' ) );
		exit;
	}

	/** Avis dans l'administration pendant l'import de la banque incluse. */
	public static function bundle_notice() {
		$job = get_option( self::JOB );
		if ( ! $job || empty( $job['bundle'] ) || ! lb_can_manage() || 'lb-import' === ( $_GET['page'] ?? '' ) ) { // phpcs:ignore
			return;
		}
		echo '<div class="notice notice-info"><p><b>LogiQ installe sa banque de questions.</b> Ouvrez <a href="' . esc_url( admin_url( 'admin.php?page=lb-import#lb-import-full' ) ) . '">LogiQ › Importer / exporter</a> et laissez la page ouverte jusqu’à la fin (une à deux minutes).</p></div>';
	}

	/** Encadré « Banque incluse » de la page Importer / exporter. */
	public static function bundle_box() {
		$file = self::bundle_file();
		if ( ! $file ) {
			return;
		}
		$m    = self::bundle_manifest();
		$n    = (array) ( $m['nombres'] ?? array() );
		$done = get_option( 'lb_bundle_done' ) === self::bundle_key();
		$post = esc_url( admin_url( 'admin-post.php' ) );
		echo '<div class="lb-box" id="lb-bundle"><h2>Banque incluse dans l’extension</h2>';
		echo '<p>Cette édition de LogiQ contient sa banque de questions (sauvegarde' . ( ! empty( $m['date'] ) ? ' du ' . esc_html( wp_date( 'd.m.Y', strtotime( $m['date'] ) ) ) : '' ) . ( ! empty( $m['site'] ) ? ' de ' . esc_html( $m['site'] ) : '' ) . ' : ' . number_format_i18n( (int) ( $n['questions'] ?? 0 ) ) . ' questions, ' . number_format_i18n( (int) ( $n['contenus'] ?? 0 ) ) . ' textes en français, allemand et italien, ' . (int) ( $n['modules'] ?? 0 ) . ' modules, ' . (int) ( $n['images'] ?? 0 ) . ' images). Elle fonctionne sans Sensei.</p>';
		$err = (string) get_option( 'lb_bundle_error', '' );
		if ( $err ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $err ) . '</p></div>';
		}
		echo '<p>' . ( $done ? '<b>Déjà importée sur ce site.</b> Vous pouvez la reprendre : les questions qui ont le même numéro sont remplacées.' : 'Pas encore importée sur ce site.' ) . '</p>';
		echo '<form method="post" action="' . $post . '">' . wp_nonce_field( 'lb_bundle', '_wpnonce', true, false ) . '<input type="hidden" name="action" value="lb_bundle">'; // phpcs:ignore
		echo '<p><label><input type="checkbox" name="vider" value="1"> Vider d’abord la banque de ce site</label></p>';
		echo '<p><button class="button button-primary">Importer la banque incluse</button>' . ( $done ? '' : ' <button class="button-link" name="ignorer" value="1">Ne pas l’importer</button>' ) . '</p></form></div>';
	}

	/**
	 * Contrôle et extraction du zip : seulement les fichiers attendus et des images.
	 *
	 * @return array|WP_Error Manifeste.
	 */
	private static function extract( $src, $dir ) {
		$zip = new ZipArchive();
		if ( true !== $zip->open( $src ) ) {
			return new WP_Error( 'zip', 'Ce fichier n’est pas un zip lisible.' );
		}
		$m = json_decode( (string) $zip->getFromName( 'manifest.json' ), true );
		if ( ! is_array( $m ) || self::FORMAT !== ( $m['format'] ?? '' ) ) {
			$zip->close();
			return new WP_Error( 'format', 'Ce fichier n’est pas une sauvegarde LogiQ (manifest.json manquant ou différent).' );
		}
		if ( (int) ( $m['version'] ?? 0 ) > 1 ) {
			$zip->close();
			return new WP_Error( 'version', 'Cette sauvegarde vient d’une version plus récente de LogiQ : mettez d’abord LogiQ à jour sur ce site.' );
		}
		$names = array_merge( array_map( function ( $t ) { return "$t.jsonl"; }, self::TABLES ), array( 'propres.jsonl' ) );
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$name = (string) $zip->getNameIndex( $i );
			if ( '/' === substr( $name, -1 ) ) {
				continue;
			}
			if ( in_array( $name, $names, true ) ) {
				$target = "$dir/$name";
			} elseif ( 0 === strpos( $name, 'images/' ) && self::safe_rel( substr( $name, 7 ) ) ) {
				$target = "$dir/$name";
				wp_mkdir_p( dirname( $target ) );
			} else {
				continue; // fichier inattendu : ignoré
			}
			$in  = $zip->getStream( $name );
			$out = fopen( $target, 'w' ); // phpcs:ignore
			if ( ! $in || ! $out ) {
				$zip->close();
				return new WP_Error( 'ecriture', 'Impossible d’écrire dans le dossier des téléversements du site.' );
			}
			stream_copy_to_stream( $in, $out );
			fclose( $in ); // phpcs:ignore
			fclose( $out ); // phpcs:ignore
		}
		$zip->close();
		if ( ! is_file( "$dir/questions.jsonl" ) || ! is_file( "$dir/contenus.jsonl" ) ) {
			return new WP_Error( 'incomplet', 'Sauvegarde incomplète : questions ou contenus manquants.' );
		}
		return $m;
	}

	public static function do_import_cancel() {
		LB_Admin::check( 'lb_import_cancel' );
		$job = get_option( self::JOB );
		if ( $job ) {
			self::rrmdir( $job['dir'] ?? '' );
			delete_option( self::JOB );
		}
		LB_Admin::back( 'lb-import', 'Import annulé. Ce qui avait déjà été importé reste dans la banque.' );
	}

	/* ---------- Import : étapes ---------- */

	public static function ajax_step() {
		if ( ! lb_can_manage() || ! check_ajax_referer( 'lb_import_step', '_wpnonce', false ) ) {
			wp_send_json_error( array( 'message' => 'Accès refusé.' ), 403 );
		}
		$job = get_option( self::JOB );
		if ( ! $job ) {
			wp_send_json_success( array( 'fini' => true, 'html' => self::report_html() ) );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 ); // phpcs:ignore
		}
		$job = self::step( $job, microtime( true ) + 15 );
		if ( 'fini' === $job['etape'] ) {
			wp_send_json_success( array( 'fini' => true, 'html' => self::report_html() ) );
		}
		update_option( self::JOB, $job, false );
		wp_send_json_success( array( 'fini' => false, 'texte' => self::progress_text( $job ) ) );
	}

	/** Avance l'import jusqu'à l'heure limite ; rend le travail mis à jour. */
	public static function step( $job, $until ) {
		self::$importing = true;
		while ( microtime( true ) < $until && 'fini' !== $job['etape'] ) {
			switch ( $job['etape'] ) {
				case 'tables':
					$job = self::step_tables( $job, $until );
					break;
				case 'images':
					$job = self::step_images( $job, $until );
					break;
				case 'adresses':
					$job = self::step_urls( $job, $until );
					break;
				case 'propres':
					$job = self::step_own( $job );
					break;
				default:
					$job = self::finish( $job );
			}
		}
		self::$importing = false;
		return $job;
	}

	private static function step_tables( $job, $until ) {
		global $wpdb;
		if ( $job['vider'] && empty( $job['vide'] ) ) {
			foreach ( array( 'questions', 'modules', 'motscles', 'stats', 'contenus', 'ecarts' ) as $t ) {
				$wpdb->query( 'DELETE FROM ' . LB_DB::t( $t ) ); // phpcs:ignore
			}
			$job['vide'] = 1;
		}
		$t = self::TABLES[ $job['table'] ] ?? null;
		if ( null === $t ) {
			$job['etape'] = $job['images'] ? 'images' : ( $job['map'] ? 'adresses' : 'propres' );
			return $job;
		}
		$path = $job['dir'] . "/$t.jsonl";
		if ( ! is_file( $path ) ) {
			++$job['table'];
			$job['ligne'] = 0;
			return $job;
		}
		$cols = array_flip( (array) $wpdb->get_col( 'SHOW COLUMNS FROM ' . LB_DB::t( $t ) ) ); // phpcs:ignore
		// Questions supprimées sur ce site : pas remises par la sauvegarde.
		$gone = in_array( $t, array( 'questions', 'contenus', 'motscles', 'ecarts' ), true ) ? array_flip( LB_Store::supprimees() ) : array();
		$fh   = new SplFileObject( $path );
		$fh->seek( $job['ligne'] );
		$batch = array();
		$done  = 0;
		while ( ! $fh->eof() ) {
			$line = trim( (string) $fh->current() );
			$fh->next();
			++$job['ligne'];
			if ( '' === $line ) {
				continue;
			}
			$r = json_decode( $line, true );
			if ( ! is_array( $r ) ) {
				continue;
			}
			if ( $gone && isset( $r['question_id'] ) && isset( $gone[ (int) $r['question_id'] ] ) ) {
				$job['ignorees'] = ( $job['ignorees'] ?? 0 ) + ( 'questions' === $t ? 1 : 0 );
				continue;
			}
			$r = array_intersect_key( self::clean( $t, $r ), $cols );
			if ( $r ) {
				$batch[] = $r;
			}
			if ( count( $batch ) >= 200 ) {
				$done += self::write( $t, $batch );
				$batch = array();
				if ( microtime( true ) >= $until ) {
					break;
				}
			}
		}
		$done += self::write( $t, $batch );
		$job['faits'][ $t ] = ( $job['faits'][ $t ] ?? 0 ) + $done;
		if ( $fh->eof() ) {
			++$job['table'];
			$job['ligne'] = 0;
		}
		return $job;
	}

	/** Valeurs nettoyées : texte des questions passé au filtre HTML de WordPress. */
	private static function clean( $t, $r ) {
		if ( 'contenus' === $t ) {
			$r['langue'] = in_array( $r['langue'] ?? '', array( 'fr', 'de', 'it' ), true ) ? $r['langue'] : 'fr';
			$r['contenu'] = wp_kses_post( (string) ( $r['contenu'] ?? '' ) );
			foreach ( array( 'titre', 'explication', 'theme', 'note' ) as $f ) {
				if ( isset( $r[ $f ] ) ) {
					$r[ $f ] = wp_kses_post( (string) $r[ $f ] );
				}
			}
			foreach ( array( 'bonnes', 'fausses' ) as $f ) {
				$v       = json_decode( (string) ( $r[ $f ] ?? '[]' ), true );
				$r[ $f ] = wp_json_encode( array_values( array_map( 'wp_kses_post', array_map( 'strval', is_array( $v ) ? $v : array() ) ) ), JSON_UNESCAPED_UNICODE );
			}
			$r['image'] = esc_url_raw( (string) ( $r['image'] ?? '' ) );
		}
		if ( isset( $r['question_id'] ) ) {
			$r['question_id'] = (int) $r['question_id'];
		}
		foreach ( $r as $k => $v ) {
			if ( is_array( $v ) || is_object( $v ) ) {
				$r[ $k ] = wp_json_encode( $v, JSON_UNESCAPED_UNICODE );
			} elseif ( null !== $v ) {
				$r[ $k ] = (string) $v;
			}
		}
		return $r;
	}

	/** Écrit un paquet (même numéro : remplacé). */
	private static function write( $t, $rows ) {
		global $wpdb;
		if ( ! $rows ) {
			return 0;
		}
		$table = LB_DB::t( $t );
		$verb  = 'ecarts' === $t ? 'INSERT' : 'REPLACE';
		$byk   = array();
		foreach ( $rows as $r ) {
			$byk[ implode( ',', array_keys( $r ) ) ][] = $r;
		}
		foreach ( $byk as $keys => $group ) {
			$cols = explode( ',', $keys );
			$vals = array();
			foreach ( $group as $r ) {
				$vals[] = $wpdb->prepare( '(' . implode( ',', array_fill( 0, count( $cols ), '%s' ) ) . ')', array_values( $r ) ); // phpcs:ignore
			}
			$wpdb->query( "$verb INTO $table (`" . implode( '`,`', $cols ) . '`) VALUES ' . implode( ',', $vals ) ); // phpcs:ignore
		}
		return count( $rows );
	}

	/** Images ajoutées à la médiathèque de ce site (dossier de l'année et du mois d'origine si possible). */
	private static function step_images( $job, $until ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$n = count( $job['images'] );
		while ( $job['img'] < $n && microtime( true ) < $until ) {
			list( $url, $rel ) = $job['images'][ $job['img'] ];
			++$job['img'];
			$src = $job['dir'] . '/images/' . $rel;
			if ( ! is_file( $src ) ) {
				continue;
			}
			// Déjà reprise lors d'un import précédent : même pièce jointe.
			$had = get_posts( array( 'post_type' => 'attachment', 'post_status' => 'inherit', 'meta_key' => '_lb_import_source', 'meta_value' => $url, 'fields' => 'ids', 'numberposts' => 1 ) ); // phpcs:ignore
			if ( $had && wp_get_attachment_url( $had[0] ) ) {
				$job['map'][ $url ] = array( (string) wp_get_attachment_url( $had[0] ), (int) $had[0] );
				continue;
			}
			$tmp = wp_tempnam( basename( $rel ) );
			copy( $src, $tmp );
			$time = preg_match( '#^(\d{4})/(\d{2})/#', $rel, $mm ) ? $mm[1] . '/' . $mm[2] : null;
			$id   = media_handle_sideload( array( 'name' => basename( $rel ), 'tmp_name' => $tmp ), 0, null, array(), $time );
			if ( is_wp_error( $id ) ) {
				@unlink( $tmp ); // phpcs:ignore
				$job['notes'][] = 'Image non reprise (' . basename( $rel ) . ') : ' . $id->get_error_message();
				continue;
			}
			update_post_meta( $id, '_lb_import_source', $url );
			$job['map'][ $url ] = array( (string) wp_get_attachment_url( $id ), (int) $id );
		}
		if ( $job['img'] >= $n ) {
			$job['faits']['images'] = count( $job['map'] );
			$job['etape']           = $job['map'] ? 'adresses' : 'propres';
			$job['ligne']           = 0;
		}
		return $job;
	}

	/** Adresses des images remplacées dans la copie (sans toucher aux empreintes : les traductions restent à jour). */
	private static function step_urls( $job, $until ) {
		global $wpdb;
		$t    = LB_Store::t();
		$map  = array();
		foreach ( $job['map'] as $old => $new ) {
			$map[ $old ]                                  = $new[0];
			$map[ esc_url( $old ) ]                       = esc_url( $new[0] );
			$map[ str_replace( '/', '\/', $old ) ]        = str_replace( '/', '\/', $new[0] );
		}
		$step = 300;
		while ( microtime( true ) < $until ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT question_id, langue, image, contenu, explication FROM $t WHERE image <> '' OR contenu LIKE %s OR explication LIKE %s ORDER BY question_id, langue LIMIT %d OFFSET %d", '%<img%', '%<img%', $step, $job['ligne'] ), ARRAY_A ); // phpcs:ignore
			foreach ( (array) $rows as $r ) {
				$set = array();
				foreach ( array( 'image', 'contenu', 'explication' ) as $f ) {
					$v = strtr( (string) $r[ $f ], $map );
					if ( $v !== $r[ $f ] ) {
						$set[ $f ] = $v;
					}
				}
				if ( $set ) {
					$wpdb->update( $t, $set, array( 'question_id' => $r['question_id'], 'langue' => $r['langue'] ) );
				}
			}
			$job['ligne'] += count( (array) $rows );
			if ( count( (array) $rows ) < $step ) {
				$job['etape'] = 'propres';
				$job['ligne'] = 0;
				break;
			}
		}
		return $job;
	}

	/** Questions propres recréées avec leur numéro, pour pouvoir les modifier sur ce site. */
	private static function step_own( $job ) {
		global $wpdb;
		$path = $job['dir'] . '/propres.jsonl';
		$made = 0;
		$skip = array();
		remove_action( 'transition_post_status', array( 'LB_Editor', 'status' ), 10 );
		if ( is_file( $path ) ) {
			foreach ( file( $path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) as $line ) {
				$r  = json_decode( $line, true );
				$id = (int) ( $r['ID'] ?? 0 );
				if ( ! $id ) {
					continue;
				}
				$old = get_post( $id );
				if ( $old ) {
					if ( LB_Content::CPT !== $old->post_type ) {
						$skip[] = $id; // numéro déjà pris ici : la question reste jouable (copie), sans pouvoir la modifier
					}
					continue;
				}
				$meta = array();
				foreach ( (array) ( $r['meta'] ?? array() ) as $k => $v ) {
					if ( is_string( $k ) && '' !== $k ) {
						$meta[ $k ] = $v;
					}
				}
				unset( $meta['_question_media'] );
				$mu = (string) ( $r['media_url'] ?? '' );
				if ( $mu && isset( $job['map'][ $mu ] ) ) {
					$meta['_question_media'] = $job['map'][ $mu ][1];
				}
				$new = wp_insert_post(
					wp_slash(
						array(
							'import_id'    => $id,
							'post_type'    => LB_Content::CPT,
							'post_status'  => in_array( $r['post_status'] ?? '', array( 'publish', 'draft', 'pending', 'private' ), true ) ? $r['post_status'] : 'draft',
							'post_title'   => wp_strip_all_tags( (string) ( $r['post_title'] ?? '' ) ),
							'post_content' => wp_kses_post( (string) ( $r['post_content'] ?? '' ) ),
							'post_date'    => (string) ( $r['post_date'] ?? '' ),
							'meta_input'   => $meta,
						)
					),
					true
				);
				if ( is_wp_error( $new ) || (int) $new !== $id ) {
					if ( ! is_wp_error( $new ) ) {
						wp_delete_post( $new, true );
					}
					$skip[] = $id;
					continue;
				}
				++$made;
			}
		}
		add_action( 'transition_post_status', array( 'LB_Editor', 'status' ), 10, 3 );
		$job['faits']['propres'] = $made;
		if ( $skip ) {
			$job['notes'][] = count( $skip ) . ' question(s) propre(s) jouable(s) mais pas modifiable(s) ici (numéro déjà pris sur ce site) : ' . implode( ', ', array_slice( $skip, 0, 30 ) );
		}
		self::reserve_ids();
		$job['etape'] = 'fin';
		return $job;
	}

	/**
	 * Les prochains articles du site ne doivent pas reprendre le numéro d'une question importée
	 * (une nouvelle question propre écraserait sa copie) : un article réservé, invisible, porte le plus grand numéro.
	 */
	private static function reserve_ids() {
		global $wpdb;
		$max  = (int) $wpdb->get_var( 'SELECT MAX(question_id) FROM ' . LB_DB::t( 'questions' ) ); // phpcs:ignore
		$last = (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->posts}" ); // phpcs:ignore
		if ( $max < $last ) {
			return;
		}
		$id = wp_insert_post(
			array(
				'import_id'   => $max + 1,
				'post_type'   => 'lb_reserve',
				'post_status' => 'private',
				'post_title'  => 'LogiQ – numéros réservés aux questions importées (ne pas supprimer)',
			)
		);
		if ( $id && ! is_wp_error( $id ) ) {
			update_option( 'lb_reserve_id', (int) $id, false );
		}
	}

	private static function finish( $job ) {
		global $wpdb;
		if ( $job['listes'] ) {
			update_option( LB_Sync::LISTS, array_merge( (array) get_option( LB_Sync::LISTS, array() ), $job['listes'] ), false );
		}
		// Sauvegarde d'un autre site : la banque suit désormais ce fichier, sans lien avec Sensei (les numéros ne correspondent pas).
		$autre = $job['site'] && untrailingslashit( $job['site'] ) !== untrailingslashit( home_url() );
		if ( $autre ) {
			update_option( LB_Sync::ORIGINE, $job['site'], false );
			if ( 'fichier' !== LB_Sync::source() ) {
				LB_Sync::set_source( 'fichier' );
				$job['notes'][] = 'La banque vient maintenant de cette sauvegarde : source des questions « Sauvegarde importée », sans comparaison avec Sensei.';
			}
		}
		if ( ! empty( $job['ignorees'] ) ) {
			$job['notes'][] = number_format_i18n( (int) $job['ignorees'] ) . ' question(s) de la sauvegarde laissée(s) de côté : elles avaient été supprimées sur ce site (Traductions › « Questions écartées des jeux »).';
		}
		LB_Store::apply_statements(); // sauvegarde d'une version plus ancienne : énoncés des exercices
		if ( ! empty( $job['bundle'] ) ) {
			update_option( 'lb_bundle_done', $job['bundle'], false );
			delete_option( 'lb_bundle_error' );
		}
		update_option( LB_Sync::VERSION, LB_VERSION, false ); // pas de comparaison complète juste après
		LB_API::flush();
		$report = array(
			'date'    => current_time( 'mysql' ),
			'site'    => $job['site'],
			'export'  => $job['date'],
			'vider'   => $job['vider'],
			'faits'   => $job['faits'],
			'notes'   => $job['notes'],
			'total'   => (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . LB_DB::t( 'questions' ) ), // phpcs:ignore
		);
		update_option( self::REPORT, $report, false );
		self::rrmdir( $job['dir'] );
		delete_option( self::JOB );
		$job['etape'] = 'fini';
		do_action( 'logibanque_imported', $report );
		return $job;
	}

	/* ---------- Affichage ---------- */

	public static function progress_text( $job ) {
		$labels = array( 'modules' => 'modules', 'questions' => 'questions', 'motscles' => 'mots-clés', 'stats' => 'statistiques', 'contenus' => 'textes (fr, de, it)' );
		switch ( $job['etape'] ) {
			case 'tables':
				$t = self::TABLES[ $job['table'] ] ?? '';
				$n = (int) ( $job['nombres'][ $t ] ?? 0 );
				return 'Étape 1 sur 4 — ' . ( $labels[ $t ] ?? $t ) . ' : ' . number_format_i18n( (int) $job['ligne'] ) . ( $n ? ' sur ' . number_format_i18n( $n ) : '' );
			case 'images':
				return 'Étape 2 sur 4 — images ajoutées à la médiathèque : ' . (int) $job['img'] . ' sur ' . count( $job['images'] );
			case 'adresses':
				return 'Étape 3 sur 4 — adresses des images : ' . number_format_i18n( (int) $job['ligne'] ) . ' textes vus';
			default:
				return 'Étape 4 sur 4 — questions propres';
		}
	}

	public static function report_html() {
		$r = (array) get_option( self::REPORT, array() );
		if ( empty( $r['date'] ) ) {
			return '';
		}
		$f  = (array) $r['faits'];
		$li = array(
			number_format_i18n( (int) ( $f['questions'] ?? 0 ) ) . ' question(s) et ' . number_format_i18n( (int) ( $f['contenus'] ?? 0 ) ) . ' texte(s) en français, allemand et italien',
			(int) ( $f['modules'] ?? 0 ) . ' module(s), ' . number_format_i18n( (int) ( $f['motscles'] ?? 0 ) ) . ' mot(s)-clé(s), ' . number_format_i18n( (int) ( $f['stats'] ?? 0 ) ) . ' ligne(s) de statistiques',
			(int) ( $f['images'] ?? 0 ) . ' image(s) dans la médiathèque de ce site (celles déjà reprises ne sont pas recopiées)',
			(int) ( $f['propres'] ?? 0 ) . ' question(s) propre(s) recréée(s) sur ce site, modifiables ici (celles déjà présentes sont gardées)',
			'Banque maintenant : ' . number_format_i18n( (int) $r['total'] ) . ' questions',
		);
		$h = '<p><b>Dernier import : ' . esc_html( mysql2date( 'd.m.Y H:i', $r['date'] ) ) . '</b> — sauvegarde de ' . esc_html( (string) $r['site'] ) . ( $r['export'] ? ' du ' . esc_html( wp_date( 'd.m.Y H:i', strtotime( $r['export'] ) ) ) : '' ) . ( $r['vider'] ? ', banque vidée avant' : '' ) . '.</p><ul class="lb-list"><li>' . implode( '</li><li>', array_map( 'esc_html', $li ) ) . '</li></ul>';
		foreach ( (array) $r['notes'] as $n ) {
			$h .= '<div class="notice notice-warning inline"><p>' . esc_html( $n ) . '</p></div>';
		}
		return $h;
	}

	/** Encadrés « Sauvegarde complète » et « Reprendre une sauvegarde » de la page Importer / exporter. */
	public static function boxes() {
		self::bundle_box();
		$post = esc_url( admin_url( 'admin-post.php' ) );
		$exp  = wp_nonce_url( admin_url( 'admin-post.php?action=lb_export_full' ), 'lb_export_full' );
		echo '<div class="lb-box" id="lb-export-full"><h2>Sauvegarde complète (pour un autre site)</h2><p>Un fichier .zip avec toute la banque : questions, réponses, explications, traductions allemandes et italiennes (et leur état), modules, mots-clés, statistiques, questions propres et images. Il se reprend sur un autre site avec LogiQ, même si Sensei n’y a jamais été installé.</p><p><b>Le fichier contient tout le matériel de cours :</b> gardez-le privé (pas sur GitHub ni dans un dossier public).</p>';
		echo '<p><a class="button button-primary" href="' . esc_url( add_query_arg( 'images', 1, $exp ) ) . '">Télécharger la sauvegarde complète</a> <a class="button" href="' . esc_url( $exp ) . '">Sans les images (fichier plus petit)</a></p></div>';

		echo '<div class="lb-box" id="lb-import-full"><h2>Reprendre une sauvegarde LogiQ</h2>';
		$job = get_option( self::JOB );
		if ( $job ) {
			echo '<p>Import en cours (sauvegarde de ' . esc_html( (string) $job['site'] ) . '). Gardez cette page ouverte jusqu’à la fin.</p>';
			echo '<div class="lb-progress" role="status" aria-live="polite"><span id="lb-imp-texte">' . esc_html( self::progress_text( $job ) ) . '</span></div><div id="lb-imp-fin"></div>';
			echo '<p><button type="button" class="button button-primary" id="lb-imp-go">Continuer l’import</button></p>';
			echo '<form method="post" action="' . $post . '" id="lb-imp-cancel">' . wp_nonce_field( 'lb_import_cancel', '_wpnonce', true, false ) . '<input type="hidden" name="action" value="lb_import_cancel"><button class="button-link">Annuler l’import</button></form>'; // phpcs:ignore
			$cfg = array(
				'url'   => admin_url( 'admin-ajax.php' ),
				'nonce' => wp_create_nonce( 'lb_import_step' ),
			);
			echo '<script>(function(){var c=' . wp_json_encode( $cfg ) . ',b=document.getElementById("lb-imp-go"),t=document.getElementById("lb-imp-texte"),f=document.getElementById("lb-imp-fin"),run=false,err=0;'
				. 'function step(){var d=new FormData();d.append("action","lb_import_step");d.append("_wpnonce",c.nonce);'
				. 'fetch(c.url,{method:"POST",body:d,credentials:"same-origin"}).then(function(r){return r.json();}).then(function(j){err=0;if(!j.success){throw new Error(j.data&&j.data.message||"erreur");}'
				. 'if(j.data.fini){t.textContent="Import terminé. La page va se recharger…";f.innerHTML=j.data.html;setTimeout(function(){location.reload();},2500);b.remove();var x=document.getElementById("lb-imp-cancel");if(x)x.remove();return;}t.textContent=j.data.texte;step();})'
				. '.catch(function(e){if(++err<4){t.textContent="Nouvel essai…";setTimeout(step,3000);}else{run=false;b.disabled=false;t.textContent="Interrompu ("+e.message+"). Cliquez sur « Continuer l’import » : il reprend où il s’est arrêté.";}});}'
				. 'b.addEventListener("click",function(){if(run)return;run=true;b.disabled=true;err=0;step();});b.click();})();</script>';
			echo '</div>';
			return;
		}
		echo self::report_html(); // phpcs:ignore
		$files = glob( self::drop_dir() . '/*.zip' );
		echo '<p>Choisissez un fichier « logiq-sauvegarde-….zip ». Les questions du fichier sont ajoutées ; celles qui ont le même numéro sont remplacées ; les autres questions de cette banque sont gardées. L’import se fait en plusieurs étapes : gardez la page ouverte.</p>';
		echo '<form method="post" enctype="multipart/form-data" action="' . $post . '">' . wp_nonce_field( 'lb_import_full', '_wpnonce', true, false ) . '<input type="hidden" name="action" value="lb_import_full">'; // phpcs:ignore
		echo '<p><label>Fichier (au plus ' . esc_html( size_format( wp_max_upload_size() ) ) . ') : <input type="file" name="zip" accept=".zip,application/zip"></label></p>';
		if ( $files ) {
			echo '<p><label>ou fichier déposé par FTP : <select name="depot"><option value="">—</option>';
			foreach ( $files as $f ) {
				echo '<option>' . esc_html( basename( $f ) ) . '</option>';
			}
			echo '</select></label></p>';
		} else {
			echo '<p class="description">Fichier trop gros ? Déposez-le par FTP dans <code>wp-content/uploads/logiq-import/</code> et rechargez cette page : il apparaîtra ici.</p>';
		}
		echo '<p><label><input type="checkbox" name="vider" value="1"> Vider la banque avant l’import (questions, modules, mots-clés, statistiques, textes et écarts de ce site)</label><br><label><input type="checkbox" name="vider_ok" value="1"> Je confirme : ce qui est dans la banque de ce site sera remplacé par la sauvegarde.</label></p>';
		echo '<p><button class="button button-primary">Importer la sauvegarde</button></p></form></div>';
	}
}
