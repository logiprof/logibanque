<?php
/**
 * Interface pour les jeux : modules, sélection des questions, tirage, comptage, statistiques.
 *
 * Critères acceptés par pool(), draw() et matrix() (tous facultatifs) :
 *   annees       array|string  années des modules : array( '1', '2' ) ou « 1,2 » (vide = toutes)
 *   orientations array         orientations des modules : tc, stockage… (vide = toutes)
 *   semestres    array|string  semestres des modules, 1 à 6 (1.8.0 ; vide = tous)
 *   formations   array|string  cfc, afp (1.8.1 ; vide = toutes ; un module sans formation compte comme CFC)
 *   maths        bool          inclure les modules communs aux 3 années (année « all »), défaut true
 *   modules      array         seulement ces modules
 *   domaine      string|array  domaine(s) de la question
 *   domaine_map  array         module => domaine : domaine imposé par le jeu pour ces modules (couleurs d'une partie)
 *   charge       int|array     charge(s) 1 à 4
 *   mots         array         au moins un de ces mots-clés
 *   source       string        sensei ou banque (vide = les deux)
 *   contexte     bool          inclure les questions qui demandent un document de contexte, défaut false
 *   revoir       bool          inclure les questions « à revoir », défaut true
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LB_API {

	private static $modules = null;

	/* ---------- Modules ---------- */

	public static function all_modules() {
		global $wpdb;
		if ( null === self::$modules ) {
			self::$modules = array();
			foreach ( (array) $wpdb->get_results( 'SELECT * FROM ' . LB_DB::t( 'modules' ) . ' ORDER BY code', ARRAY_A ) as $m ) { // phpcs:ignore
				self::$modules[ $m['code'] ] = $m;
			}
		}
		return self::$modules;
	}

	public static function flush() {
		self::$modules = null;
	}

	/** Titre d'un module dans une langue (le français si la traduction manque). */
	public static function module_title( $m, $lang = 'fr' ) {
		$m = is_array( $m ) ? $m : (array) self::module( (string) $m );
		if ( in_array( $lang, array( 'de', 'it' ), true ) && ! empty( $m[ 'titre_' . $lang ] ) ) {
			return (string) $m[ 'titre_' . $lang ];
		}
		return (string) ( $m['titre'] ?? '' );
	}

	public static function module( $code ) {
		$all = self::all_modules();
		return $all[ $code ] ?? null;
	}

	public static function modules( $f = array() ) {
		$years = isset( $f['annees'] ) ? self::years( $f['annees'] ) : array();
		$or    = array_filter( array_map( 'sanitize_key', (array) ( $f['orientations'] ?? array() ) ) );
		$fo    = array_filter( array_map( 'sanitize_key', is_array( $f['formations'] ?? null ) ? $f['formations'] : explode( ',', (string) ( $f['formations'] ?? '' ) ) ) );
		$se    = array_filter( array_map( array( 'LB_DB', 'clean_semestre' ), is_array( $f['semestres'] ?? null ) ? $f['semestres'] : explode( ',', (string) ( $f['semestres'] ?? '' ) ) ) );
		$maths = ! isset( $f['maths'] ) || $f['maths'];
		$out   = array();
		foreach ( self::all_modules() as $m ) {
			if ( ( $f['actifs'] ?? true ) && ! (int) $m['actif'] ) {
				continue;
			}
			if ( 'all' === $m['annee'] ) {
				if ( ! $maths ) {
					continue;
				}
			} elseif ( ( $years && ! in_array( $m['annee'], $years, true ) ) || ( $or && ! in_array( $m['orientation'], $or, true ) ) || ( $se && ! in_array( (string) ( $m['semestre'] ?? '' ), $se, true ) ) ) {
				continue;
			}
			if ( $fo && ! array_intersect( $fo, explode( ',', '' !== (string) ( $m['formation'] ?? '' ) ? (string) $m['formation'] : 'cfc' ) ) ) {
				continue; // 1.8.1 · formation vide = CFC
			}
			if ( ! empty( $f['domaine'] ) && $m['domaine'] !== $f['domaine'] ) {
				continue;
			}
			$out[ $m['code'] ] = $m;
		}
		return $out;
	}

	/** « 1,2 » ou array → array( '1', '2' ). */
	public static function years( $v ) {
		$v = is_array( $v ) ? $v : explode( ',', (string) $v );
		return array_values( array_intersect( array( '1', '2', '3' ), array_map( 'trim', array_map( 'strval', $v ) ) ) );
	}

	/* ---------- Sélection ---------- */

	private static function in_list( $vals ) {
		global $wpdb;
		$vals = array_values( array_unique( array_map( 'strval', (array) $vals ) ) );
		if ( ! $vals ) {
			return "('')";
		}
		return '(' . implode( ',', array_map( function ( $v ) use ( $wpdb ) { return $wpdb->prepare( '%s', $v ); }, $vals ) ) . ')';
	}

	/**
	 * Condition SQL : la question n'est pas à la corbeille (ni en brouillon) dans Sensei ou dans l'éditeur de LogiQ.
	 * Une question dont l'article n'existe plus (Sensei supprimé) reste jouable : la banque a sa propre copie.
	 *
	 * @param string $alias Alias de la table des questions.
	 */
	public static function jouable_sql( $alias = 'q' ) {
		global $wpdb;
		$a = preg_replace( '/[^a-z0-9_]/i', '', $alias );
		return "NOT EXISTS (SELECT 1 FROM {$wpdb->posts} lbp WHERE lbp.ID = $a.question_id AND lbp.post_type IN ('question','" . LB_Content::CPT . "') AND lbp.post_status <> 'publish')";
	}

	/** Conditions SQL (alias q = questions) pour des critères, hors domaine et charge. */
	private static function where( $c, $with_domaine = true ) {
		global $wpdb;
		// La banque ne contient que les questions présentes dans Sensei à la dernière comparaison (et les questions propres publiées).
		$w   = array( "q.statut <> 'exclu'", 'q.doublon_de = 0', self::jouable_sql( 'q' ) );
		if ( empty( $c['contexte'] ) ) {
			$w[] = 'q.contexte = 0';
		}
		if ( isset( $c['revoir'] ) && ! $c['revoir'] ) {
			$w[] = "q.statut <> 'a_revoir'";
		}
		if ( ! empty( $c['source'] ) && in_array( $c['source'], array( 'sensei', 'banque' ), true ) ) {
			$w[] = $wpdb->prepare( 'q.source = %s', $c['source'] );
		}
		// Modules permis par l'année, l'orientation, les maths et le choix précis.
		$mods = array_keys( self::modules( array_diff_key( $c, array( 'domaine' => 1 ) ) ) ); // le domaine filtre les questions, pas les modules
		if ( ! empty( $c['modules'] ) ) {
			$mods = array_values( array_intersect( $mods, array_map( 'strval', (array) $c['modules'] ) ) );
		}
		$w[] = 'q.module IN ' . self::in_list( $mods );
		if ( ! empty( $c['charge'] ) ) {
			$w[] = 'q.charge IN (' . implode( ',', array_map( 'intval', (array) $c['charge'] ) ) . ')';
		}
		if ( ! empty( $c['mots'] ) ) {
			$mots = array_filter( array_map( 'strval', (array) $c['mots'] ) );
			if ( $mots ) {
				$w[] = 'q.question_id IN (SELECT question_id FROM ' . LB_DB::t( 'motscles' ) . ' WHERE mot IN ' . self::in_list( array_map( 'mb_strtolower', $mots ) ) . ')';
			}
		}
		if ( $with_domaine && ! empty( $c['domaine'] ) ) {
			$doms = (array) $c['domaine'];
			$map  = (array) ( $c['domaine_map'] ?? array() );
			if ( $map ) {
				// Le jeu impose le domaine de certains modules ; les autres gardent celui de la question.
				$here = array_keys( array_filter( $map, function ( $d ) use ( $doms ) { return in_array( $d, $doms, true ); } ) );
				$w[]  = '(q.module IN ' . self::in_list( $here ) . ' OR (q.module NOT IN ' . self::in_list( array_keys( $map ) ) . ' AND q.domaine IN ' . self::in_list( $doms ) . '))';
			} else {
				$w[] = 'q.domaine IN ' . self::in_list( $doms );
			}
		}
		return implode( ' AND ', $w );
	}

	public static function pool( $c = array() ) {
		global $wpdb;
		return array_map( 'intval', (array) $wpdb->get_col( 'SELECT q.question_id FROM ' . LB_DB::t( 'questions' ) . ' q WHERE ' . self::where( $c ) ) ); // phpcs:ignore
	}

	public static function draw( $c = array(), $exclude = array() ) {
		global $wpdb;
		$w  = self::where( $c );
		$ex = array_filter( array_map( 'intval', (array) $exclude ) );
		if ( $ex ) {
			$w .= ' AND q.question_id NOT IN (' . implode( ',', $ex ) . ')';
		}
		$n = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . LB_DB::t( 'questions' ) . " q WHERE $w" ); // phpcs:ignore
		if ( ! $n ) {
			return 0;
		}
		return (int) $wpdb->get_var( 'SELECT q.question_id FROM ' . LB_DB::t( 'questions' ) . " q WHERE $w ORDER BY q.question_id LIMIT 1 OFFSET " . wp_rand( 0, $n - 1 ) ); // phpcs:ignore
	}

	/** Nombre de questions par domaine (domaine imposé par domaine_map le cas échéant) et par charge 1 à 4. */
	public static function matrix( $c = array() ) {
		global $wpdb;
		$out = array();
		foreach ( array_keys( lb_domaines() ) as $d ) {
			$out[ $d ] = array( 1 => 0, 2 => 0, 3 => 0, 4 => 0 );
		}
		$map  = (array) ( $c['domaine_map'] ?? array() );
		$rows = $wpdb->get_results( 'SELECT q.module, q.domaine, q.charge, COUNT(*) AS n FROM ' . LB_DB::t( 'questions' ) . ' q WHERE ' . self::where( $c, false ) . ' GROUP BY q.module, q.domaine, q.charge', ARRAY_A ); // phpcs:ignore
		foreach ( (array) $rows as $r ) {
			$d = $map[ $r['module'] ] ?? $r['domaine'];
			$k = (int) $r['charge'];
			if ( isset( $out[ $d ][ $k ] ) ) {
				$out[ $d ][ $k ] += (int) $r['n'];
			}
		}
		return $out;
	}

	public static function row( $id ) {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . LB_DB::t( 'questions' ) . ' WHERE question_id = %d', $id ), ARRAY_A ); // phpcs:ignore
		return $r ? $r : null;
	}

	/* ---------- Statistiques communes ---------- */

	public static function record( $id, $jeu, $juste = null ) {
		global $wpdb;
		$t   = LB_DB::t( 'stats' );
		$jeu = sanitize_key( $jeu );
		if ( ! $id || '' === $jeu ) {
			return;
		}
		$now = current_time( 'mysql', true );
		$cur = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE question_id = %d AND jeu = %s", $id, $jeu ), ARRAY_A ); // phpcs:ignore
		if ( ! $cur ) {
			$wpdb->insert( $t, array( 'question_id' => $id, 'jeu' => $jeu, 'vues' => 0, 'justes' => 0, 'faux' => 0, 'dernier' => $now ) );
		}
		if ( null === $juste ) {
			$wpdb->query( $wpdb->prepare( "UPDATE $t SET vues = vues + 1, dernier = %s WHERE question_id = %d AND jeu = %s", $now, $id, $jeu ) ); // phpcs:ignore
		} else {
			$col = $juste ? 'justes' : 'faux';
			$wpdb->query( $wpdb->prepare( "UPDATE $t SET $col = $col + 1, dernier = %s WHERE question_id = %d AND jeu = %s", $now, $id, $jeu ) ); // phpcs:ignore
		}
	}

	/** Totaux par question (tous jeux) : question_id => array( vues, justes, faux ). */
	public static function stats( $ids = null ) {
		global $wpdb;
		$w = '';
		if ( is_array( $ids ) ) {
			$w = $ids ? ' WHERE question_id IN (' . implode( ',', array_map( 'intval', $ids ) ) . ')' : ' WHERE 1=0';
		}
		$out = array();
		foreach ( (array) $wpdb->get_results( 'SELECT question_id, SUM(vues) v, SUM(justes) j, SUM(faux) f FROM ' . LB_DB::t( 'stats' ) . $w . ' GROUP BY question_id', ARRAY_A ) as $r ) { // phpcs:ignore
			$out[ (int) $r['question_id'] ] = array( 'vues' => (int) $r['v'], 'justes' => (int) $r['j'], 'faux' => (int) $r['f'] );
		}
		return $out;
	}
}
