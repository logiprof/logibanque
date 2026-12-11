<?php
/**
 * Remplissage de la banque : fusion des copies de LogiTour et de LogiPoly, ajout depuis Sensei,
 * import et export CSV, écarts à trancher.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LB_Merge {

	/** Champs comparés entre les deux copies : champ de la banque => champ des jeux. */
	const CHAMPS = array(
		'module'   => 'module',
		'charge'   => 'niveau',
		'domaine'  => 'zone',
		'statut'   => 'statut',
		'contexte' => 'contexte',
	);

	public static function sources() {
		global $wpdb;
		return array(
			'logitour' => array( 'label' => 'LogiTour', 'q' => $wpdb->prefix . 'cm_questions', 'm' => $wpdb->prefix . 'cm_modules' ),
			'logipoly' => array( 'label' => 'LogiPoly', 'q' => $wpdb->prefix . 'lp_questions', 'm' => $wpdb->prefix . 'lp_modules' ),
		);
	}

	/** Copies présentes sur le site : clé => nombre de questions. */
	public static function available() {
		global $wpdb;
		$out = array();
		foreach ( self::sources() as $k => $s ) {
			if ( LB_DB::has_table( $s['q'] ) ) {
				$out[ $k ] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$s['q']}" ); // phpcs:ignore
			}
		}
		return $out;
	}

	/** À l'activation : banque vide → fusion des copies des jeux, sinon ajout depuis Sensei. */
	public static function first_fill() {
		global $wpdb;
		if ( (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . LB_DB::t( 'questions' ) ) ) { // phpcs:ignore
			return;
		}
		if ( array_filter( self::available() ) ) {
			self::merge();
		} else {
			self::import_from_sensei();
		}
	}

	/**
	 * Fusion : union des copies par question_id. En cas de valeurs différentes, la valeur de LogiTour s'applique
	 * et l'écart est noté pour être tranché dans la page « Écarts ».
	 *
	 * @return array( questions, modules, ecarts )
	 */
	public static function merge() {
		global $wpdb;
		$src   = self::sources();
		$avail = self::available();
		$rows  = array();
		$other = array();
		foreach ( array( 'logitour', 'logipoly' ) as $k ) {
			if ( empty( $avail[ $k ] ) ) {
				continue;
			}
			$cols = $wpdb->get_col( "SHOW COLUMNS FROM {$src[$k]['q']}" ); // phpcs:ignore
			$cols = $cols ? $cols : array();
			foreach ( (array) $wpdb->get_results( "SELECT * FROM {$src[$k]['q']}", ARRAY_A ) as $r ) { // phpcs:ignore
				$id  = (int) $r['question_id'];
				$row = array(
					'question_id'   => $id,
					'source'        => 'sensei',
					'module'        => $r['module'],
					'domaine'       => $r['zone'],
					'charge'        => (int) $r['niveau'],
					'statut'        => $r['statut'],
					'contexte'      => (int) $r['contexte'],
					'doublon_de'    => in_array( 'doublon_de', $cols, true ) ? (int) $r['doublon_de'] : 0,
					'titre'         => $r['titre'],
					'categorie'     => $r['categorie'] ?? '',
					'justification' => in_array( 'justification', $cols, true ) ? $r['justification'] : '',
				);
				if ( 'logitour' === $k || ! isset( $rows[ $id ] ) ) {
					$rows[ $id ] = $row;
				} else {
					$other[ $id ] = $row; // LogiPoly, à comparer à LogiTour.
				}
			}
		}
		// Les questions propres de la banque ne sont jamais remplacées par une copie des jeux.
		$own  = array_flip( array_map( 'intval', (array) $wpdb->get_col( 'SELECT question_id FROM ' . LB_DB::t( 'questions' ) . " WHERE source = 'banque'" ) ) ); // phpcs:ignore
		$rows = array_diff_key( $rows, $own );
		$other = array_diff_key( $other, $own );
		LB_DB::put_questions( array_values( $rows ), true );

		// Écarts.
		$te = LB_DB::t( 'ecarts' );
		$wpdb->query( "DELETE FROM $te" ); // phpcs:ignore
		$n_ecarts = 0;
		foreach ( $other as $id => $lp ) {
			$lt = $rows[ $id ];
			foreach ( array_keys( self::CHAMPS ) as $f ) {
				if ( (string) $lt[ $f ] !== (string) $lp[ $f ] ) {
					$wpdb->insert( $te, array( 'question_id' => $id, 'champ' => $f, 'val_logitour' => (string) $lt[ $f ], 'val_logipoly' => (string) $lp[ $f ] ) );
					++$n_ecarts;
				}
			}
		}

		// Modules : LogiTour d'abord (domaine et domaine de remplacement), puis ceux qui n'existent que dans LogiPoly.
		$n_mod = 0;
		foreach ( array( 'logitour', 'logipoly' ) as $k ) {
			if ( empty( $avail[ $k ] ) || ! LB_DB::has_table( $src[ $k ]['m'] ) ) {
				continue;
			}
			$cols = (array) $wpdb->get_col( "SHOW COLUMNS FROM {$src[$k]['m']}" ); // phpcs:ignore
			foreach ( (array) $wpdb->get_results( "SELECT * FROM {$src[$k]['m']}", ARRAY_A ) as $m ) { // phpcs:ignore
				LB_DB::put_module(
					array(
						'code'        => $m['code'],
						'titre'       => $m['titre'],
						'annee'       => $m['annee'],
						'orientation' => $m['orientation'],
						'domaine'     => in_array( 'zone', $cols, true ) ? $m['zone'] : self::main_domaine( $m['code'] ),
						'domaine2'    => in_array( 'zone2', $cols, true ) ? $m['zone2'] : '',
					),
					false
				);
				++$n_mod;
			}
		}
		self::fill_domaine2();
		LB_API::flush();
		update_option( 'lb_merged', array( 'date' => current_time( 'mysql' ), 'sources' => $avail, 'questions' => count( $rows ), 'ecarts' => $n_ecarts ) );
		return array( count( $rows ), $n_mod, $n_ecarts );
	}

	/** Domaine de remplacement par défaut (includes/domaine2.php) pour les modules qui n'en ont pas. */
	public static function fill_domaine2() {
		global $wpdb;
		foreach ( (array) include LB_DIR . 'includes/domaine2.php' as $code => $d ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . LB_DB::t( 'modules' ) . " SET domaine2 = %s WHERE code = %s AND domaine2 = ''", $d, $code ) ); // phpcs:ignore
		}
	}

	/** Domaine le plus fréquent des questions d'un module. */
	private static function main_domaine( $code ) {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT domaine FROM ' . LB_DB::t( 'questions' ) . " WHERE module = %s AND domaine <> '' GROUP BY domaine ORDER BY COUNT(*) DESC LIMIT 1", $code ) ); // phpcs:ignore
	}

	/** Tranche un écart : applique la valeur de LogiTour ou de LogiPoly, puis efface l'écart. */
	public static function resolve( $ecart_id, $choix ) {
		global $wpdb;
		$te = LB_DB::t( 'ecarts' );
		$e  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $te WHERE id = %d", $ecart_id ), ARRAY_A ); // phpcs:ignore
		if ( ! $e || ! isset( self::CHAMPS[ $e['champ'] ] ) ) {
			return false;
		}
		$val = 'logipoly' === $choix ? $e['val_logipoly'] : $e['val_logitour'];
		$wpdb->update( LB_DB::t( 'questions' ), array( $e['champ'] => $val, 'maj' => current_time( 'mysql', true ) ), array( 'question_id' => (int) $e['question_id'] ) );
		$wpdb->delete( $te, array( 'id' => (int) $ecart_id ) );
		do_action( 'logibanque_question_updated', (int) $e['question_id'] );
		return true;
	}

	/* ---------- Ajout depuis Sensei ---------- */

	/**
	 * Ajoute les questions publiées de Sensei qui ne sont pas encore dans la banque.
	 * Le module vient de la catégorie de la question (« M102.4 », « M311 Evaluation »…).
	 *
	 * @return array( ajoutées, sans module )
	 */
	public static function import_from_sensei() {
		global $wpdb;
		if ( ! post_type_exists( 'question' ) ) {
			return array( 0, 0 );
		}
		$have  = array_flip( array_map( 'intval', (array) $wpdb->get_col( 'SELECT question_id FROM ' . LB_DB::t( 'questions' ) ) ) ); // phpcs:ignore
		$ids   = array_map( 'intval', (array) $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'question' AND post_status = 'publish'" ) ); // phpcs:ignore
		$nomod = 0;
		$batch = array();
		$mods  = array();
		foreach ( $ids as $id ) {
			if ( isset( $have[ $id ] ) ) {
				continue;
			}
			$terms = wp_get_post_terms( $id, 'question-category', array( 'fields' => 'names' ) );
			$cat   = '';
			$mod   = '';
			foreach ( is_wp_error( $terms ) ? array() : (array) $terms as $t ) {
				if ( preg_match( '/\bM\d{3}\b/u', $t, $m ) ) {
					$mod = $m[0];
					$cat = $t;
					break;
				}
			}
			if ( ! $mod ) {
				++$nomod;
				continue;
			}
			$known   = LB_API::module( $mod );
			$batch[] = array(
				'question_id' => $id,
				'source'      => 'sensei',
				'module'      => $mod,
				'domaine'     => preg_match( '/math/i', $cat ) ? 'maths' : ( $known['domaine'] ?? '' ),
				'charge'      => 0,
				'statut'      => 'propose',
				'titre'       => html_entity_decode( get_the_title( $id ), ENT_QUOTES, 'UTF-8' ),
				'categorie'   => $cat,
			);
			$mods[ $mod ] = true;
		}
		LB_DB::put_questions( $batch );
		// Modules inconnus : titre repris d'un cours Sensei dont le nom commence par le code.
		foreach ( array_keys( $mods ) as $code ) {
			if ( LB_API::module( $code ) ) {
				continue;
			}
			$course = (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_title FROM {$wpdb->posts} WHERE post_type = 'course' AND post_status IN ('publish','private','draft') AND post_title LIKE %s ORDER BY ID LIMIT 1", $wpdb->esc_like( $code ) . '%' ) ); // phpcs:ignore
			$titre  = trim( preg_replace( '/^' . $code . '\s*[–\-:|]*\s*/u', '', html_entity_decode( $course, ENT_QUOTES, 'UTF-8' ) ) );
			$n      = (int) substr( $code, 1, 1 );
			LB_DB::put_module( array( 'code' => $code, 'titre' => $titre, 'annee' => $n <= 3 ? '1' : ( $n <= 5 ? '2' : '3' ), 'orientation' => 'tc' ), false );
		}
		self::fill_domaine2();
		LB_API::flush();
		return array( count( $batch ), $nomod );
	}

	/* ---------- CSV ---------- */

	const CSV_HEAD = array( 'question_id', 'source', 'module', 'titre_module', 'annee', 'orientation', 'domaine', 'charge', 'statut', 'contexte', 'mots_cles', 'categorie', 'question' );

	public static function export_rows() {
		global $wpdb;
		$mots = array();
		foreach ( (array) $wpdb->get_results( 'SELECT question_id, mot FROM ' . LB_DB::t( 'motscles' ) . ' ORDER BY mot', ARRAY_A ) as $r ) { // phpcs:ignore
			$mots[ (int) $r['question_id'] ][] = $r['mot'];
		}
		$out = array();
		foreach ( (array) $wpdb->get_results( 'SELECT * FROM ' . LB_DB::t( 'questions' ) . ' ORDER BY module, question_id', ARRAY_A ) as $q ) { // phpcs:ignore
			$m     = LB_API::module( $q['module'] );
			$out[] = array( $q['question_id'], $q['source'], $q['module'], $m['titre'] ?? '', $m['annee'] ?? '', $m['orientation'] ?? '', $q['domaine'], $q['charge'], $q['statut'], $q['contexte'], implode( ', ', $mots[ (int) $q['question_id'] ] ?? array() ), $q['categorie'], $q['titre'] );
		}
		return $out;
	}

	/**
	 * Import CSV (en-têtes de LogiBanque ; ceux des exports LogiTour et LogiPoly sont aussi acceptés :
	 * id_sensei, niveau, zone, contexte_requis). Met à jour le classement des questions existantes ou les ajoute.
	 */
	public static function import_rows( $rows ) {
		$batch = array();
		$mots  = array();
		$mods  = array();
		foreach ( $rows as $r ) {
			$id  = (int) ( $r['question_id'] ?? $r['id_sensei'] ?? 0 );
			$mod = strtoupper( sanitize_text_field( $r['module'] ?? '' ) );
			if ( ! $id || '' === $mod ) {
				continue;
			}
			$old     = LB_API::row( $id );
			$batch[] = array(
				'question_id'   => $id,
				'source'        => $old['source'] ?? ( sanitize_key( $r['source'] ?? 'sensei' ) ),
				'module'        => $mod,
				'domaine'       => $r['domaine'] ?? $r['zone'] ?? '',
				'charge'        => (int) ( $r['charge'] ?? $r['niveau'] ?? 0 ),
				'statut'        => $r['statut'] ?? 'propose',
				'contexte'      => (int) ( $r['contexte'] ?? $r['contexte_requis'] ?? 0 ),
				'doublon_de'    => (int) ( $old['doublon_de'] ?? 0 ),
				'titre'         => sanitize_text_field( $r['question'] ?? $r['titre'] ?? ( $old['titre'] ?? '' ) ),
				'categorie'     => sanitize_text_field( $r['categorie'] ?? ( $old['categorie'] ?? '' ) ),
				'justification' => $old['justification'] ?? '',
			);
			if ( isset( $r['mots_cles'] ) ) {
				$mots[ $id ] = LB_DB::clean_mots( $r['mots_cles'] );
			}
			if ( ! isset( $mods[ $mod ] ) && ( ! empty( $r['titre_module'] ) || ! LB_API::module( $mod ) ) ) {
				$mods[ $mod ] = array( 'code' => $mod, 'titre' => $r['titre_module'] ?? '', 'annee' => $r['annee'] ?? '', 'orientation' => $r['orientation'] ?? '' );
			}
		}
		foreach ( $mods as $m ) {
			$cur = LB_API::module( $m['code'] );
			LB_DB::put_module( $cur ? array_merge( $cur, array_filter( $m, 'strlen' ) ) : $m, true );
		}
		$n = LB_DB::put_questions( $batch, true );
		foreach ( $mots as $id => $list ) {
			LB_DB::set_mots( $id, $list );
		}
		LB_API::flush();
		return $n;
	}
}
