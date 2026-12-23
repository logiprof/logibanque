<?php
/**
 * Tables de la banque de questions.
 *
 * lb_modules   : modules de cours (formation CFC/AFP, année, orientation, semestre, année et semestre AFP, domaine, domaine de remplacement).
 * lb_questions : classement de chaque question (question Sensei ou question propre « lb_question »).
 * lb_motscles  : mots-clés libres d'une question.
 * lb_stats     : tirages et réussites par question et par jeu.
 * lb_ecarts    : différences trouvées entre les copies de LogiTour et de LogiPoly lors de la fusion.
 * lb_contenus  : contenu de chaque question (fr, de, it), copié de Sensei ou traduit (voir LB_Store).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LB_DB {

	const DB_VERSION = '4'; // 3 : semestre des modules (1.8.0) ; 4 : formation, année et semestre AFP (1.8.1)

	public static function t( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'lb_' . $name;
	}

	public static function maybe_upgrade() {
		if ( get_option( 'lb_db_version' ) !== self::DB_VERSION ) {
			self::install();
		}
		self::semestres_par_defaut();
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();
		dbDelta(
			'CREATE TABLE ' . self::t( 'modules' ) . " (
			code varchar(20) NOT NULL,
			titre varchar(190) NOT NULL DEFAULT '',
			annee varchar(5) NOT NULL DEFAULT '',
			orientation varchar(20) NOT NULL DEFAULT '',
			semestre varchar(3) NOT NULL DEFAULT '',
			formation varchar(10) NOT NULL DEFAULT '',
			annee_afp varchar(3) NOT NULL DEFAULT '',
			semestre_afp varchar(3) NOT NULL DEFAULT '',
			domaine varchar(20) NOT NULL DEFAULT '',
			domaine2 varchar(20) NOT NULL DEFAULT '',
			actif tinyint(1) NOT NULL DEFAULT 1,
			titre_de varchar(190) NOT NULL DEFAULT '',
			titre_it varchar(190) NOT NULL DEFAULT '',
			PRIMARY KEY  (code)
			) $c;"
		);
		dbDelta(
			'CREATE TABLE ' . self::t( 'questions' ) . " (
			question_id bigint(20) unsigned NOT NULL,
			source varchar(10) NOT NULL DEFAULT 'sensei',
			module varchar(20) NOT NULL DEFAULT '',
			domaine varchar(20) NOT NULL DEFAULT '',
			charge tinyint(3) unsigned NOT NULL DEFAULT 0,
			statut varchar(20) NOT NULL DEFAULT 'propose',
			contexte tinyint(1) NOT NULL DEFAULT 0,
			doublon_de bigint(20) unsigned NOT NULL DEFAULT 0,
			titre text NOT NULL,
			categorie varchar(190) NOT NULL DEFAULT '',
			justification varchar(255) NOT NULL DEFAULT '',
			maj datetime DEFAULT NULL,
			PRIMARY KEY  (question_id),
			KEY domaine_charge (domaine,charge),
			KEY module (module)
			) $c;"
		);
		dbDelta(
			'CREATE TABLE ' . self::t( 'motscles' ) . " (
			question_id bigint(20) unsigned NOT NULL,
			mot varchar(60) NOT NULL,
			PRIMARY KEY  (question_id,mot),
			KEY mot (mot)
			) $c;"
		);
		dbDelta(
			'CREATE TABLE ' . self::t( 'stats' ) . " (
			question_id bigint(20) unsigned NOT NULL,
			jeu varchar(30) NOT NULL,
			vues int(10) unsigned NOT NULL DEFAULT 0,
			justes int(10) unsigned NOT NULL DEFAULT 0,
			faux int(10) unsigned NOT NULL DEFAULT 0,
			dernier datetime DEFAULT NULL,
			PRIMARY KEY  (question_id,jeu)
			) $c;"
		);
		dbDelta(
			'CREATE TABLE ' . self::t( 'ecarts' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			question_id bigint(20) unsigned NOT NULL,
			champ varchar(20) NOT NULL,
			val_logitour varchar(190) NOT NULL DEFAULT '',
			val_logipoly varchar(190) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY question (question_id)
			) $c;"
		);
		dbDelta(
			'CREATE TABLE ' . self::t( 'contenus' ) . " (
			question_id bigint(20) unsigned NOT NULL,
			langue char(2) NOT NULL,
			type varchar(20) NOT NULL DEFAULT 'multiple-choice',
			titre text NOT NULL,
			contenu longtext NOT NULL,
			bonnes longtext NOT NULL,
			fausses longtext NOT NULL,
			explication text NOT NULL,
			theme varchar(255) NOT NULL DEFAULT '',
			image varchar(255) NOT NULL DEFAULT '',
			empreinte char(32) NOT NULL DEFAULT '',
			etat varchar(10) NOT NULL DEFAULT '',
			note varchar(255) NOT NULL DEFAULT '',
			maj datetime DEFAULT NULL,
			PRIMARY KEY  (question_id,langue),
			KEY langue_etat (langue,etat)
			) $c;"
		);
		update_option( 'lb_db_version', self::DB_VERSION );
	}

	/** La banque a au moins une question. */
	public static function ready() {
		global $wpdb;
		static $n = null;
		if ( null === $n ) {
			$t = self::t( 'questions' );
			$n = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) === $t ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM $t" ) : 0; // phpcs:ignore
		}
		return $n > 0;
	}

	/** Une table existe sur le site (copies des jeux). */
	public static function has_table( $table ) {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
	}

	/**
	 * Insère ou remplace des questions classées (lots).
	 *
	 * @param array $rows    Lignes : question_id, source, module, domaine, charge, statut, contexte, doublon_de, titre, categorie, justification.
	 * @param bool  $replace Remplacer les lignes existantes.
	 */
	public static function put_questions( $rows, $replace = false ) {
		global $wpdb;
		$n = 0;
		foreach ( array_chunk( $rows, 300 ) as $chunk ) {
			$vals = array();
			foreach ( $chunk as $r ) {
				$vals[] = $wpdb->prepare(
					'(%d,%s,%s,%s,%d,%s,%d,%d,%s,%s,%s,%s)',
					(int) $r['question_id'],
					'banque' === ( $r['source'] ?? '' ) ? 'banque' : 'sensei',
					mb_substr( (string) ( $r['module'] ?? '' ), 0, 20 ),
					self::clean_domaine( $r['domaine'] ?? '' ),
					max( 0, min( 4, (int) ( $r['charge'] ?? 0 ) ) ),
					self::clean_statut( $r['statut'] ?? 'propose' ),
					! empty( $r['contexte'] ) ? 1 : 0,
					(int) ( $r['doublon_de'] ?? 0 ),
					(string) ( $r['titre'] ?? '' ),
					mb_substr( (string) ( $r['categorie'] ?? '' ), 0, 190 ),
					mb_substr( (string) ( $r['justification'] ?? '' ), 0, 255 ),
					current_time( 'mysql', true )
				);
			}
			$verb = $replace ? 'REPLACE' : 'INSERT IGNORE';
			$wpdb->query( "$verb INTO " . self::t( 'questions' ) . ' (question_id,source,module,domaine,charge,statut,contexte,doublon_de,titre,categorie,justification,maj) VALUES ' . implode( ',', $vals ) ); // phpcs:ignore
			$n += count( $chunk );
		}
		return $n;
	}

	/** 1.8.1 · Formation d'un module : « cfc », « afp » ou « cfc,afp » (vide = CFC, comme avant). */
	public static function clean_formation( $v ) {
		$v = strtolower( is_array( $v ) ? implode( ',', $v ) : (string) $v );
		$c = false !== strpos( $v, 'cfc' ) || false !== strpos( $v, 'les2' );
		$a = false !== strpos( $v, 'afp' ) || false !== strpos( $v, 'les2' );
		return $c && $a ? 'cfc,afp' : ( $a ? 'afp' : ( $c ? 'cfc' : '' ) );
	}

	/** 1.8.0 · Semestre d'un module : « 1 » à « 6 », sinon vide (« S3 » et « 3 » sont acceptés). */
	public static function clean_semestre( $v ) {
		$v = preg_replace( '/[^0-9]/', '', (string) $v );
		return in_array( $v, array( '1', '2', '3', '4', '5', '6' ), true ) ? $v : '';
	}

	/**
	 * 1.8.0 · Semestres fournis avec l'extension (includes/semestres.php : code => semestre).
	 * Appliqués une fois par version de la liste, seulement aux modules qui n'ont pas encore de semestre :
	 * un semestre choisi à la main dans LogiQ › Modules n'est jamais remplacé.
	 */
	public static function semestres_par_defaut() {
		$map = is_readable( LB_DIR . 'includes/semestres.php' ) ? (array) include LB_DIR . 'includes/semestres.php' : array();
		if ( ! $map ) {
			return;
		}
		$v = md5( wp_json_encode( $map ) );
		if ( get_option( 'lb_semestres_v' ) === $v ) {
			return;
		}
		global $wpdb;
		foreach ( $map as $code => $val ) {
			// Valeur : semestre CFC, ou tableau ( 'semestre', 'formation', 'annee_afp', 'semestre_afp' ). Seuls les champs encore vides sont remplis.
			$val = is_array( $val ) ? $val : array( 'semestre' => $val );
			$net = array(
				'semestre'     => self::clean_semestre( $val['semestre'] ?? '' ),
				'formation'    => self::clean_formation( $val['formation'] ?? '' ),
				'annee_afp'    => in_array( (string) ( $val['annee_afp'] ?? '' ), array( '1', '2' ), true ) ? (string) $val['annee_afp'] : '',
				'semestre_afp' => (int) self::clean_semestre( $val['semestre_afp'] ?? '' ) <= 4 ? self::clean_semestre( $val['semestre_afp'] ?? '' ) : '',
			);
			foreach ( $net as $col => $v ) {
				if ( '' !== $v ) {
					$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::t( 'modules' ) . " SET {$col} = %s WHERE code = %s AND {$col} = ''", $v, strtoupper( (string) $code ) ) ); // phpcs:ignore
				}
			}
		}
		update_option( 'lb_semestres_v', $v, false );
		if ( class_exists( 'LB_API' ) ) {
			LB_API::flush();
		}
	}

	public static function put_module( $m, $replace = true ) {
		global $wpdb;
		$code = strtoupper( sanitize_text_field( $m['code'] ?? '' ) );
		if ( '' === $code ) {
			return;
		}
		$data   = array(
			'code'        => $code,
			'titre'       => sanitize_text_field( $m['titre'] ?? '' ),
			'annee'       => in_array( (string) ( $m['annee'] ?? '' ), array( '1', '2', '3', 'all' ), true ) ? (string) $m['annee'] : '',
			'orientation' => sanitize_key( $m['orientation'] ?? '' ),
			'domaine'     => self::clean_domaine( $m['domaine'] ?? '' ),
			'domaine2'    => self::clean_domaine( $m['domaine2'] ?? '' ),
			'actif'       => isset( $m['actif'] ) ? ( (int) $m['actif'] ? 1 : 0 ) : 1,
		);
		// 1.8.0 · Semestre (1 à 6) : changé seulement s'il est donné, pour ne pas l'effacer depuis la synchronisation.
		if ( array_key_exists( 'semestre', (array) $m ) ) {
			$data['semestre'] = self::clean_semestre( $m['semestre'] );
		}
		// 1.8.1 · Formation (CFC, AFP ou les deux) et, pour l'AFP, son année (1–2) et son semestre (1–4).
		if ( array_key_exists( 'formation', (array) $m ) ) {
			$data['formation'] = self::clean_formation( $m['formation'] );
		}
		if ( array_key_exists( 'annee_afp', (array) $m ) ) {
			$data['annee_afp'] = in_array( (string) $m['annee_afp'], array( '1', '2' ), true ) ? (string) $m['annee_afp'] : '';
		}
		if ( array_key_exists( 'semestre_afp', (array) $m ) ) {
			$v                    = self::clean_semestre( $m['semestre_afp'] );
			$data['semestre_afp'] = (int) $v <= 4 ? $v : '';
		}
		$exists = $wpdb->get_var( $wpdb->prepare( 'SELECT code FROM ' . self::t( 'modules' ) . ' WHERE code = %s', $code ) ); // phpcs:ignore
		if ( ! $exists ) {
			$wpdb->insert( self::t( 'modules' ), $data );
		} elseif ( $replace ) {
			$old = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT titre FROM ' . self::t( 'modules' ) . ' WHERE code = %s', $code ) ); // phpcs:ignore
			if ( $old !== $data['titre'] ) {
				$data['titre_de'] = ''; // titre changé : ses traductions seront refaites
				$data['titre_it'] = '';
			}
			$wpdb->update( self::t( 'modules' ), $data, array( 'code' => $code ) );
		}
	}

	public static function clean_domaine( $d ) {
		$d = sanitize_key( (string) $d );
		return isset( lb_domaines()[ $d ] ) ? $d : '';
	}

	public static function clean_statut( $s ) {
		$s = sanitize_key( (string) $s );
		return isset( lb_statuts()[ $s ] ) ? $s : 'propose';
	}

	/** Mots-clés : « FIFO, chariot » → array( 'fifo', 'chariot' ) en minuscules, sans doublons. */
	public static function clean_mots( $txt ) {
		$out = array();
		foreach ( preg_split( '/[,;\n]+/u', (string) $txt ) as $m ) {
			$m = mb_strtolower( trim( wp_strip_all_tags( $m ) ) );
			$m = mb_substr( preg_replace( '/\s+/u', ' ', $m ), 0, 60 );
			if ( '' !== $m ) {
				$out[ $m ] = true;
			}
		}
		return array_keys( $out );
	}

	public static function set_mots( $id, $mots ) {
		global $wpdb;
		$t = self::t( 'motscles' );
		$wpdb->delete( $t, array( 'question_id' => (int) $id ) );
		foreach ( (array) $mots as $m ) {
			$wpdb->insert( $t, array( 'question_id' => (int) $id, 'mot' => $m ) );
		}
	}

	public static function mots_of( $id ) {
		global $wpdb;
		return (array) $wpdb->get_col( $wpdb->prepare( 'SELECT mot FROM ' . self::t( 'motscles' ) . ' WHERE question_id = %d ORDER BY mot', $id ) ); // phpcs:ignore
	}
}
