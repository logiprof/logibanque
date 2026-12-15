<?php
/**
 * Contenu des questions gardé dans la banque (table lb_contenus), en français, allemand et italien.
 *
 * Les jeux ne lisent plus Sensei : ils lisent cette copie. Le français est recopié de Sensei
 * à chaque comparaison (une fois par semaine ou à la demande) ; l'allemand et l'italien sont traduits
 * à partir du français (LB_Translate) et peuvent être corrigés à la main.
 *
 * Colonnes : question_id, langue (fr, de, it), type, titre, contenu (HTML), bonnes et fausses (JSON),
 * explication, theme, image (URL), empreinte (fr : empreinte de la source ; de/it : empreinte du français traduit),
 * etat (fr : source ; de/it : auto = à relire, relue, erreur), note, maj.
 *
 * @package LogiBanque
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LB_Store {

	const LANGS = array( 'de', 'it' );
	const SUPPR = 'lb_supprimees';

	public static function t() {
		return LB_DB::t( 'contenus' );
	}

	/* ---------- Lecture de la source (Sensei ou question propre) ---------- */

	/**
	 * Contenu source de plusieurs questions, lu en lots (question Sensei ou question propre).
	 *
	 * @return array id => array( type, titre, contenu, bonnes, fausses, explication, image )
	 */
	public static function read_source( $ids ) {
		global $wpdb;
		$out = array();
		$ids = array_values( array_filter( array_map( 'intval', (array) $ids ) ) );
		foreach ( array_chunk( $ids, 400 ) as $chunk ) {
			$in    = implode( ',', $chunk );
			$posts = $wpdb->get_results( "SELECT ID, post_type, post_title, post_content FROM {$wpdb->posts} WHERE ID IN ($in)", OBJECT_K ); // phpcs:ignore
			$meta  = array();
			foreach ( (array) $wpdb->get_results( "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id IN ($in) AND meta_key IN ('_question_right_answer','_question_wrong_answers','_answer_feedback','_question_grading_notes','_question_media','_lb_type')", ARRAY_A ) as $m ) { // phpcs:ignore
				$meta[ (int) $m['post_id'] ][ $m['meta_key'] ] = maybe_unserialize( $m['meta_value'] );
			}
			$types = array();
			if ( taxonomy_exists( 'question-type' ) ) {
				$sql = "SELECT tr.object_id, t.slug FROM {$wpdb->term_relationships} tr
					JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'question-type'
					JOIN {$wpdb->terms} t ON t.term_id = tt.term_id WHERE tr.object_id IN ($in)";
				foreach ( (array) $wpdb->get_results( $sql, ARRAY_N ) as $r ) { // phpcs:ignore
					$types[ (int) $r[0] ] = $types[ (int) $r[0] ] ?? (string) $r[1];
				}
			}
			foreach ( $chunk as $id ) {
				if ( empty( $posts[ $id ] ) ) {
					continue;
				}
				$p  = $posts[ $id ];
				$m  = $meta[ $id ] ?? array();
				$ty = 'lb_question' === $p->post_type ? (string) ( $m['_lb_type'] ?? '' ) : ( $types[ $id ] ?? '' );
				$ty = '' === $ty ? 'multiple-choice' : $ty;
				$bonnes = self::as_list( $m['_question_right_answer'] ?? '' );
				if ( ! $bonnes && ! in_array( $ty, array( 'multiple-choice', 'boolean', 'gap-fill', 'ordering' ), true ) && ! empty( $m['_question_grading_notes'] ) ) {
					$bonnes = array( wp_strip_all_tags( (string) $m['_question_grading_notes'] ) );
				}
				$media = (int) ( $m['_question_media'] ?? 0 );
				$body  = trim( (string) $p->post_content );
				$out[ $id ] = array(
					'type'        => $ty,
					'titre'       => html_entity_decode( (string) $p->post_title, ENT_QUOTES, 'UTF-8' ),
					'contenu'     => $body ? wp_kses_post( wpautop( strip_shortcodes( $body ) ) ) : '',
					'bonnes'      => $bonnes,
					'fausses'     => self::as_list( $m['_question_wrong_answers'] ?? '' ),
					'explication' => wp_strip_all_tags( (string) ( $m['_answer_feedback'] ?? '' ) ),
					'image'       => ( $media && wp_attachment_is_image( $media ) ) ? (string) wp_get_attachment_image_url( $media, 'large' ) : '',
				);
				// Un contenu fait seulement de paragraphes vides ne compte pas.
				if ( '' === trim( wp_strip_all_tags( $out[ $id ]['contenu'] ) ) && false === strpos( $out[ $id ]['contenu'], '<img' ) ) {
					$out[ $id ]['contenu'] = '';
				}
				// Titre « M802 – Mathématiques – Ex2 » : l'énoncé (question et données du calcul) devient le titre.
				list( $out[ $id ]['titre'], $out[ $id ]['contenu'] ) = LB_Content::statement( $out[ $id ]['titre'], $out[ $id ]['contenu'] );
			}
		}
		return $out;
	}

	/**
	 * Applique la règle des énoncés (LB_Content::statement) aux copies françaises déjà enregistrées :
	 * titre, contenu et empreinte mis à jour (les traductions de ces questions sont à refaire), titre de la liste aussi.
	 * Fait une fois à la mise à jour (option lb_enonces), aussi sans Sensei.
	 *
	 * @return array Nombres : enonce, prefixe.
	 */
	public static function apply_statements() {
		global $wpdb;
		$t    = self::t();
		$tq   = LB_DB::t( 'questions' );
		$done = array( 'enonce' => 0, 'prefixe' => 0 );
		$last = 0;
		while ( true ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $t WHERE langue = 'fr' AND question_id > %d ORDER BY question_id LIMIT 300", $last ), ARRAY_A ); // phpcs:ignore
			if ( ! $rows ) {
				break;
			}
			foreach ( $rows as $r ) {
				$last = (int) $r['question_id'];
				list( $titre, $contenu, $kind ) = LB_Content::statement( $r['titre'], $r['contenu'] );
				if ( ! in_array( $kind, array( 'enonce', 'prefixe' ), true ) ) {
					continue;
				}
				$d = array(
					'type'        => $r['type'],
					'titre'       => $titre,
					'contenu'     => $contenu,
					'bonnes'      => json_decode( (string) $r['bonnes'], true ),
					'fausses'     => json_decode( (string) $r['fausses'], true ),
					'explication' => $r['explication'],
					'image'       => $r['image'],
					'theme'       => $r['theme'],
				);
				$wpdb->update( $t, array( 'titre' => $titre, 'contenu' => $contenu, 'empreinte' => self::fingerprint( $d ) ), array( 'question_id' => $last, 'langue' => 'fr' ) );
				$wpdb->update( $tq, array( 'titre' => $titre ), array( 'question_id' => $last ) );
				++$done[ $kind ];
			}
		}
		self::statement_report( $done );
		return $done;
	}

	/**
	 * Compte rendu des énoncés : titres encore réduits à un numéro d'exercice (pas d'énoncé dans Sensei)
	 * et questions qui renvoient à un autre exercice. Gardé dans l'option lb_enonces_report.
	 *
	 * @param array|null $done Nombres de la dernière application (gardés sinon).
	 */
	public static function statement_report( $done = null ) {
		global $wpdb;
		$t      = self::t();
		$tq     = LB_DB::t( 'questions' );
		$old    = (array) get_option( 'lb_enonces_report', array() );
		$sans   = array();
		$renvoi = array();
		$last   = 0;
		while ( true ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT c.question_id, c.titre, c.contenu FROM $t c JOIN $tq q ON q.question_id = c.question_id WHERE c.langue = 'fr' AND q.statut <> 'exclu' AND q.doublon_de = 0 AND c.question_id > %d ORDER BY c.question_id LIMIT 500", $last ), ARRAY_A ); // phpcs:ignore
			if ( ! $rows ) {
				break;
			}
			foreach ( $rows as $r ) {
				$last = (int) $r['question_id'];
				if ( preg_match( LB_Content::EX_ONLY, (string) $r['titre'] ) ) {
					$sans[] = $last;
				} elseif ( LB_Content::refers_other_exercise( $r['titre'] . ' ' . $r['contenu'] ) ) {
					$renvoi[] = $last;
				}
			}
		}
		update_option(
			'lb_enonces_report',
			array(
				'date'    => current_time( 'mysql' ),
				'enonce'  => (int) ( $done['enonce'] ?? $old['enonce'] ?? 0 ),
				'prefixe' => (int) ( $done['prefixe'] ?? $old['prefixe'] ?? 0 ),
				'sans'    => $sans,
				'renvoi'  => $renvoi,
			),
			false
		);
	}

	private static function as_list( $v ) {
		if ( is_array( $v ) ) {
			return array_values( array_filter( array_map( 'strval', $v ), 'strlen' ) );
		}
		return '' === (string) $v ? array() : array( (string) $v );
	}

	/** Empreinte d'un contenu : change dès qu'un texte, une réponse, l'explication, l'image ou le type change. */
	public static function fingerprint( $d ) {
		return md5( wp_json_encode( array( $d['type'], $d['titre'], $d['contenu'], $d['bonnes'], $d['fausses'], $d['explication'], $d['image'], $d['theme'] ?? '' ) ) );
	}

	/* ---------- Écriture ---------- */

	/**
	 * Enregistre des contenus (lots REPLACE).
	 *
	 * @param array $rows Lignes : question_id, langue, type, titre, contenu, bonnes (array), fausses (array), explication, theme, image, empreinte, etat, note.
	 */
	public static function put( $rows ) {
		global $wpdb;
		$t   = self::t();
		$now = current_time( 'mysql', true );
		foreach ( array_chunk( $rows, 100 ) as $chunk ) {
			$vals = array();
			foreach ( $chunk as $r ) {
				$vals[] = $wpdb->prepare(
					'(%d,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s)',
					$r['question_id'],
					$r['langue'],
					$r['type'] ?? 'multiple-choice',
					$r['titre'] ?? '',
					$r['contenu'] ?? '',
					wp_json_encode( array_values( (array) ( $r['bonnes'] ?? array() ) ), JSON_UNESCAPED_UNICODE ),
					wp_json_encode( array_values( (array) ( $r['fausses'] ?? array() ) ), JSON_UNESCAPED_UNICODE ),
					$r['explication'] ?? '',
					$r['theme'] ?? '',
					$r['image'] ?? '',
					$r['empreinte'] ?? '',
					$r['etat'] ?? '',
					mb_substr( (string) ( $r['note'] ?? '' ), 0, 255 ),
					$now
				);
			}
			$wpdb->query( "REPLACE INTO $t (question_id, langue, type, titre, contenu, bonnes, fausses, explication, theme, image, empreinte, etat, note, maj) VALUES " . implode( ',', $vals ) ); // phpcs:ignore
		}
	}

	/** Recopie le français d'une question propre (enregistrée dans LogiQ) : ses traductions seront refaites. */
	/**
	 * Recopie le français d'une question propre.
	 *
	 * @return bool Vrai si le français a changé alors qu'une traduction allemande ou italienne existait (à refaire).
	 */
	public static function refresh_own( $id ) {
		$src = self::read_source( array( $id ) );
		if ( ! isset( $src[ $id ] ) ) {
			return false;
		}
		$old = self::get( $id, 'fr' );
		$had = false;
		foreach ( self::LANGS as $l ) {
			$x = self::get( $id, $l );
			if ( $x && '' !== trim( (string) $x['titre'] ) ) {
				$had = true;
			}
		}
		$d               = $src[ $id ];
		$d['theme']      = self::theme_fr( (int) $id );
		$d['question_id'] = (int) $id;
		$d['langue']     = 'fr';
		$d['etat']       = 'source';
		$d['empreinte']  = self::fingerprint( $d );
		self::put( array( $d ) );
		return $had && $old && $old['empreinte'] !== $d['empreinte'];
	}

	public static function delete( $ids ) {
		global $wpdb;
		$ids = array_filter( array_map( 'intval', (array) $ids ) );
		if ( $ids ) {
			$wpdb->query( 'DELETE FROM ' . self::t() . ' WHERE question_id IN (' . implode( ',', $ids ) . ')' ); // phpcs:ignore
		}
	}

	/* ---------- Lecture ---------- */

	public static function get( $id, $lang = 'fr' ) {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t() . ' WHERE question_id = %d AND langue = %s', $id, $lang ), ARRAY_A ); // phpcs:ignore
		if ( ! $r ) {
			return null;
		}
		$r['bonnes']  = (array) json_decode( (string) $r['bonnes'], true );
		$r['fausses'] = (array) json_decode( (string) $r['fausses'], true );
		return $r;
	}

	/** Toutes les langues d'une question : langue => ligne. */
	public static function all( $id ) {
		$out = array();
		foreach ( array_merge( array( 'fr' ), self::LANGS ) as $l ) {
			$r = self::get( $id, $l );
			if ( $r ) {
				$out[ $l ] = $r;
			}
		}
		return $out;
	}

	/**
	 * État de la traduction d'une question dans une langue : a_faire, auto (à relire), relue, erreur.
	 * Une traduction faite d'après un ancien français est « a_faire ».
	 */
	public static function state( $fr, $tr ) {
		if ( ! $tr || ! $fr ) {
			return 'a_faire';
		}
		if ( $tr['empreinte'] !== $fr['empreinte'] ) {
			return 'erreur' === $tr['etat'] ? 'erreur' : 'a_faire';
		}
		return in_array( $tr['etat'], array( 'auto', 'relue', 'erreur' ), true ) ? $tr['etat'] : 'auto';
	}

	/** États des traductions de plusieurs questions : id => array( de => état, it => état ). */
	public static function states( $ids ) {
		global $wpdb;
		$out = array();
		$ids = array_filter( array_map( 'intval', (array) $ids ) );
		if ( ! $ids ) {
			return $out;
		}
		$rows = array();
		foreach ( (array) $wpdb->get_results( 'SELECT question_id, langue, empreinte, etat FROM ' . self::t() . ' WHERE question_id IN (' . implode( ',', $ids ) . ')', ARRAY_A ) as $r ) { // phpcs:ignore
			$rows[ (int) $r['question_id'] ][ $r['langue'] ] = $r;
		}
		foreach ( $ids as $id ) {
			foreach ( self::LANGS as $l ) {
				$out[ $id ][ $l ] = self::state( $rows[ $id ]['fr'] ?? null, $rows[ $id ][ $l ] ?? null );
			}
		}
		return $out;
	}

	/**
	 * Questions de la banque à traduire (ou à retraduire) : id => array( langues ).
	 * Les questions exclues et les doublons passent en dernier.
	 */
	public static function queue( $limit = 10, $with_errors = false ) {
		global $wpdb;
		$t   = self::t();
		$tq  = LB_DB::t( 'questions' );
		$out = array();
		foreach ( self::LANGS as $l ) {
			$err = $with_errors ? '' : " AND (x.etat IS NULL OR x.etat <> 'erreur' OR x.empreinte <> f.empreinte)";
			$sql = "SELECT f.question_id FROM $t f JOIN $tq q ON q.question_id = f.question_id
				LEFT JOIN $t x ON x.question_id = f.question_id AND x.langue = '$l'
				WHERE f.langue = 'fr' AND (x.question_id IS NULL OR x.empreinte <> f.empreinte" . ( $with_errors ? " OR x.etat = 'erreur'" : '' ) . ")$err
				ORDER BY (q.statut = 'exclu' OR q.doublon_de > 0), f.question_id LIMIT " . (int) $limit;
			foreach ( (array) $wpdb->get_col( $sql ) as $id ) { // phpcs:ignore
				$out[ (int) $id ][] = $l;
			}
		}
		ksort( $out );
		return array_slice( $out, 0, $limit, true );
	}

	/** Comptes par langue : total (français), a_faire, auto, relue, erreur. */
	public static function counts() {
		global $wpdb;
		$t   = self::t();
		$tq  = LB_DB::t( 'questions' );
		$fr  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $t f JOIN $tq q ON q.question_id = f.question_id WHERE f.langue = 'fr'" ); // phpcs:ignore
		$out = array( 'fr' => $fr );
		foreach ( self::LANGS as $l ) {
			$c = array( 'auto' => 0, 'relue' => 0, 'erreur' => 0 );
			foreach ( (array) $wpdb->get_results( "SELECT x.etat, COUNT(*) n FROM $t x JOIN $t f ON f.question_id = x.question_id AND f.langue = 'fr' AND f.empreinte = x.empreinte JOIN $tq q ON q.question_id = x.question_id WHERE x.langue = '$l' GROUP BY x.etat", ARRAY_A ) as $r ) { // phpcs:ignore
				$c[ $r['etat'] ] = (int) $r['n'];
			}
			$c['a_faire'] = max( 0, $fr - $c['auto'] - $c['relue'] - $c['erreur'] );
			// Dont : traductions faites d'après un ancien français (question modifiée depuis), à refaire.
			$c['perime'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $t x JOIN $t f ON f.question_id = x.question_id AND f.langue = 'fr' AND f.empreinte <> x.empreinte JOIN $tq q ON q.question_id = x.question_id WHERE x.langue = '$l' AND x.titre <> ''" ); // phpcs:ignore
			$out[ $l ]   = $c;
		}
		return $out;
	}

	/**
	 * La traduction a-t-elle été faite d'après un ancien français ? (question modifiée en français depuis)
	 */
	public static function outdated( $fr, $tr ) {
		return $fr && $tr && '' !== trim( (string) $tr['titre'] ) && $tr['empreinte'] !== $fr['empreinte'];
	}

	/** Nombre de questions dont le français a changé depuis leur traduction allemande ou italienne. */
	public static function outdated_count() {
		global $wpdb;
		static $n = null;
		if ( null === $n ) {
			$t  = self::t();
			$tq = LB_DB::t( 'questions' );
			$n  = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT x.question_id) FROM $t x JOIN $t f ON f.question_id = x.question_id AND f.langue = 'fr' AND f.empreinte <> x.empreinte JOIN $tq q ON q.question_id = x.question_id WHERE x.langue IN ('de','it') AND x.titre <> ''" ); // phpcs:ignore
		}
		return $n;
	}

	/**
	 * Supprime des questions de la banque dans toutes les langues : texte français, allemand et italien,
	 * classement, mots-clés et écarts signalés (les statistiques sont gardées).
	 */
	public static function delete_questions( $ids ) {
		global $wpdb;
		$ids = array_filter( array_map( 'intval', (array) $ids ) );
		if ( ! $ids ) {
			return;
		}
		$in = implode( ',', $ids );
		foreach ( array( 'questions', 'motscles', 'ecarts' ) as $tb ) {
			$wpdb->query( 'DELETE FROM ' . LB_DB::t( $tb ) . " WHERE question_id IN ($in)" ); // phpcs:ignore
		}
		self::delete( $ids );
		// Retenues : une sauvegarde importée plus tard ne les remet pas dans la banque.
		update_option( self::SUPPR, array_values( array_unique( array_merge( self::supprimees(), $ids ) ) ), false );
	}

	/** Numéros des questions supprimées sur ce site (dans toutes les langues). */
	public static function supprimees() {
		return array_values( array_filter( array_map( 'intval', (array) get_option( self::SUPPR, array() ) ) ) );
	}

	/** Oublie la liste des questions supprimées (une sauvegarde importée peut alors les remettre). */
	public static function forget_supprimees() {
		delete_option( self::SUPPR );
	}

	/**
	 * Questions que les jeux ne tirent jamais : statut « exclue » ou doublon d'une autre question
	 * (hors questions propres, qui se gèrent dans « Questions propres »).
	 *
	 * @return array{exclues:int[],doublons:int[]}
	 */
	public static function ecartees() {
		global $wpdb;
		$tq   = LB_DB::t( 'questions' );
		$rows = (array) $wpdb->get_results( "SELECT question_id, statut, doublon_de FROM $tq WHERE source <> 'banque' AND ( statut = 'exclu' OR doublon_de > 0 )", ARRAY_A ); // phpcs:ignore
		$out  = array( 'exclues' => array(), 'doublons' => array() );
		foreach ( $rows as $r ) {
			$out[ (int) $r['doublon_de'] > 0 ? 'doublons' : 'exclues' ][] = (int) $r['question_id'];
		}
		return $out;
	}

	/* ---------- Thème ---------- */

	/** Thème en français : texte de la catégorie Sensei (sans le repère), sinon titre du module. */
	public static function theme_fr( $id, $row = null ) {
		$row = $row ? $row : LB_API::row( $id );
		$mod = $row ? LB_API::module( $row['module'] ) : null;
		$th  = $mod['titre'] ?? '';
		$cat = trim( (string) ( $row['categorie'] ?? '' ) );
		if ( preg_match( '/^(M\d{3}(?:\.\d+)+)\s*(.*)$/u', $cat, $m ) ) {
			$cat = $m[2];
		} else {
			$cat = preg_replace( '/^(?:MES-)?M?\d+(?:\.\d+)*\s*/u', '', $cat );
		}
		$cat = trim( (string) $cat, " .–-" );
		if ( preg_match_all( '/\p{L}/u', $cat ) >= 4 && 'Question propre' !== $cat ) {
			$th = $cat;
		}
		return $th;
	}
}
