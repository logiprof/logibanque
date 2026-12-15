<?php
/**
 * Comparaison avec Sensei : la banque garde sa propre copie des questions et la met à jour de temps en temps.
 *
 * LogiQ n'est pas branchée en direct sur Sensei : les jeux lisent seulement la copie de la banque.
 * Sans Sensei (désactivé ou supprimé), la banque continue avec sa copie ; rien n'est retiré.
 * Chaque nuit, chaque semaine (par défaut, dimanche vers 2 h 30), chaque mois ou jamais (réglage), et à la demande
 * (bouton « Comparer avec Sensei maintenant »), la banque compare sa copie aux questions publiées de Sensei et reprend les différences :
 *
 * - question publiée qui manque : ajoutée (module lu dans sa catégorie, dans une catégorie déjà connue ou dans
 *   le cours de son quiz ; domaine du module ; charge la plus fréquente de sa leçon ou de son module) ;
 * - question modifiée (titre, texte, réponses, explication, image, type) : nouvelle copie en français,
 *   ses traductions allemande et italienne sont refaites ;
 * - question mise à la corbeille, en brouillon ou effacée : retirée (classement gardé, repris si elle revient) ;
 * - question rangée dans la catégorie d'un autre module : elle change de module.
 *
 * @package LogiBanque
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LB_Sync {

	const TAX     = 'question-category';
	const REPORT  = 'lb_sync_report';
	const ARCHIVE = 'lb_retirees';
	const LISTS   = 'lb_listes_appliquees';
	const CRON    = 'lb_sync_weekly';
	const VERSION = 'lb_sync_version';

	const FREQ    = 'lb_sync_frequence';
	const SOURCE  = 'lb_source';
	const ORIGINE = 'lb_origine';

	/** D'où vient la banque : « sensei » (Sensei de ce site, comparé de temps en temps) ou « fichier » (sauvegarde importée, aucun lien avec Sensei). */
	public static function source() {
		return 'fichier' === get_option( self::SOURCE, 'sensei' ) ? 'fichier' : 'sensei';
	}

	public static function set_source( $s ) {
		update_option( self::SOURCE, 'fichier' === $s ? 'fichier' : 'sensei', false );
		wp_clear_scheduled_hook( self::CRON );
		self::schedule();
	}
	const ESSAI   = 'lb_sync_essai';

	/** Fréquences possibles de la comparaison automatique : clé => libellé. */
	public static function frequences() {
		return array(
			'jour'    => 'chaque nuit (vers 2 h 30)',
			'semaine' => 'chaque semaine (nuit du samedi au dimanche, vers 2 h 30)',
			'mois'    => 'chaque mois (premier dimanche du mois, vers 2 h 30)',
			'jamais'  => 'jamais (seulement avec le bouton)',
		);
	}

	public static function frequence() {
		$f = (string) get_option( self::FREQ, 'semaine' );
		return isset( self::frequences()[ $f ] ) ? $f : 'semaine';
	}

	public static function init() {
		add_action( self::CRON, array( __CLASS__, 'cron' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_first_run' ) );
	}

	/**
	 * Une seule comparaison programmée à la fois, à la prochaine date de la fréquence choisie ;
	 * la suivante est programmée après chaque comparaison automatique.
	 */
	public static function schedule() {
		wp_clear_scheduled_hook( 'lb_sync_daily' ); // ancienne synchronisation quotidienne (1.1.0)
		$ev = function_exists( 'wp_get_scheduled_event' ) ? wp_get_scheduled_event( self::CRON ) : false;
		if ( $ev && false !== $ev->schedule ) {
			wp_clear_scheduled_hook( self::CRON ); // ancien rendez-vous répété de la 1.2.0
			$ev = false;
		}
		if ( 'jamais' === self::frequence() || 'fichier' === self::source() ) {
			if ( $ev ) {
				wp_clear_scheduled_hook( self::CRON );
			}
			return;
		}
		if ( ! $ev ) {
			wp_schedule_single_event( self::next_time(), self::CRON );
		}
	}

	/** Change la fréquence et reprogramme la prochaine comparaison. */
	public static function set_frequence( $f ) {
		if ( ! isset( self::frequences()[ $f ] ) ) {
			return;
		}
		update_option( self::FREQ, $f, false );
		wp_clear_scheduled_hook( self::CRON );
		self::schedule();
	}

	/** Prochaine date de comparaison pour la fréquence choisie (2 h 30, heure du site). */
	public static function next_time( $f = null ) {
		$f   = $f ? $f : self::frequence();
		$now = new DateTimeImmutable( 'now', wp_timezone() );
		if ( 'jour' === $f ) {
			$at = $now->setTime( 2, 30 );
			return ( $at <= $now ? $at->modify( '+1 day' ) : $at )->getTimestamp();
		}
		if ( 'mois' === $f ) {
			foreach ( array( 'this', 'next' ) as $m ) {
				$at = $now->modify( "first sunday of $m month" )->setTime( 2, 30 );
				if ( $at > $now ) {
					return $at->getTimestamp();
				}
			}
		}
		return self::next_sunday();
	}

	public static function next_sunday() {
		$tz  = wp_timezone();
		$now = new DateTimeImmutable( 'now', $tz );
		$at  = $now->modify( 'sunday this week' )->setTime( 2, 30 );
		if ( $at <= $now ) {
			$at = $at->modify( '+7 days' );
		}
		return $at->getTimestamp();
	}

	public static function cron() {
		$f = self::frequence();
		if ( 'jamais' !== $f && 'sensei' === self::source() ) {
			self::run( array( 'jour' => 'quotidienne', 'semaine' => 'hebdomadaire', 'mois' => 'mensuelle' )[ $f ] );
		}
		wp_clear_scheduled_hook( self::CRON );
		self::schedule();
	}

	/**
	 * Passe la banque sur le Sensei de ce site : les questions Sensei venues d'une sauvegarde (autre site)
	 * sont enlevées, puis toutes les questions publiées de ce Sensei sont reprises. Les questions propres restent.
	 */
	public static function switch_to_sensei( $replace ) {
		global $wpdb;
		if ( $replace ) {
			$tq  = LB_DB::t( 'questions' );
			$ids = array_map( 'intval', (array) $wpdb->get_col( "SELECT question_id FROM $tq WHERE source = 'sensei'" ) ); // phpcs:ignore
			foreach ( array_chunk( $ids, 500 ) as $chunk ) {
				$in = implode( ',', $chunk );
				foreach ( array( 'motscles', 'stats', 'ecarts' ) as $t ) {
					$wpdb->query( 'DELETE FROM ' . LB_DB::t( $t ) . " WHERE question_id IN ($in)" ); // phpcs:ignore
				}
				LB_Store::delete( $chunk );
			}
			$wpdb->query( "DELETE FROM $tq WHERE source = 'sensei'" ); // phpcs:ignore
			delete_option( self::ARCHIVE );
			delete_option( self::LISTS );
			delete_option( self::ORIGINE );
		}
		self::set_source( 'sensei' );
		LB_API::flush();
		return self::run( 'manuelle' );
	}

	/** Sensei est-il présent et actif sur ce site ? */
	public static function sensei_present() {
		return self::sensei();
	}

	/** Après l'installation ou une mise à jour de l'extension : une comparaison complète (copie du contenu, listes d'exclusion). */
	public static function maybe_first_run() {
		if ( get_option( self::VERSION ) === LB_VERSION || ! LB_DB::ready() || get_transient( 'lb_sync_lock' ) ) {
			return;
		}
		// Énoncés des exercices (1.6.0) : une fois, sur les copies déjà enregistrées, avec ou sans Sensei.
		if ( (int) get_option( 'lb_enonces', 0 ) < 1 ) {
			LB_Store::apply_statements();
			update_option( 'lb_enonces', 1, false );
		}
		if ( 'fichier' === self::source() ) {
			update_option( self::VERSION, LB_VERSION, false );
			return;
		}
		self::run( 'mise à jour de LogiQ' );
		update_option( self::VERSION, LB_VERSION, false );
	}

	private static function sensei() {
		return post_type_exists( 'question' );
	}

	/* ---------- Comparaison complète ---------- */

	/**
	 * @param string $motif hebdomadaire, manuelle ou mise à jour.
	 * @return array Rapport.
	 */
	public static function run( $motif = 'manuelle' ) {
		global $wpdb;
		$report = array(
			'date'        => current_time( 'mysql' ),
			'motif'       => $motif,
			'sensei'      => 0,
			'ajoutees'    => 0,
			'modifiees'   => 0,
			'modif_ids'   => array(),
			'retirees'    => 0,
			'restaurees'  => 0,
			'deplacees'   => array(),
			'sans_module' => array(),
			'exclues'     => 0,
			'arret'       => '',
		);
		$bundle = LB_Transfer::bundle_key();
		if ( $bundle && get_option( 'lb_bundle_done' ) !== $bundle ) {
			$report['arret'] = 'La banque incluse dans l’extension n’est pas encore importée (LogiQ › Importer / exporter) : pas de comparaison avec Sensei avant.';
			return $report;
		}
		if ( 'fichier' === self::source() ) {
			$report['arret'] = 'La banque vient d’une sauvegarde importée : pas de comparaison avec Sensei (voir « Source des questions »).';
			return $report;
		}
		if ( ! self::sensei() ) {
			// Sans Sensei, la banque garde sa copie telle quelle ; le dernier vrai rapport est gardé.
			$report['arret'] = 'Sensei n’est pas actif sur ce site : rien n’a été changé, LogiQ continue avec sa propre copie des questions.';
			update_option( self::ESSAI, array( 'date' => $report['date'], 'motif' => $motif ), false );
			return $report;
		}
		delete_option( self::ESSAI );
		if ( get_transient( 'lb_sync_lock' ) ) {
			return (array) get_option( self::REPORT, $report );
		}
		set_transient( 'lb_sync_lock', 1, 15 * MINUTE_IN_SECONDS );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 600 ); // phpcs:ignore
		}

		$tq   = LB_DB::t( 'questions' );
		$live = array_map( 'intval', (array) $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'question' AND post_status = 'publish'" ) ); // phpcs:ignore
		$live = array_flip( $live );
		$report['sensei'] = count( $live );
		$bank = array();
		foreach ( (array) $wpdb->get_results( "SELECT question_id, module, categorie FROM $tq WHERE source = 'sensei'", ARRAY_A ) as $r ) { // phpcs:ignore
			$bank[ (int) $r['question_id'] ] = $r;
		}

		// Garde-fou : Sensei vide ou presque, on ne retire rien.
		$gone = array_diff_key( $bank, $live );
		if ( count( $bank ) > 100 && count( $gone ) > 0.4 * count( $bank ) ) {
			$report['arret'] = sprintf( '%d questions de la banque ne sont plus publiées dans Sensei (plus de 40 %%) : par prudence, rien n’a été retiré.', count( $gone ) );
			$gone            = array();
		}

		// 1. Retirées de Sensei.
		if ( $gone ) {
			self::archive( array_keys( $gone ) );
			$report['retirees'] = count( $gone );
		}

		// 2. Catégorie et module des questions présentes.
		$cats = self::categories( array_keys( $live ) );
		foreach ( array_intersect_key( $bank, $live ) as $id => $r ) {
			$set                = array();
			list( $code, $cat ) = self::code_in( $cats[ $id ] ?? array() );
			$old                = self::code_in( array( (string) $r['categorie'] ) )[0];
			if ( $code && $old && $code !== $old && $old === $r['module'] ) {
				$m              = self::module_or_create( $code );
				$set['module']  = $code;
				$set['domaine'] = $m['domaine'] ?? '';
				$report['deplacees'][] = $id . ' : ' . $r['module'] . ' → ' . $code;
			}
			$newcat = $cat ? $cat : ( $cats[ $id ][0] ?? '' );
			if ( $newcat && $newcat !== $r['categorie'] ) {
				$set['categorie'] = mb_substr( $newcat, 0, 190 );
			}
			if ( $set ) {
				$set['maj'] = current_time( 'mysql', true );
				$wpdb->update( $tq, $set, array( 'question_id' => $id ) );
			}
		}
		LB_API::flush();

		// 3. Nouvelles dans Sensei (un numéro déjà pris par une question propre est ignoré).
		$new = array_diff_key( $live, $bank );
		if ( $new ) {
			$taken = array_map( 'intval', (array) $wpdb->get_col( "SELECT question_id FROM $tq WHERE source = 'banque'" ) ); // phpcs:ignore
			$new   = array_diff_key( $new, array_flip( $taken ) );
		}
		$added = array();
		if ( $new ) {
			$titles = array();
			foreach ( array_chunk( array_keys( $new ), 1000 ) as $chunk ) {
				foreach ( (array) $wpdb->get_results( "SELECT ID, post_title FROM {$wpdb->posts} WHERE ID IN (" . implode( ',', $chunk ) . ')', ARRAY_N ) as $p ) { // phpcs:ignore
					$titles[ (int) $p[0] ] = html_entity_decode( (string) $p[1], ENT_QUOTES, 'UTF-8' );
				}
			}
			list( $rows, $nomod, $restored ) = self::build_rows( array_keys( $new ), $cats, $titles );
			LB_DB::put_questions( $rows );
			self::tag_new( $rows );
			$added                 = array_flip( array_map( 'intval', wp_list_pluck( $rows, 'question_id' ) ) );
			$report['ajoutees']    = count( $rows ) - $restored;
			$report['restaurees']  = $restored;
			$report['sans_module'] = $nomod;
			self::apply_lists( array_keys( $added ) );
		}

		// 4. Contenu : copie en français de chaque question nouvelle ou modifiée dans Sensei.
		list( $n, $ids ) = self::copy_contents( array_keys( array_intersect_key( $live, array_intersect_key( $bank, $live ) + $added ) ), $added );
		$report['modifiees'] = $n;
		$report['modif_ids'] = array_slice( $ids, 0, 300 );

		// 5. Listes d'exclusion pas encore appliquées.
		$report['exclues'] = self::apply_lists();

		LB_Merge::fill_domaine2();
		LB_API::flush();
		delete_transient( 'lb_sync_lock' );
		update_option( self::REPORT, $report, false );
		LB_Store::statement_report();
		do_action( 'logibanque_synced', $report );
		return $report;
	}

	/**
	 * Copie le contenu français des questions dont la source a changé (ou pas encore copiées).
	 *
	 * @param array $ids   Questions Sensei de la banque.
	 * @param array $added id => x des questions ajoutées pendant cette comparaison (pas comptées comme modifiées).
	 * @return array( nombre de modifiées, ids modifiées )
	 */
	private static function copy_contents( $ids, $added = array() ) {
		global $wpdb;
		$ts   = LB_Store::t();
		$tq   = LB_DB::t( 'questions' );
		$have = array();
		foreach ( (array) $wpdb->get_results( "SELECT question_id, empreinte FROM $ts WHERE langue = 'fr'", ARRAY_N ) as $r ) { // phpcs:ignore
			$have[ (int) $r[0] ] = (string) $r[1];
		}
		$rows = array();
		foreach ( (array) $wpdb->get_results( "SELECT * FROM $tq WHERE source = 'sensei'", ARRAY_A ) as $r ) { // phpcs:ignore
			$rows[ (int) $r['question_id'] ] = $r;
		}
		$changed = array();
		foreach ( array_chunk( array_map( 'intval', $ids ), 400 ) as $chunk ) {
			$put = array();
			foreach ( LB_Store::read_source( $chunk ) as $id => $d ) {
				$d['theme'] = LB_Store::theme_fr( $id, $rows[ $id ] ?? null );
				$fp         = LB_Store::fingerprint( $d );
				if ( ( $have[ $id ] ?? '' ) === $fp ) {
					continue;
				}
				if ( isset( $have[ $id ] ) && ! isset( $added[ $id ] ) ) {
					$changed[] = $id;
				}
				$put[] = array_merge( $d, array( 'question_id' => $id, 'langue' => 'fr', 'etat' => 'source', 'empreinte' => $fp ) );
				if ( isset( $rows[ $id ] ) && $rows[ $id ]['titre'] !== $d['titre'] ) {
					$wpdb->update( $tq, array( 'titre' => $d['titre'] ), array( 'question_id' => $id ) );
				}
			}
			if ( $put ) {
				LB_Store::put( $put );
			}
		}
		return array( count( $changed ), $changed );
	}

	/** Copie une seule question Sensei (quand un jeu en demande une pas encore copiée). */
	public static function copy_one( $id ) {
		$row = LB_API::row( $id );
		$src = LB_Store::read_source( array( $id ) );
		if ( ! isset( $src[ $id ] ) ) {
			return;
		}
		$d          = $src[ $id ];
		$d['theme'] = LB_Store::theme_fr( $id, $row );
		LB_Store::put( array( array_merge( $d, array( 'question_id' => (int) $id, 'langue' => 'fr', 'etat' => 'source', 'empreinte' => LB_Store::fingerprint( $d ) ) ) ) );
	}

	/* ---------- Outils ---------- */

	/** Noms des catégories Sensei de chaque question : id => array( noms ). */
	private static function categories( $ids ) {
		global $wpdb;
		$out = array();
		if ( ! $ids || ! taxonomy_exists( self::TAX ) ) {
			return $out;
		}
		foreach ( array_chunk( array_map( 'intval', $ids ), 2000 ) as $chunk ) {
			$sql = "SELECT tr.object_id, t.name FROM {$wpdb->term_relationships} tr
				JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = %s
				JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
				WHERE tr.object_id IN (" . implode( ',', $chunk ) . ') ORDER BY tr.object_id, t.term_id';
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( $sql, self::TAX ), ARRAY_N ) as $r ) { // phpcs:ignore
				$out[ (int) $r[0] ][] = html_entity_decode( (string) $r[1], ENT_QUOTES, 'UTF-8' );
			}
		}
		return $out;
	}

	/** Premier code de module (M101…) trouvé dans des noms : array( code, nom ). */
	private static function code_in( $names ) {
		foreach ( (array) $names as $n ) {
			if ( preg_match( '/\bM\d{3}\b/u', (string) $n, $m ) ) {
				return array( $m[0], (string) $n );
			}
		}
		return array( '', '' );
	}

	/** Module de la banque, créé (titre du cours Sensei, année d'après le code) s'il n'existe pas encore. */
	private static function module_or_create( $code ) {
		global $wpdb;
		$m = LB_API::module( $code );
		if ( $m ) {
			return $m;
		}
		$course = (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_title FROM {$wpdb->posts} WHERE post_type = 'course' AND post_status IN ('publish','private','draft') AND post_title LIKE %s ORDER BY ID LIMIT 1", $wpdb->esc_like( $code ) . '%' ) ); // phpcs:ignore
		$titre  = trim( preg_replace( '/^' . preg_quote( $code, '/' ) . '\s*[–\-:|]*\s*/u', '', html_entity_decode( $course, ENT_QUOTES, 'UTF-8' ) ) );
		$n      = (int) substr( $code, 1, 1 );
		$d2     = (array) include LB_DIR . 'includes/domaine2.php';
		LB_DB::put_module(
			array(
				'code'        => $code,
				'titre'       => $titre ? $titre : $code,
				'annee'       => $n <= 3 ? '1' : ( $n <= 5 ? '2' : '3' ),
				'orientation' => 'tc',
				'domaine'     => $d2[ $code ] ?? '',
			),
			false
		);
		LB_API::flush();
		return (array) LB_API::module( $code );
	}

	/** Module tiré du cours du quiz de la question (meta Sensei _quiz_id → leçon → cours). */
	private static function module_from_course( $id ) {
		foreach ( (array) get_post_meta( $id, '_quiz_id' ) as $quiz ) {
			$lesson = (int) get_post_meta( (int) $quiz, '_quiz_lesson', true );
			$course = $lesson ? (int) get_post_meta( $lesson, '_lesson_course', true ) : 0;
			if ( $course && preg_match( '/\bM\d{3}\b/u', get_the_title( $course ), $m ) ) {
				return $m[0];
			}
		}
		return '';
	}

	/**
	 * Lignes à ajouter pour de nouvelles questions Sensei.
	 *
	 * @return array( lignes, sans_module (id), restaurées (nombre) )
	 */
	private static function build_rows( $ids, $cats, $titles ) {
		global $wpdb;
		$tq      = LB_DB::t( 'questions' );
		$archive = (array) get_option( self::ARCHIVE, array() );
		// Catégorie déjà connue → module et charge les plus fréquents (ex. « 4.1 Proportionnalité directe » → MATH-APP).
		$catmod = array();
		$catch  = array();
		foreach ( (array) $wpdb->get_results( "SELECT categorie, module, charge, COUNT(*) AS n FROM $tq WHERE categorie <> '' AND charge > 0 GROUP BY categorie, module, charge ORDER BY n DESC", ARRAY_A ) as $r ) { // phpcs:ignore
			$catmod[ $r['categorie'] ] = $catmod[ $r['categorie'] ] ?? $r['module'];
			$catch[ $r['categorie'] ]  = $catch[ $r['categorie'] ] ?? (int) $r['charge'];
		}
		$modch = array();
		foreach ( (array) $wpdb->get_results( "SELECT module, charge, COUNT(*) AS n FROM $tq WHERE charge > 0 GROUP BY module, charge ORDER BY n DESC", ARRAY_A ) as $r ) { // phpcs:ignore
			$modch[ $r['module'] ] = $modch[ $r['module'] ] ?? (int) $r['charge'];
		}
		$rows     = array();
		$nomod    = array();
		$restored = 0;
		foreach ( $ids as $id ) {
			$id    = (int) $id;
			$names = $cats[ $id ] ?? array();
			if ( isset( $archive[ $id ] ) ) {
				// Question restaurée : son ancien classement revient.
				$r          = (array) $archive[ $id ];
				$r['titre'] = $titles[ $id ] ?? ( $r['titre'] ?? '' );
				$rows[]     = $r;
				unset( $archive[ $id ] );
				++$restored;
				continue;
			}
			list( $code, $cat ) = self::code_in( $names );
			if ( ! $code ) {
				foreach ( $names as $n ) {
					if ( isset( $catmod[ $n ] ) ) {
						$code = $catmod[ $n ];
						$cat  = $n;
						break;
					}
				}
			}
			if ( ! $code ) {
				$code = self::module_from_course( $id );
				$cat  = $names[0] ?? '';
			}
			if ( ! $code ) {
				$nomod[] = $id;
				continue;
			}
			$m      = 0 === strpos( $code, 'MATH' ) ? (array) LB_API::module( $code ) : self::module_or_create( $code );
			$maths  = 0 === strpos( $code, 'MATH' ) || preg_match( '/math/i', (string) $cat );
			$rows[] = array(
				'question_id'   => $id,
				'source'        => 'sensei',
				'module'        => $code,
				'domaine'       => $maths ? 'maths' : ( $m['domaine'] ?? '' ),
				'charge'        => $catch[ $cat ] ?? ( $modch[ $code ] ?? 2 ),
				'statut'        => 'propose',
				'titre'         => $titles[ $id ] ?? '',
				'categorie'     => $cat ? $cat : ( $names[0] ?? '' ),
				'justification' => 'Ajoutée depuis Sensei le ' . wp_date( 'd.m.Y' ) . ' (charge proposée)',
			);
		}
		if ( $restored ) {
			update_option( self::ARCHIVE, $archive, false );
		}
		return array( $rows, $nomod, $restored );
	}

	/** Mot-clé « nouvelle-sensei » sur les questions ajoutées (pas les restaurées), pour les retrouver et les classer. */
	private static function tag_new( $rows ) {
		global $wpdb;
		foreach ( $rows as $r ) {
			if ( ! empty( $r['justification'] ) && 0 === strpos( $r['justification'], 'Ajoutée depuis Sensei' ) ) {
				$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . LB_DB::t( 'motscles' ) . ' (question_id, mot) VALUES (%d, %s)', $r['question_id'], 'nouvelle-sensei' ) ); // phpcs:ignore
			}
		}
	}

	/** Retire des questions de la banque en gardant leur classement de côté (statistiques gardées). */
	private static function archive( $ids ) {
		global $wpdb;
		$ids = array_filter( array_map( 'intval', (array) $ids ) );
		if ( ! $ids ) {
			return;
		}
		$tq      = LB_DB::t( 'questions' );
		$archive = (array) get_option( self::ARCHIVE, array() );
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$in = implode( ',', $chunk );
			foreach ( (array) $wpdb->get_results( "SELECT question_id, source, module, domaine, charge, statut, contexte, doublon_de, categorie, justification FROM $tq WHERE source = 'sensei' AND question_id IN ($in)", ARRAY_A ) as $r ) { // phpcs:ignore
				$archive[ (int) $r['question_id'] ] = $r;
			}
			$wpdb->query( "DELETE FROM $tq WHERE source = 'sensei' AND question_id IN ($in)" ); // phpcs:ignore
			$wpdb->query( 'DELETE FROM ' . LB_DB::t( 'ecarts' ) . " WHERE question_id IN ($in)" ); // phpcs:ignore
			$wpdb->query( 'DELETE FROM ' . LB_Store::t() . " WHERE question_id IN ($in)" ); // phpcs:ignore
		}
		if ( count( $archive ) > 5000 ) {
			$archive = array_slice( $archive, -5000, null, true );
		}
		update_option( self::ARCHIVE, $archive, false );
	}

	/* ---------- Listes d'exclusion (includes/exclusions.php) ---------- */

	public static function lists() {
		$f = LB_DIR . 'includes/exclusions.php';
		return file_exists( $f ) ? (array) include $f : array();
	}

	/** Numéros de questions d'une liste (questions nommées + questions des quiz du module indiqué). */
	private static function list_ids( $l ) {
		global $wpdb;
		$ids = array_map( 'intval', (array) ( $l['questions'] ?? array() ) );
		foreach ( (array) ( $l['quiz'] ?? array() ) as $quiz => $module ) {
			$q = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_quiz_id' AND meta_value = %s", (string) $quiz ) ) ); // phpcs:ignore
			if ( $q ) {
				// Seulement les questions classées dans ce module : une question partagée avec un autre module reste.
				$ids = array_merge( $ids, array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT question_id FROM ' . LB_DB::t( 'questions' ) . ' WHERE module = %s AND question_id IN (' . implode( ',', $q ) . ')', $module ) ) ) ); // phpcs:ignore
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Écarte les questions des listes : statut « exclue », justification et mot-clé de la liste.
	 * Sans $only : chaque liste n'est appliquée qu'une fois (une question remise en jeu à la main le reste).
	 * Avec $only : seulement ces questions (nouvelles ou restaurées), toutes listes confondues.
	 *
	 * @return int Questions écartées.
	 */
	public static function apply_lists( $only = null, $force = false ) {
		global $wpdb;
		$done = (array) get_option( self::LISTS, array() );
		$tq   = LB_DB::t( 'questions' );
		$n    = 0;
		foreach ( self::lists() as $key => $l ) {
			if ( null === $only && ! $force && isset( $done[ $key ] ) ) {
				continue;
			}
			$ids = self::list_ids( $l );
			if ( null !== $only ) {
				$ids = array_values( array_intersect( $ids, array_map( 'intval', (array) $only ) ) );
			}
			if ( ! $ids ) {
				if ( null === $only ) {
					$done[ $key ] = 0;
				}
				continue;
			}
			$in   = implode( ',', $ids );
			$why  = mb_substr( (string) $l['justification'], 0, 255 );
			$hit  = array_map( 'intval', (array) $wpdb->get_col( "SELECT question_id FROM $tq WHERE source = 'sensei' AND question_id IN ($in)" ) ); // phpcs:ignore
			$wpdb->query( $wpdb->prepare( "UPDATE $tq SET statut = 'exclu', justification = %s, maj = %s WHERE source = 'sensei' AND question_id IN ($in)", $why, current_time( 'mysql', true ) ) ); // phpcs:ignore
			foreach ( $hit as $id ) {
				$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . LB_DB::t( 'motscles' ) . ' (question_id, mot) VALUES (%d, %s)', $id, $l['mot'] ) ); // phpcs:ignore
			}
			$n += count( $hit );
			if ( null === $only ) {
				$done[ $key ] = count( $hit );
			}
		}
		update_option( self::LISTS, $done, false );
		LB_API::flush();
		return $n;
	}
}
