<?php
/**
 * Administration de la banque (administrateurs) : questions, modules, écarts, statistiques, import et export.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LB_Admin {

	const PER_PAGE = 50;

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		// Écrans des questions propres : menu LogiQ ouvert.
		add_filter(
			'parent_file',
			function ( $f ) {
				$s = get_current_screen();
				if ( 'lb-traduction' === ( $_GET['page'] ?? '' ) ) { // phpcs:ignore
					return 'logibanque';
				}
				return $s && LB_Content::CPT === $s->post_type ? 'logibanque' : $f;
			}
		);
		add_filter(
			'submenu_file',
			function ( $f ) {
				$s = get_current_screen();
				if ( 'lb-traduction' === ( $_GET['page'] ?? '' ) ) { // phpcs:ignore
					return 'lb-traductions';
				}
				if ( $s && LB_Content::CPT === $s->post_type ) {
					return 'post' === $s->base && 'add' === $s->action ? 'post-new.php?post_type=' . LB_Content::CPT : 'edit.php?post_type=' . LB_Content::CPT;
				}
				return $f;
			}
		);
		foreach ( array( 'lb_save_questions', 'lb_bulk', 'lb_save_modules', 'lb_ecart', 'lb_ecarts_all', 'lb_apply_charges', 'lb_import_sensei', 'lb_sync_freq', 'lb_source', 'lb_import_csv', 'lb_export_csv', 'lb_merge' ) as $a ) {
			add_action( 'admin_post_' . $a, array( __CLASS__, str_replace( 'lb_', 'do_', $a ) ) );
		}
	}

	public static function menu() {
		$icon = 'data:image/svg+xml;base64,' . base64_encode( '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path fill="black" d="M4 2h9a2 2 0 0 1 2 2v1H6a2 2 0 0 0-2 2v9a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2zm3 4h9a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2zm4.6 2.6c-1.5 0-2.4.8-2.5 2h1.6c.1-.5.4-.8.9-.8s.8.3.8.7c0 .4-.2.6-.8 1-.6.4-.9.8-.8 1.6v.4h1.5v-.3c0-.4.2-.6.8-1 .6-.4 1-.9 1-1.7 0-1.2-1-1.9-2.5-1.9zm-.1 6a.9.9 0 1 0 0 1.8.9.9 0 0 0 0-1.8z"/></svg>' ); // phpcs:ignore
		$cap  = 'manage_options';
		add_menu_page( 'LogiQ', 'LogiQ', $cap, 'logibanque', array( __CLASS__, 'page_questions' ), $icon, 57 );
		add_submenu_page( 'logibanque', 'Questions de la banque', 'Questions', $cap, 'logibanque', array( __CLASS__, 'page_questions' ) );
		add_submenu_page( 'logibanque', 'Questions propres', 'Questions propres', $cap, 'edit.php?post_type=' . LB_Content::CPT );
		add_submenu_page( 'logibanque', 'Nouvelle question', 'Nouvelle question', $cap, 'post-new.php?post_type=' . LB_Content::CPT );
		add_submenu_page( 'logibanque', 'Modules', 'Modules', $cap, 'lb-modules', array( __CLASS__, 'page_modules' ) );
		$n = self::ecarts_count();
		add_submenu_page( 'logibanque', 'Écarts LogiTour / LogiPoly', 'Écarts' . ( $n ? ' <span class="awaiting-mod">' . $n . '</span>' : '' ), $cap, 'lb-ecarts', array( __CLASS__, 'page_ecarts' ) );
		$todo = LB_Store::counts();
		$nr   = (int) ( $todo['de']['erreur'] ?? 0 ) + (int) ( $todo['it']['erreur'] ?? 0 );
		$np   = LB_Store::outdated_count();
		add_submenu_page( 'logibanque', 'Traductions', 'Traductions' . ( $nr + $np ? ' <span class="awaiting-mod" title="' . esc_attr( trim( ( $nr ? $nr . ' en erreur ' : '' ) . ( $np ? $np . ' à retraduire (français modifié)' : '' ) ) ) . '">' . number_format_i18n( $nr + $np ) . '</span>' : '' ), $cap, 'lb-traductions', array( 'LB_Admin_Trad', 'page' ) );
		add_submenu_page( 'options.php', 'Relire une traduction', 'Relire une traduction', $cap, 'lb-traduction', array( 'LB_Admin_Trad', 'page_one' ) );
		add_submenu_page( 'logibanque', 'Statistiques', 'Statistiques', $cap, 'lb-stats', array( __CLASS__, 'page_stats' ) );
		add_submenu_page( 'logibanque', 'Importer et exporter', 'Importer / exporter', $cap, 'lb-import', array( __CLASS__, 'page_import' ) );
	}

	public static function assets( $hook ) {
		$screen = get_current_screen();
		if ( false === strpos( (string) $hook, 'logibanque' ) && false === strpos( (string) $hook, 'lb-' ) && ! ( $screen && LB_Content::CPT === $screen->post_type ) ) {
			return;
		}
		wp_enqueue_style( 'logibanque-admin', LB_URL . 'assets/admin.css', array(), LB_VERSION );
		if ( $screen && LB_Content::CPT === $screen->post_type ) {
			wp_enqueue_media();
		}
		wp_enqueue_script( 'logibanque-admin', LB_URL . 'assets/admin.js', array(), LB_VERSION, true );
	}

	public static function check( $action ) {
		if ( ! lb_can_manage() ) {
			wp_die( 'La banque de questions est réservée aux administrateurs.', 'LogiQ', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
	}

	public static function back( $page, $msg, $args = array() ) {
		wp_safe_redirect( add_query_arg( array_merge( $args, array( 'page' => $page, 'lb_msg' => rawurlencode( $msg ) ) ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function header( $title, $sub = "" ) {
		echo '<div class="wrap lb-wrap"><div class="lb-band"><img src="' . esc_url( LB_URL . 'assets/icone.svg' ) . '" alt="" width="44" height="44"><div><h1>' . esc_html( $title ) . '</h1>' . ( $sub ? '<p>' . esc_html( $sub ) . '</p>' : '' ) . '</div></div><hr class="wp-header-end">';
		if ( ! empty( $_GET['lb_msg'] ) ) { // phpcs:ignore
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( wp_unslash( $_GET['lb_msg'] ) ) . '</p></div>'; // phpcs:ignore
		}
		if ( ! lb_can_manage() ) {
			echo '<div class="notice notice-error"><p>La banque de questions est réservée aux administrateurs.</p></div></div>';
			return false;
		}
		$old = LB_Store::outdated_count();
		if ( $old && 'perime' !== ( $_GET['etat'] ?? '' ) ) { // phpcs:ignore
			echo '<div class="notice notice-warning"><p><b>' . sprintf( _n( '%s question modifiée en français :', '%s questions modifiées en français :', $old ), number_format_i18n( $old ) ) . '</b> la traduction en allemand et en italien doit aussi être refaite (en attendant, les jeux affichent ces questions en français). <a href="' . esc_url( admin_url( 'admin.php?page=lb-traductions&etat=perime' ) ) . '">Voir les questions à retraduire</a></p></div>';
		}
		return true;
	}

	public static function select( $name, $options, $value, $extra = "" ) {
		$h = '<select name="' . esc_attr( $name ) . '" ' . $extra . '>';
		foreach ( $options as $k => $l ) {
			$h .= '<option value="' . esc_attr( $k ) . '"' . selected( (string) $value, (string) $k, false ) . '>' . esc_html( $l ) . '</option>';
		}
		return $h . '</select>';
	}

	private static function domaine_options( $empty = '—' ) {
		$o = array( '' => $empty );
		foreach ( lb_domaines() as $k => $d ) {
			$o[ $k ] = $d['label'];
		}
		return $o;
	}

	/** 1.8.1 · Formations d'un module (vide = CFC). */
	private static function formations() {
		return array( '' => 'CFC', 'afp' => 'AFP', 'cfc,afp' => 'CFC et AFP' );
	}

	/** 1.8.0 · Semestres des modules. */
	private static function semestres() {
		return array( '' => '—', '1' => 'Semestre 1', '2' => 'Semestre 2', '3' => 'Semestre 3', '4' => 'Semestre 4', '5' => 'Semestre 5', '6' => 'Semestre 6' );
	}

	private static function years() {
		return array( '1' => '1re année', '2' => '2e année', '3' => '3e année', 'all' => 'Toutes (maths)' );
	}

	/* ================================================================== *
	 * Questions
	 * ================================================================== */

	private static function filters() {
		$g = wp_unslash( $_GET ); // phpcs:ignore
		return array(
			's'       => sanitize_text_field( $g['s'] ?? '' ),
			'annee'   => sanitize_key( $g['annee'] ?? '' ),
			'module'  => strtoupper( sanitize_text_field( $g['module'] ?? '' ) ),
			'domaine' => LB_DB::clean_domaine( $g['domaine'] ?? '' ),
			'charge'  => (int) ( $g['charge'] ?? 0 ),
			'statut'  => sanitize_key( $g['statut'] ?? '' ),
			'mot'     => mb_strtolower( sanitize_text_field( $g['mot'] ?? '' ) ),
			'source'  => sanitize_key( $g['source'] ?? '' ),
			'trad'    => sanitize_key( $g['trad'] ?? '' ),
			'paged'   => max( 1, (int) ( $g['paged'] ?? 1 ) ),
		);
	}

	public static function page_questions() {
		global $wpdb;
		$tot = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . LB_DB::t( 'questions' ) ); // phpcs:ignore
		if ( ! self::header( 'Questions de la banque', number_format_i18n( $tot ) . ' questions partagées par tous les jeux de LogiProf' ) ) {
			return;
		}
		$f     = self::filters();
		$tq    = LB_DB::t( 'questions' );
		$tm    = LB_DB::t( 'modules' );
		$where = array( '1=1' );
		if ( $f['s'] ) {
			$where[] = is_numeric( $f['s'] ) ? $wpdb->prepare( 'q.question_id = %d', $f['s'] ) : $wpdb->prepare( '(q.titre LIKE %s OR q.categorie LIKE %s)', '%' . $wpdb->esc_like( $f['s'] ) . '%', '%' . $wpdb->esc_like( $f['s'] ) . '%' );
		}
		if ( $f['annee'] ) {
			$where[] = $wpdb->prepare( 'm.annee = %s', $f['annee'] );
		}
		if ( $f['module'] ) {
			$where[] = $wpdb->prepare( 'q.module = %s', $f['module'] );
		}
		if ( $f['domaine'] ) {
			$where[] = $wpdb->prepare( 'q.domaine = %s', $f['domaine'] );
		}
		if ( $f['charge'] ) {
			$where[] = $wpdb->prepare( 'q.charge = %d', $f['charge'] );
		}
		if ( $f['statut'] ) {
			$where[] = 'doublon' === $f['statut'] ? 'q.doublon_de > 0' : $wpdb->prepare( 'q.statut = %s', $f['statut'] );
		}
		if ( $f['source'] ) {
			$where[] = $wpdb->prepare( 'q.source = %s', $f['source'] );
		}
		if ( $f['mot'] ) {
			$where[] = $wpdb->prepare( 'q.question_id IN (SELECT question_id FROM ' . LB_DB::t( 'motscles' ) . ' WHERE mot = %s)', $f['mot'] ); // phpcs:ignore
		}
		if ( $f['trad'] ) {
			$where[] = self::trad_where( $f['trad'] );
		}
		$w     = implode( ' AND ', $where );
		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $tq q LEFT JOIN $tm m ON m.code = q.module WHERE $w" ); // phpcs:ignore
		$pages = max( 1, (int) ceil( $count / self::PER_PAGE ) );
		$f['paged'] = min( $f['paged'], $pages );
		$rows  = (array) $wpdb->get_results( "SELECT q.* FROM $tq q LEFT JOIN $tm m ON m.code = q.module WHERE $w ORDER BY q.module, q.charge, q.question_id LIMIT " . self::PER_PAGE . ' OFFSET ' . ( ( $f['paged'] - 1 ) * self::PER_PAGE ), ARRAY_A ); // phpcs:ignore
		$ids   = array_map( 'intval', wp_list_pluck( $rows, 'question_id' ) );
		$stats = LB_API::stats( $ids );
		$trads = LB_Store::states( $ids );
		$mots  = array();
		if ( $ids ) {
			foreach ( (array) $wpdb->get_results( 'SELECT question_id, mot FROM ' . LB_DB::t( 'motscles' ) . ' WHERE question_id IN (' . implode( ',', $ids ) . ') ORDER BY mot', ARRAY_A ) as $r ) { // phpcs:ignore
				$mots[ (int) $r['question_id'] ][] = $r['mot'];
			}
		}
		$modules = LB_API::all_modules();

		// Filtres.
		echo '<form method="get" class="lb-filters"><input type="hidden" name="page" value="logibanque">';
		echo '<input type="search" name="s" value="' . esc_attr( $f['s'] ) . '" placeholder="Texte ou n° de question" aria-label="Chercher">';
		echo self::select( 'annee', array( '' => 'Toutes les années' ) + self::years(), $f['annee'], 'aria-label="Année"' ); // phpcs:ignore
		$mo = array( '' => 'Tous les modules' );
		foreach ( $modules as $m ) {
			$mo[ $m['code'] ] = $m['code'] . ' ' . $m['titre'];
		}
		echo self::select( 'module', $mo, $f['module'], 'aria-label="Module"' ); // phpcs:ignore
		echo self::select( 'domaine', self::domaine_options( 'Tous les domaines' ), $f['domaine'], 'aria-label="Domaine"' ); // phpcs:ignore
		echo self::select( 'charge', array( '0' => 'Toutes les charges', '1' => 'Charge 1', '2' => 'Charge 2', '3' => 'Charge 3', '4' => 'Charge 4' ), (string) $f['charge'], 'aria-label="Charge"' ); // phpcs:ignore
		echo self::select( 'statut', array( '' => 'Tous les statuts' ) + lb_statuts() + array( 'doublon' => 'Doublons' ), $f['statut'], 'aria-label="Statut"' ); // phpcs:ignore
		echo self::select( 'source', array( '' => 'Sensei et propres', 'sensei' => 'Sensei', 'banque' => 'Questions propres' ), $f['source'], 'aria-label="Source"' ); // phpcs:ignore
		echo '<input type="text" name="mot" value="' . esc_attr( $f['mot'] ) . '" placeholder="Mot-clé" aria-label="Mot-clé" list="lb-mots">';
		echo self::select( 'trad', array( '' => 'Toutes les traductions', 'auto' => 'Traductions à relire', 'a_faire' => 'Traductions à faire', 'erreur' => 'Traductions en erreur', 'relue' => 'Traductions relues' ), $f['trad'], 'aria-label="Traductions"' ); // phpcs:ignore
		echo '<button class="button">Filtrer</button> <a class="button-link" href="' . esc_url( admin_url( 'admin.php?page=logibanque' ) ) . '">Effacer</a></form>';
		echo '<datalist id="lb-mots">';
		foreach ( (array) $wpdb->get_col( 'SELECT DISTINCT mot FROM ' . LB_DB::t( 'motscles' ) . ' ORDER BY mot LIMIT 300' ) as $m ) { // phpcs:ignore
			echo '<option value="' . esc_attr( $m ) . '">';
		}
		echo '</datalist>';

		echo '<p class="lb-count"><strong>' . number_format_i18n( $count ) . '</strong> question' . ( $count > 1 ? 's' : '' ) . ( $count !== $tot ? ' pour ces filtres' : '' ) . ' · page ' . (int) $f['paged'] . ' sur ' . (int) $pages . ' · <a href="' . esc_url( admin_url( 'post-new.php?post_type=' . LB_Content::CPT ) ) . '">Nouvelle question propre</a></p>';
		if ( ! $rows ) {
			echo '<p>Aucune question.</p></div>';
			return;
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="lb-qform">';
		wp_nonce_field( 'lb_save_questions' );
		echo '<input type="hidden" name="action" value="lb_save_questions"><input type="hidden" name="back" value="' . esc_attr( wp_unslash( $_SERVER['QUERY_STRING'] ?? '' ) ) . '">'; // phpcs:ignore
		echo '<div class="lb-bulk"><label><input type="checkbox" id="lb-all"> Tout cocher</label> <span>Pour les questions cochées :</span> ';
		echo self::select( 'bulk_action', array( '' => 'Choisir…', 'valide' => 'Statut : validée', 'propose' => 'Statut : proposée', 'a_revoir' => 'Statut : à revoir', 'exclu' => 'Statut : exclue', 'mot_add' => 'Ajouter le mot-clé…', 'mot_del' => 'Retirer le mot-clé…' ), '', 'id="lb-bulk-action" aria-label="Action groupée"' ); // phpcs:ignore
		echo ' <input type="text" name="bulk_mot" id="lb-bulk-mot" placeholder="mot-clé" hidden aria-label="Mot-clé"> <button class="button" name="bulk" value="1">Appliquer</button>';
		echo '<span class="lb-save-hint" id="lb-dirty" hidden>Modifications non enregistrées</span> <button class="button button-primary" name="save" value="1">Enregistrer les modifications</button></div>';
		echo '<table class="widefat lb-table lb-q"><thead><tr><th class="lb-cb"></th><th>Question</th><th>Module</th><th>Domaine</th><th>Charge</th><th>Statut</th><th title="Demande un document de contexte">Ctx</th><th>Mots-clés</th><th>DE · IT</th><th>Jeux</th></tr></thead><tbody>';
		$charges = array( '0' => '—' );
		foreach ( lb_charges() as $k => $c ) {
			$charges[ $k ] = $k . ' · ' . $c['label'];
		}
		foreach ( $rows as $q ) {
			$id   = (int) $q['question_id'];
			$st   = $stats[ $id ] ?? null;
			$rate = $st && ( $st['justes'] + $st['faux'] ) ? round( 100 * $st['justes'] / ( $st['justes'] + $st['faux'] ) ) : null;
			$link = get_edit_post_link( $id );
			echo '<tr data-id="' . $id . '"><td class="lb-cb"><input type="checkbox" name="ids[]" value="' . $id . '" aria-label="Choisir la question ' . $id . '"><input type="hidden" name="q[' . $id . '][dirty]" value="0" class="lb-dirty"></td>';
			echo '<td class="lb-qt"><span class="lb-src lb-src-' . esc_attr( $q['source'] ) . '">' . ( 'banque' === $q['source'] ? 'Propre' : 'Sensei' ) . '</span> ' . esc_html( $q['titre'] ) . '<div class="lb-meta">n° ' . $id . ( $q['categorie'] ? ' · ' . esc_html( $q['categorie'] ) : '' ) . ( (int) $q['doublon_de'] ? ' · <strong>doublon de ' . (int) $q['doublon_de'] . '</strong>' : '' ) . ' · <a href="' . esc_url( admin_url( 'admin.php?page=lb-traduction&id=' . $id ) ) . '">texte et traductions</a>' . ( $link ? ' · <a href="' . esc_url( $link ) . '">' . ( 'banque' === $q['source'] ? 'modifier' : 'ouvrir dans Sensei' ) . '</a>' : '' ) . '</div></td>';
			echo '<td>' . self::select( "q[$id][module]", array_map( function ( $m ) { return $m['code']; }, $modules ) + ( isset( $modules[ $q['module'] ] ) ? array() : array( $q['module'] => $q['module'] ) ), $q['module'], 'aria-label="Module"' ) . '</td>'; // phpcs:ignore
			echo '<td>' . self::select( "q[$id][domaine]", self::domaine_options(), $q['domaine'], 'aria-label="Domaine" class="lb-dom lb-dom-' . esc_attr( $q['domaine'] ) . '"' ) . '</td>'; // phpcs:ignore
			echo '<td>' . self::select( "q[$id][charge]", $charges, (string) $q['charge'], 'aria-label="Charge"' ) . '</td>'; // phpcs:ignore
			echo '<td>' . self::select( "q[$id][statut]", lb_statuts(), $q['statut'], 'aria-label="Statut" class="lb-st lb-st-' . esc_attr( $q['statut'] ) . '"' ) . '</td>'; // phpcs:ignore
			echo '<td><input type="hidden" name="q[' . $id . '][contexte]" value="0"><input type="checkbox" name="q[' . $id . '][contexte]" value="1"' . checked( (int) $q['contexte'], 1, false ) . ' aria-label="Contexte"></td>';
			echo '<td><input type="text" name="q[' . $id . '][mots]" value="' . esc_attr( implode( ', ', $mots[ $id ] ?? array() ) ) . '" class="lb-mots-in" list="lb-mots" aria-label="Mots-clés"></td>';
			echo '<td class="lb-tr">' . self::trad_badges( $id, $trads[ $id ] ?? array() ) . '</td>'; // phpcs:ignore
			echo '<td class="lb-stat">' . ( $st ? (int) $st['vues'] . '×' . ( null !== $rate ? '<br><b class="' . ( $rate >= 85 ? 'lb-easy' : ( $rate <= 35 ? 'lb-hard' : '' ) ) . '">' . $rate . ' %</b>' : '' ) : '<span class="lb-muted">—</span>' ) . '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<p><button class="button button-primary" name="save" value="1">Enregistrer les modifications</button></p></form>';
		self::pagination( $f, $pages );
		echo '</div>';
	}

	/** Condition SQL du filtre « traductions » (au moins une des deux langues dans cet état). */
	private static function trad_where( $state ) {
		$t  = LB_Store::t();
		$up = "SELECT x.question_id FROM $t x JOIN $t f ON f.question_id = x.question_id AND f.langue = 'fr' AND f.empreinte = x.empreinte WHERE x.langue IN ('de','it')";
		switch ( $state ) {
			case 'auto':
			case 'relue':
			case 'erreur':
				return "q.question_id IN ($up AND x.etat = '$state')";
			case 'a_faire':
				return "q.question_id NOT IN (SELECT y.question_id FROM ($up AND x.etat IN ('auto','relue','erreur')) y GROUP BY y.question_id HAVING COUNT(*) >= 2)";
		}
		return '1=1';
	}

	/** Pastilles DE · IT d'une question, avec lien vers la page de relecture. */
	public static function trad_badges( $id, $st ) {
		$lab = array( 'a_faire' => array( '○', 'à faire' ), 'auto' => array( '●', 'à relire' ), 'relue' => array( '✓', 'relue' ), 'erreur' => array( '!', 'erreur' ) );
		$out = '';
		foreach ( LB_Store::LANGS as $l ) {
			$s    = $st[ $l ] ?? 'a_faire';
			$out .= '<span class="lb-tb lb-tb-' . esc_attr( $s ) . '" title="' . esc_attr( strtoupper( $l ) . ' : ' . $lab[ $s ][1] ) . '">' . strtoupper( $l ) . ' ' . $lab[ $s ][0] . '</span> ';
		}
		return '<a href="' . esc_url( admin_url( 'admin.php?page=lb-traduction&id=' . (int) $id ) ) . '" class="lb-tr-link">' . $out . '</a>';
	}

	private static function pagination( $f, $pages ) {
		if ( $pages < 2 ) {
			return;
		}
		$base = add_query_arg( array_filter( array_merge( $f, array( 'page' => 'logibanque', 'paged' => null ) ) ), admin_url( 'admin.php' ) );
		echo '<nav class="lb-pages" aria-label="Pages">';
		foreach ( array_unique( array( 1, max( 1, $f['paged'] - 2 ), max( 1, $f['paged'] - 1 ), $f['paged'], min( $pages, $f['paged'] + 1 ), min( $pages, $f['paged'] + 2 ), $pages ) ) as $p ) {
			echo $p === $f['paged'] ? '<span class="button disabled">' . (int) $p . '</span> ' : '<a class="button" href="' . esc_url( add_query_arg( 'paged', $p, $base ) ) . '">' . (int) $p . '</a> ';
		}
		echo '</nav>';
	}

	public static function do_save_questions() {
		global $wpdb;
		self::check( 'lb_save_questions' );
		$p    = wp_unslash( $_POST );
		$back = sanitize_text_field( $p['back'] ?? 'page=logibanque' );
		parse_str( $back, $args );
		$args = array_diff_key( (array) $args, array( 'lb_msg' => 1, 'page' => 1 ) );
		if ( ! empty( $p['bulk'] ) ) {
			$n = self::bulk( $p );
			self::back( 'logibanque', $n . ' question(s) modifiée(s).', $args );
		}
		$n = 0;
		foreach ( (array) ( $p['q'] ?? array() ) as $id => $q ) {
			if ( empty( $q['dirty'] ) ) {
				continue;
			}
			$id  = (int) $id;
			$mod = strtoupper( sanitize_text_field( $q['module'] ?? '' ) );
			$wpdb->update(
				LB_DB::t( 'questions' ),
				array(
					'module'   => mb_substr( $mod, 0, 20 ),
					'domaine'  => LB_DB::clean_domaine( $q['domaine'] ?? '' ),
					'charge'   => max( 0, min( 4, (int) ( $q['charge'] ?? 0 ) ) ),
					'statut'   => LB_DB::clean_statut( $q['statut'] ?? 'propose' ),
					'contexte' => ! empty( $q['contexte'] ) ? 1 : 0,
					'maj'      => current_time( 'mysql', true ),
				),
				array( 'question_id' => $id )
			);
			LB_DB::set_mots( $id, LB_DB::clean_mots( $q['mots'] ?? '' ) );
			do_action( 'logibanque_question_updated', $id );
			++$n;
		}
		self::back( 'logibanque', $n ? $n . ' question(s) enregistrée(s) : tous les jeux utilisent déjà ce classement.' : 'Aucune modification.', $args );
	}

	private static function bulk( $p ) {
		global $wpdb;
		$ids = array_filter( array_map( 'intval', (array) ( $p['ids'] ?? array() ) ) );
		$act = sanitize_key( $p['bulk_action'] ?? '' );
		if ( ! $ids || ! $act ) {
			return 0;
		}
		if ( isset( lb_statuts()[ $act ] ) ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . LB_DB::t( 'questions' ) . ' SET statut = %s, maj = %s WHERE question_id IN (' . implode( ',', $ids ) . ')', $act, current_time( 'mysql', true ) ) ); // phpcs:ignore
		} else {
			$mots = LB_DB::clean_mots( $p['bulk_mot'] ?? '' );
			foreach ( $ids as $id ) {
				$cur = LB_DB::mots_of( $id );
				LB_DB::set_mots( $id, 'mot_add' === $act ? array_unique( array_merge( $cur, $mots ) ) : array_diff( $cur, $mots ) );
			}
		}
		foreach ( $ids as $id ) {
			do_action( 'logibanque_question_updated', $id );
		}
		return count( $ids );
	}

	public static function do_bulk() {
		self::do_save_questions();
	}

	/* ================================================================== *
	 * Modules
	 * ================================================================== */

	public static function page_modules() {
		global $wpdb;
		if ( ! self::header( 'Modules', 'Année, orientation, semestre et domaine de chaque module de cours' ) ) {
			return;
		}
		$counts = array();
		foreach ( (array) $wpdb->get_results( 'SELECT module, COUNT(*) n FROM ' . LB_DB::t( 'questions' ) . ' GROUP BY module', ARRAY_A ) as $r ) { // phpcs:ignore
			$counts[ $r['module'] ] = (int) $r['n'];
		}
		// 1.8.0 · Semestre : S1–S2 en 1re année, S3–S4 en 2e, S5–S6 en 3e. Les écarts sont signalés.
		$ecarts = array();
		$attend = array( '1' => '1', '2' => '1', '3' => '2', '4' => '2', '5' => '3', '6' => '3' );
		foreach ( LB_API::all_modules() as $m ) {
			$se = (string) ( $m['semestre'] ?? '' );
			if ( $se && isset( $attend[ $se ] ) && $attend[ $se ] !== (string) $m['annee'] ) {
				$ecarts[] = $m['code'] . ' (semestre ' . $se . ', ' . ( $m['annee'] ? $m['annee'] . 'e année' : 'sans année' ) . ')';
			}
			// 1.8.1 · AFP : S1–S2 en 1re année, S3–S4 en 2e année.
			$sa = (string) ( $m['semestre_afp'] ?? '' );
			$aa = (string) ( $m['annee_afp'] ?? '' );
			if ( false !== strpos( (string) ( $m['formation'] ?? '' ), 'afp' ) && ( ! $aa || ( $sa && $attend[ $sa ] !== $aa ) ) ) {
				$ecarts[] = $m['code'] . ' (AFP : ' . ( $aa ? $aa . 'e année' : 'sans année AFP' ) . ( $sa ? ', semestre ' . $sa : '' ) . ')';
			}
		}
		$sans = count( array_filter( LB_API::all_modules(), function ( $m ) { return '' === (string) ( $m['semestre'] ?? '' ) && 'all' !== $m['annee']; } ) );
		echo '<p class="description">Le <b>semestre</b> (1 à 6, CFC) sert aux filtres des jeux (alpÉDIA : Année × Orientation × Semestre). Semestres 1 et 2 : 1re année ; 3 et 4 : 2e année ; 5 et 6 : 3e année. <b>Formation</b> : CFC, AFP ou les deux ; un module AFP a aussi son <b>année AFP</b> (1re ou 2e) et son <b>semestre AFP</b> (1 et 2 en 1re année, 3 et 4 en 2e), qui peuvent différer du CFC. ' . ( $sans ? (int) $sans . ' module(s) sans semestre.' : 'Tous les modules ont un semestre.' ) . '</p>';
		if ( $ecarts ) {
			echo '<div class="notice notice-warning inline"><p>Semestre et année ne correspondent pas : ' . esc_html( implode( ', ', $ecarts ) ) . '.</p></div>';
		}
		echo '<p class="description">Le <b>domaine</b> est celui des questions du module. Le <b>domaine de remplacement</b> sert aux jeux qui répartissent les modules choisis par l’enseignant sur les domaines (LogiTour : couleurs des cases).</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'lb_save_modules' );
		echo '<input type="hidden" name="action" value="lb_save_modules"><table class="widefat lb-table"><thead><tr><th>Code</th><th>Titre</th><th>Formation</th><th>Année</th><th>Orientation</th><th>Semestre</th><th>Année AFP</th><th>Semestre AFP</th><th>Domaine</th><th>Domaine de remplacement</th><th>Questions</th><th>Actif</th></tr></thead><tbody>';
		$or = array( 'tc' => 'Tronc commun', 'stockage' => 'Stockage', 'distribution' => 'Distribution', 'transport' => 'Transport' );
		foreach ( LB_API::all_modules() as $m ) {
			$c = esc_attr( $m['code'] );
			echo '<tr><td><strong>' . esc_html( $m['code'] ) . '</strong><input type="hidden" name="m[' . $c . '][code]" value="' . $c . '"></td>';
			echo '<td><input type="text" class="regular-text" name="m[' . $c . '][titre]" value="' . esc_attr( $m['titre'] ) . '" aria-label="Titre"></td>';
			echo '<td>' . self::select( 'm[' . $c . '][formation]', self::formations(), (string) ( $m['formation'] ?? '' ), 'aria-label="Formation"' ) . '</td>'; // phpcs:ignore
			echo '<td>' . self::select( 'm[' . $c . '][annee]', self::years(), $m['annee'], 'aria-label="Année"' ) . '</td>'; // phpcs:ignore
			echo '<td>' . self::select( 'm[' . $c . '][orientation]', $or + ( isset( $or[ $m['orientation'] ] ) || '' === $m['orientation'] ? array() : array( $m['orientation'] => $m['orientation'] ) ), $m['orientation'], 'aria-label="Orientation"' ) . '</td>'; // phpcs:ignore
			echo '<td>' . self::select( 'm[' . $c . '][semestre]', self::semestres(), (string) ( $m['semestre'] ?? '' ), 'aria-label="Semestre"' ) . '</td>'; // phpcs:ignore
			echo '<td>' . self::select( 'm[' . $c . '][annee_afp]', array( '' => '—', '1' => '1re année', '2' => '2e année' ), (string) ( $m['annee_afp'] ?? '' ), 'aria-label="Année AFP"' ) . '</td>'; // phpcs:ignore
			echo '<td>' . self::select( 'm[' . $c . '][semestre_afp]', array_slice( self::semestres(), 0, 5, true ), (string) ( $m['semestre_afp'] ?? '' ), 'aria-label="Semestre AFP"' ) . '</td>'; // phpcs:ignore
			echo '<td>' . self::select( 'm[' . $c . '][domaine]', self::domaine_options(), $m['domaine'], 'aria-label="Domaine"' ) . '</td>'; // phpcs:ignore
			echo '<td>' . self::select( 'm[' . $c . '][domaine2]', self::domaine_options(), $m['domaine2'], 'aria-label="Domaine de remplacement"' ) . '</td>'; // phpcs:ignore
			echo '<td>' . (int) ( $counts[ $m['code'] ] ?? 0 ) . '</td>';
			echo '<td><input type="hidden" name="m[' . $c . '][actif]" value="0"><input type="checkbox" name="m[' . $c . '][actif]" value="1"' . checked( (int) $m['actif'], 1, false ) . ' aria-label="Actif"></td></tr>';
		}
		echo '<tr class="lb-new"><td><input type="text" name="m[_new][code]" placeholder="M999" size="7" aria-label="Code du nouveau module"></td><td><input type="text" class="regular-text" name="m[_new][titre]" placeholder="Nouveau module" aria-label="Titre du nouveau module"></td><td>' . self::select( 'm[_new][formation]', self::formations(), '' ) . '</td><td>' . self::select( 'm[_new][annee]', self::years(), '1' ) . '</td><td>' . self::select( 'm[_new][orientation]', $or, 'tc' ) . '</td><td>' . self::select( 'm[_new][semestre]', self::semestres(), '' ) . '</td><td>' . self::select( 'm[_new][annee_afp]', array( '' => '—', '1' => '1re année', '2' => '2e année' ), '' ) . '</td><td>' . self::select( 'm[_new][semestre_afp]', array_slice( self::semestres(), 0, 5, true ), '' ) . '</td><td>' . self::select( 'm[_new][domaine]', self::domaine_options(), '' ) . '</td><td>' . self::select( 'm[_new][domaine2]', self::domaine_options(), '' ) . '</td><td></td><td><input type="hidden" name="m[_new][actif]" value="1"></td></tr>'; // phpcs:ignore
		echo '</tbody></table><p><label><input type="checkbox" name="apply_domaine" value="1"> Appliquer aussi le domaine du module à ses questions (si vous l’avez changé)</label></p><p><button class="button button-primary">Enregistrer les modules</button></p></form></div>';
	}

	public static function do_save_modules() {
		global $wpdb;
		self::check( 'lb_save_modules' );
		$p   = wp_unslash( $_POST );
		$old = LB_API::all_modules();
		foreach ( (array) ( $p['m'] ?? array() ) as $k => $m ) {
			if ( '_new' === $k && '' === trim( (string) ( $m['code'] ?? '' ) ) ) {
				continue;
			}
			LB_DB::put_module( $m, true );
			$code = strtoupper( sanitize_text_field( $m['code'] ?? '' ) );
			$dom  = LB_DB::clean_domaine( $m['domaine'] ?? '' );
			if ( ! empty( $p['apply_domaine'] ) && isset( $old[ $code ] ) && $dom && $old[ $code ]['domaine'] !== $dom ) {
				$wpdb->update( LB_DB::t( 'questions' ), array( 'domaine' => $dom, 'maj' => current_time( 'mysql', true ) ), array( 'module' => $code ) );
			}
		}
		LB_API::flush();
		self::back( 'lb-modules', 'Modules enregistrés.' );
	}

	/* ================================================================== *
	 * Écarts entre LogiTour et LogiPoly
	 * ================================================================== */

	public static function ecarts_count() {
		global $wpdb;
		$t = LB_DB::t( 'ecarts' );
		return LB_DB::has_table( $t ) ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM $t" ) : 0; // phpcs:ignore
	}

	private static function val( $champ, $v ) {
		switch ( $champ ) {
			case 'domaine':
				return lb_domaines()[ $v ]['label'] ?? ( '' === $v ? '—' : $v );
			case 'statut':
				return lb_statuts()[ $v ] ?? $v;
			case 'contexte':
				return $v ? 'oui' : 'non';
			case 'charge':
				return $v ? 'charge ' . $v : '—';
		}
		return $v;
	}

	public static function page_ecarts() {
		global $wpdb;
		$n = self::ecarts_count();
		if ( ! self::header( 'Écarts LogiTour / LogiPoly', $n ? $n . ' différence(s) entre les deux copies fusionnées' : 'Aucune différence à trancher' ) ) {
			return;
		}
		$info = get_option( 'lb_merged' );
		if ( $info ) {
			echo '<p class="description">Fusion du ' . esc_html( mysql2date( 'd.m.Y à H:i', $info['date'] ) ) . ' : ' . (int) $info['questions'] . ' questions. Pour chaque différence, la valeur de <b>LogiTour</b> s’applique en attendant votre choix.</p>';
		}
		if ( ! $n ) {
			echo '<p>Rien à trancher : les copies étaient identiques, ou tous les écarts sont réglés.</p></div>';
			return;
		}
		$te     = LB_DB::t( 'ecarts' );
		$champ  = sanitize_key( $_GET['champ'] ?? '' ); // phpcs:ignore
		$by     = (array) $wpdb->get_results( "SELECT champ, COUNT(*) n FROM $te GROUP BY champ", ARRAY_A ); // phpcs:ignore
		$labels = array( 'module' => 'Module', 'charge' => 'Charge', 'domaine' => 'Domaine', 'statut' => 'Statut', 'contexte' => 'Contexte' );
		echo '<p class="lb-tabs"><a class="button' . ( $champ ? '' : ' button-primary' ) . '" href="' . esc_url( admin_url( 'admin.php?page=lb-ecarts' ) ) . '">Tous (' . (int) $n . ')</a> ';
		foreach ( $by as $b ) {
			echo '<a class="button' . ( $champ === $b['champ'] ? ' button-primary' : '' ) . '" href="' . esc_url( admin_url( 'admin.php?page=lb-ecarts&champ=' . $b['champ'] ) ) . '">' . esc_html( $labels[ $b['champ'] ] ?? $b['champ'] ) . ' (' . (int) $b['n'] . ')</a> ';
		}
		echo '</p>';
		$form = function ( $action, $fields, $label, $class = 'button' ) {
			$h = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="lb-inline">' . wp_nonce_field( $action, '_wpnonce', true, false ) . '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
			foreach ( $fields as $k => $v ) {
				$h .= '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
			}
			return $h . '<button class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button></form>';
		};
		echo '<div class="lb-bulk">Pour ' . ( $champ ? 'tous les écarts « ' . esc_html( $labels[ $champ ] ?? $champ ) . ' »' : 'tous les écarts' ) . ' : ' . $form( 'lb_ecarts_all', array( 'choix' => 'logitour', 'champ' => $champ ), 'Garder LogiTour' ) . ' ' . $form( 'lb_ecarts_all', array( 'choix' => 'logipoly', 'champ' => $champ ), 'Prendre LogiPoly' ) . '</div>'; // phpcs:ignore
		$w    = $champ ? $wpdb->prepare( ' WHERE e.champ = %s', $champ ) : '';
		$rows = (array) $wpdb->get_results( "SELECT e.*, q.titre, q.module FROM $te e LEFT JOIN " . LB_DB::t( 'questions' ) . " q ON q.question_id = e.question_id$w ORDER BY q.module, e.question_id LIMIT 200", ARRAY_A ); // phpcs:ignore
		echo '<table class="widefat lb-table"><thead><tr><th>Question</th><th>Champ</th><th>LogiTour (appliqué)</th><th>LogiPoly</th><th>Choix</th></tr></thead><tbody>';
		foreach ( $rows as $e ) {
			echo '<tr><td>' . esc_html( $e['titre'] ) . '<div class="lb-meta">n° ' . (int) $e['question_id'] . ' · ' . esc_html( $e['module'] ) . '</div></td><td>' . esc_html( $labels[ $e['champ'] ] ?? $e['champ'] ) . '</td>';
			echo '<td><b>' . esc_html( self::val( $e['champ'], $e['val_logitour'] ) ) . '</b></td><td>' . esc_html( self::val( $e['champ'], $e['val_logipoly'] ) ) . '</td>';
			echo '<td class="lb-row-actions">' . $form( 'lb_ecart', array( 'id' => $e['id'], 'choix' => 'logitour', 'champ_f' => $champ ), 'Garder LogiTour' ) . $form( 'lb_ecart', array( 'id' => $e['id'], 'choix' => 'logipoly', 'champ_f' => $champ ), 'Prendre LogiPoly' ) . '</td></tr>'; // phpcs:ignore
		}
		echo '</tbody></table>' . ( $n > 200 ? '<p class="description">Les 200 premiers écarts sont affichés ; les suivants apparaissent quand ceux-ci sont réglés.</p>' : '' ) . '</div>';
	}

	public static function do_ecart() {
		self::check( 'lb_ecart' );
		LB_Merge::resolve( (int) ( $_POST['id'] ?? 0 ), sanitize_key( $_POST['choix'] ?? '' ) );
		self::back( 'lb-ecarts', 'Écart réglé.', array_filter( array( 'champ' => sanitize_key( $_POST['champ_f'] ?? '' ) ) ) );
	}

	public static function do_ecarts_all() {
		global $wpdb;
		self::check( 'lb_ecarts_all' );
		$choix = sanitize_key( $_POST['choix'] ?? '' );
		$champ = sanitize_key( $_POST['champ'] ?? '' );
		$te    = LB_DB::t( 'ecarts' );
		$ids   = $wpdb->get_col( "SELECT id FROM $te" . ( $champ ? $wpdb->prepare( ' WHERE champ = %s', $champ ) : '' ) ); // phpcs:ignore
		foreach ( (array) $ids as $id ) {
			LB_Merge::resolve( (int) $id, $choix );
		}
		self::back( 'lb-ecarts', count( (array) $ids ) . ' écart(s) réglé(s) : ' . ( 'logipoly' === $choix ? 'valeurs de LogiPoly appliquées.' : 'valeurs de LogiTour gardées.' ) );
	}

	/* ================================================================== *
	 * Statistiques communes
	 * ================================================================== */

	public static function page_stats() {
		global $wpdb;
		if ( ! self::header( 'Statistiques', 'Tirages et réussites de chaque question, tous jeux confondus' ) ) {
			return;
		}
		$ts   = LB_DB::t( 'stats' );
		$jeux = (array) $wpdb->get_results( "SELECT jeu, COUNT(DISTINCT question_id) q, SUM(vues) v, SUM(justes) j, SUM(faux) f FROM $ts GROUP BY jeu ORDER BY jeu", ARRAY_A ); // phpcs:ignore
		if ( ! $jeux ) {
			echo '<p>Aucun tirage enregistré pour l’instant. Les jeux branchés sur LogiQ envoient leurs résultats ici.</p></div>';
			return;
		}
		echo '<div class="lb-cards">';
		foreach ( $jeux as $j ) {
			$r = ( $j['j'] + $j['f'] ) ? round( 100 * $j['j'] / ( $j['j'] + $j['f'] ) ) : 0;
			echo '<div class="lb-card"><b>' . esc_html( array( 'logitour' => 'LogiTour', 'logipoly' => 'LogiPoly' )[ $j['jeu'] ] ?? ucfirst( $j['jeu'] ) ) . '</b><span>' . number_format_i18n( (int) $j['v'] ) . ' tirages · ' . number_format_i18n( (int) $j['q'] ) . ' questions</span><span>' . (int) $r . ' % de réponses justes</span></div>';
		}
		echo '</div>';
		$min  = max( 3, (int) ( $_GET['min'] ?? 8 ) ); // phpcs:ignore
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT s.question_id, SUM(s.justes) j, SUM(s.faux) f, q.titre, q.module, q.charge FROM $ts s JOIN " . LB_DB::t( 'questions' ) . " q ON q.question_id = s.question_id GROUP BY s.question_id, q.titre, q.module, q.charge HAVING (SUM(s.justes) + SUM(s.faux)) >= %d", $min ), ARRAY_A ); // phpcs:ignore
		$sugg = array();
		foreach ( $rows as $r ) {
			$n    = $r['j'] + $r['f'];
			$rate = $n ? $r['j'] / $n : 0;
			$c    = (int) $r['charge'];
			if ( $rate >= 0.85 && $c && $c < 4 ) {
				$sugg[] = $r + array( 'rate' => $rate, 'n' => $n, 'new' => $c + 1, 'why' => 'trop facile' );
			} elseif ( $rate <= 0.35 && $c > 1 ) {
				$sugg[] = $r + array( 'rate' => $rate, 'n' => $n, 'new' => $c - 1, 'why' => 'trop difficile' );
			}
		}
		echo '<h2>Charges à revoir</h2><form method="get" class="lb-inline"><input type="hidden" name="page" value="lb-stats">Questions répondues au moins <input type="number" name="min" min="3" max="200" value="' . (int) $min . '" style="width:70px" aria-label="Nombre minimum de réponses"> fois <button class="button">Afficher</button></form>';
		echo '<p class="description">Réussite d’au moins 85 % : la charge peut monter d’un cran. Réussite de 35 % ou moins : elle peut descendre.</p>';
		if ( ! $sugg ) {
			echo '<p>Aucune proposition pour l’instant.</p></div>';
			return;
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'lb_apply_charges' );
		echo '<input type="hidden" name="action" value="lb_apply_charges"><table class="widefat lb-table"><thead><tr><th class="lb-cb"><input type="checkbox" id="lb-all" aria-label="Tout cocher"></th><th>Question</th><th>Réponses</th><th>Réussite</th><th>Charge actuelle</th><th>Proposée</th></tr></thead><tbody>';
		foreach ( $sugg as $s ) {
			echo '<tr><td class="lb-cb"><input type="checkbox" name="c[' . (int) $s['question_id'] . ']" value="' . (int) $s['new'] . '" aria-label="Appliquer"></td><td>' . esc_html( $s['titre'] ) . '<div class="lb-meta">n° ' . (int) $s['question_id'] . ' · ' . esc_html( $s['module'] ) . '</div></td><td>' . (int) $s['n'] . '</td><td><b class="' . ( 'trop facile' === $s['why'] ? 'lb-easy' : 'lb-hard' ) . '">' . round( 100 * $s['rate'] ) . ' %</b> ' . esc_html( $s['why'] ) . '</td><td>' . (int) $s['charge'] . '</td><td><b>' . (int) $s['new'] . '</b></td></tr>';
		}
		echo '</tbody></table><p><button class="button button-primary">Appliquer les charges cochées</button></p></form></div>';
	}

	public static function do_apply_charges() {
		global $wpdb;
		self::check( 'lb_apply_charges' );
		$n = 0;
		foreach ( (array) ( $_POST['c'] ?? array() ) as $id => $c ) { // phpcs:ignore
			$wpdb->update( LB_DB::t( 'questions' ), array( 'charge' => max( 1, min( 4, (int) $c ) ), 'maj' => current_time( 'mysql', true ) ), array( 'question_id' => (int) $id ) );
			do_action( 'logibanque_question_updated', (int) $id );
			++$n;
		}
		self::back( 'lb-stats', $n . ' charge(s) modifiée(s).' );
	}

	/* ================================================================== *
	 * Import et export
	 * ================================================================== */

	public static function page_import() {
		global $wpdb;
		if ( ! self::header( 'Importer et exporter', 'Remplir et sauvegarder la banque' ) ) {
			return;
		}
		$tot   = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . LB_DB::t( 'questions' ) ); // phpcs:ignore
		$prop  = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . LB_DB::t( 'questions' ) . " WHERE source = 'banque'" ); // phpcs:ignore
		$avail = LB_Merge::available();
		$post  = esc_url( admin_url( 'admin-post.php' ) );
		echo '<div class="lb-cards"><div class="lb-card"><b>' . number_format_i18n( $tot ) . '</b><span>questions dans la banque</span><span>dont ' . (int) $prop . ' question(s) propre(s)</span></div>';
		foreach ( LB_Merge::sources() as $k => $s ) {
			echo '<div class="lb-card"><b>' . esc_html( $s['label'] ) . '</b><span>' . ( isset( $avail[ $k ] ) ? 'ancienne copie : ' . number_format_i18n( $avail[ $k ] ) . ' questions' : 'pas de copie sur ce site' ) . '</span></div>';
		}
		echo '</div>';

		$source  = LB_Sync::source();
		$origine = (string) get_option( LB_Sync::ORIGINE, '' );
		$sensei  = LB_Sync::sensei_present();
		echo '<div class="lb-box" id="lb-source"><h2>Source des questions</h2>';
		if ( ! $tot ) {
			echo '<div class="notice notice-info inline"><p><b>La banque est vide.</b> Deux possibilités : reprendre une sauvegarde LogiQ d’un autre site (« Reprendre une sauvegarde LogiQ », plus bas), ou prendre les questions de Sensei s’il est installé sur ce site.</p></div>';
		}
		echo '<p>Actuellement : <b>' . ( 'fichier' === $source ? 'sauvegarde importée' . ( $origine ? ' (de ' . esc_html( $origine ) . ')' : '' ) . ', sans lien avec Sensei' : 'Sensei de ce site' . ( $sensei ? '' : ' (pas actif pour l’instant)' ) ) . '</b>.</p>';
		echo '<form method="post" action="' . $post . '">' . wp_nonce_field( 'lb_source', '_wpnonce', true, false ) . '<input type="hidden" name="action" value="lb_source"><fieldset>'; // phpcs:ignore
		echo '<p><label><input type="radio" name="source" value="sensei"' . checked( $source, 'sensei', false ) . ( $sensei ? '' : ' disabled' ) . '> <b>Sensei de ce site</b> : LogiQ copie les questions de Sensei et les compare de temps en temps (fréquence ci-dessous).' . ( $sensei ? '' : ' <i>Sensei n’est pas actif sur ce site.</i>' ) . '</label></p>';
		echo '<p><label><input type="radio" name="source" value="fichier"' . checked( $source, 'fichier', false ) . '> <b>Sauvegarde importée</b> : LogiQ travaille avec les questions de la sauvegarde, sans jamais comparer avec Sensei.</label></p>';
		if ( $sensei && ( 'fichier' === $source || $origine ) ) {
			echo '<p class="lb-indent"><label><input type="checkbox" name="remplacer" value="1"' . ( $origine ? ' checked' : '' ) . '> En passant à Sensei, remplacer les questions Sensei de la banque par celles du Sensei de ce site (conseillé si la sauvegarde vient d’un autre site : les numéros ne correspondent pas). Les questions propres restent.</label></p>';
		}
		echo '</fieldset><button class="button">Enregistrer la source</button></form></div>';

		$next    = wp_next_scheduled( LB_Sync::CRON );
		$present = LB_Sync::sensei_present();
		$copies  = LB_Store::counts();
		$freq    = LB_Sync::frequence();
		echo '<div class="lb-box"><h2>Comparaison avec Sensei</h2>';
		echo '<p>LogiQ a sa propre base de données : une copie de chaque question (texte, réponses, explication, image, thème) et ses traductions, dans ses propres tables. Les jeux ne lisent jamais Sensei. Si Sensei est désactivé ou supprimé, la banque et les jeux continuent avec cette copie, et rien n’est retiré.</p>';
		echo '<p class="lb-etat ' . ( $present ? 'ok' : 'absent' ) . '">' . ( $present
			? '<b>Sensei est actif sur ce site.</b> '
			: '<b>Sensei n’est pas actif sur ce site.</b> LogiQ travaille avec sa propre copie ; les comparaisons reprendront dès que Sensei sera de nouveau actif. ' )
			. 'Copie de LogiQ : <b>' . number_format_i18n( (int) $copies['fr'] ) . '</b> question(s) sur ' . number_format_i18n( $tot ) . '.</p>';
		echo '<p>Quand Sensei est là, LogiQ compare sa copie aux questions publiées de Sensei et reprend les différences : questions nouvelles ajoutées (module lu dans la catégorie Sensei, charge proposée d’après la leçon), questions modifiées recopiées en français puis retraduites, questions mises à la corbeille retirées (leur classement revient si elles sont restaurées), question rangée dans la catégorie d’un autre module déplacée. Si plus de 40 % des questions manquent d’un coup dans Sensei, rien n’est retiré par prudence.</p>';
		echo '<form method="post" action="' . $post . '" class="lb-freq">' . wp_nonce_field( 'lb_sync_freq', '_wpnonce', true, false ) . '<input type="hidden" name="action" value="lb_sync_freq"><label for="lb-freq"><b>Comparaison automatique :</b></label> <select id="lb-freq" name="frequence">'; // phpcs:ignore
		foreach ( LB_Sync::frequences() as $k => $label ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $freq, $k, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select> <button class="button">Enregistrer</button></form>';
		echo '<p>Prochaine comparaison automatique : <b>' . ( 'jamais' === $freq ? 'aucune (comparaison automatique arrêtée)' : ( $next ? esc_html( wp_date( 'l j F Y, H:i', $next ) ) : 'à programmer (ouvrez une page du site)' ) ) . '</b>.</p>';
		$essai = (array) get_option( LB_Sync::ESSAI, array() );
		if ( ! empty( $essai['date'] ) ) {
			echo '<div class="notice notice-info inline"><p>Le ' . esc_html( mysql2date( 'd.m.Y à H:i', $essai['date'] ) ) . ', la comparaison n’a pas eu lieu : Sensei n’était pas actif. La banque n’a pas changé.</p></div>';
		}
		echo self::sync_report(); // phpcs:ignore
		echo '<form method="post" action="' . $post . '">' . wp_nonce_field( 'lb_import_sensei', '_wpnonce', true, false ) . '<input type="hidden" name="action" value="lb_import_sensei"><button class="button button-primary"' . ( $present && 'sensei' === $source ? '' : ' disabled' ) . '>Comparer avec Sensei maintenant</button></form></div>'; // phpcs:ignore

		self::statements_box();

		LB_Transfer::boxes();

		echo '<div class="lb-box"><h2>Exporter</h2><p>Toute la banque en CSV (séparateur point-virgule, UTF-8) : classement, mots-clés et texte des questions. Pratique pour une sauvegarde ou un travail dans Excel.</p><a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=lb_export_csv' ), 'lb_export_csv' ) ) . '">Télécharger le CSV</a></div>';

		echo '<div class="lb-box"><h2>Importer un CSV</h2><p>Met à jour le classement des questions du fichier (et les ajoute si elles manquent). Colonnes : <code>question_id; module; domaine; charge; statut; contexte; mots_cles</code> (les autres sont facultatives). Les exports de LogiTour et de LogiPoly sont aussi acceptés.</p>';
		echo '<form method="post" enctype="multipart/form-data" action="' . $post . '">' . wp_nonce_field( 'lb_import_csv', '_wpnonce', true, false ) . '<input type="hidden" name="action" value="lb_import_csv"><input type="file" name="csv" accept=".csv,text/csv" required aria-label="Fichier CSV"> <button class="button button-primary">Importer</button></form></div>'; // phpcs:ignore

		if ( array_filter( $avail ) ) {
			echo '<div class="lb-box lb-danger"><h2>Refaire la fusion des jeux</h2><p>Remplace le classement de toutes les questions par celui des anciennes copies de LogiTour et de LogiPoly, et recalcule les écarts. Les questions propres, les mots-clés et les statistiques sont gardés. À n’utiliser que si la première fusion s’est mal passée.</p>';
			echo '<details><summary class="button">Refaire la fusion…</summary><form method="post" action="' . $post . '">' . wp_nonce_field( 'lb_merge', '_wpnonce', true, false ) . '<input type="hidden" name="action" value="lb_merge"><p><label><input type="checkbox" name="ok" value="1" required> Je comprends que les modifications faites dans LogiQ sur les questions Sensei seront remplacées.</label></p><button class="button button-primary">Refaire la fusion</button></form></details></div>'; // phpcs:ignore
		}
		echo '</div>';
	}

	/** Encadré « Énoncés des exercices » : titres « M802 – Mathématiques – Ex2 » remplacés par l'énoncé. */
	private static function statements_box() {
		$r      = (array) get_option( 'lb_enonces_report', array() );
		$sensei = LB_Sync::sensei_present();
		$link   = function ( $id ) use ( $sensei ) {
			$h = '<a href="' . esc_url( admin_url( 'admin.php?page=lb-traduction&id=' . (int) $id ) ) . '">' . (int) $id . '</a>';
			if ( $sensei ) {
				$h .= ' (<a href="' . esc_url( admin_url( 'post.php?post=' . (int) $id . '&action=edit' ) ) . '">Sensei</a>)';
			}
			return $h;
		};
		echo '<div class="lb-box" id="lb-enonces"><h2>Énoncés des exercices (maths)</h2>';
		echo '<p>Dans Sensei, le titre d’un exercice n’est souvent qu’un numéro (« M802 – Mathématiques – Ex2 ») ; la question et les données du calcul sont dans le texte de la question. LogiQ remplace ce titre par l’<b>énoncé complet</b> (question, données, listes) ; les tableaux et images restent affichés sous l’énoncé. Si le titre contient une vraie question (« Ex 3 : Combien… ? »), seul le numéro est enlevé et le contexte reste affiché dessous. Les traductions de ces questions sont refaites.</p>';
		if ( empty( $r['date'] ) ) {
			echo '<p>Pas encore appliqué : ouvrez une page de l’administration (ou comparez avec Sensei).</p></div>';
			return;
		}
		echo '<ul class="lb-list"><li>' . (int) $r['enonce'] . ' titre(s) « numéro d’exercice » remplacé(s) par l’énoncé</li><li>' . (int) $r['prefixe'] . ' numéro(s) d’exercice enlevé(s) devant une vraie question</li></ul>';
		$sans = (array) ( $r['sans'] ?? array() );
		if ( $sans ) {
			echo '<div class="notice notice-warning inline"><p><b>' . count( $sans ) . ' exercice(s) sans énoncé dans Sensei</b> (le titre n’est qu’un numéro et le texte de la question est vide : impossible à résoudre ; à compléter dans Sensei ou à exclure) : ' . implode( ', ', array_map( $link, array_slice( $sans, 0, 80 ) ) ) . ( count( $sans ) > 80 ? '…' : '' ) . '</p></div>';
		}
		$renvoi = (array) ( $r['renvoi'] ?? array() );
		if ( $renvoi ) {
			echo '<div class="notice notice-info inline"><p><b>' . count( $renvoi ) . ' question(s) qui renvoient à un autre exercice</b> (« exercice précédent », « voir l’exercice 2 ») : dans un jeu, l’autre exercice n’est pas affiché. À vérifier : si les données manquent, complétez l’énoncé dans Sensei ou cochez « Ctx » (contexte requis) dans LogiQ › Questions pour ne plus la tirer : ' . implode( ', ', array_map( $link, array_slice( $renvoi, 0, 120 ) ) ) . ( count( $renvoi ) > 120 ? '…' : '' ) . '</p></div>';
		}
		echo '</div>';
	}

	public static function do_source() {
		self::check( 'lb_source' );
		$s = sanitize_key( wp_unslash( $_POST['source'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( 'fichier' === $s ) {
			LB_Sync::set_source( 'fichier' );
			self::back( 'lb-import', 'Source des questions : sauvegarde importée. Plus de comparaison avec Sensei.' );
		}
		if ( 'sensei' !== $s ) {
			self::back( 'lb-import', 'Choisissez une source.' );
		}
		if ( ! LB_Sync::sensei_present() ) {
			self::back( 'lb-import', 'Sensei n’est pas actif sur ce site : la source ne peut pas être Sensei.' );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 600 ); // phpcs:ignore
		}
		$r = LB_Sync::switch_to_sensei( ! empty( $_POST['remplacer'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		self::back( 'lb-import', 'Source des questions : Sensei de ce site. ' . ( $r['arret'] ? $r['arret'] : 'Comparaison faite : ' . (int) $r['ajoutees'] . ' ajoutée(s), ' . (int) $r['modifiees'] . ' modifiée(s), ' . (int) $r['retirees'] . ' retirée(s).' ) );
	}

	public static function do_sync_freq() {
		self::check( 'lb_sync_freq' );
		$f = sanitize_key( wp_unslash( $_POST['frequence'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
		LB_Sync::set_frequence( $f );
		$labels = LB_Sync::frequences();
		self::back( 'lb-import', 'Comparaison automatique avec Sensei : ' . ( $labels[ LB_Sync::frequence() ] ?? '' ) . '.' );
	}

	public static function do_import_sensei() {
		self::check( 'lb_import_sensei' );
		$r = LB_Sync::run( 'manuelle' );
		self::back( 'lb-import', $r['arret'] ? $r['arret'] : 'Comparaison faite : ' . (int) $r['ajoutees'] . ' ajoutée(s), ' . (int) $r['modifiees'] . ' modifiée(s), ' . (int) $r['retirees'] . ' retirée(s).' );
	}

	/** Dernière synchronisation, en clair. */
	private static function sync_report() {
		$r = (array) get_option( LB_Sync::REPORT, array() );
		if ( empty( $r['date'] ) ) {
			return '<p><i>Pas encore de comparaison.</i></p>';
		}
		$link = function ( $id ) {
			return '<a href="' . esc_url( admin_url( 'post.php?post=' . (int) $id . '&action=edit' ) ) . '">' . (int) $id . '</a>';
		};
		$li   = array();
		$li[] = number_format_i18n( (int) $r['sensei'] ) . ' questions publiées dans Sensei';
		$li[] = (int) $r['ajoutees'] . ' question(s) ajoutée(s)' . ( $r['ajoutees'] ? ' (statut « proposée », charge proposée : à vérifier avec le mot-clé <a href="' . esc_url( admin_url( 'admin.php?page=logibanque&mot=nouvelle-sensei' ) ) . '"><code>nouvelle-sensei</code></a>)' : '' );
		$li[] = (int) ( $r['modifiees'] ?? 0 ) . ' question(s) modifiée(s) dans Sensei et recopiée(s)' . ( ! empty( $r['modifiees'] ) ? ' (leur traduction en allemand et en italien est à refaire)' : '' ) . ( ! empty( $r['modif_ids'] ) ? ' : ' . implode( ', ', array_map( function ( $id ) { return '<a href="' . esc_url( admin_url( 'admin.php?page=lb-traduction&id=' . (int) $id ) ) . '">' . (int) $id . '</a>'; }, array_slice( $r['modif_ids'], 0, 40 ) ) ) . ( count( $r['modif_ids'] ) > 40 ? '…' : '' ) : '' );
		if ( ! empty( $r['restaurees'] ) ) {
			$li[] = (int) $r['restaurees'] . ' question(s) restaurée(s) avec leur ancien classement';
		}
		$li[] = (int) $r['retirees'] . ' question(s) retirée(s) (corbeille, brouillon ou effacée dans Sensei ; aussi en allemand et en italien)';
		if ( ! empty( $r['deplacees'] ) ) {
			$li[] = count( $r['deplacees'] ) . ' question(s) changée(s) de module : ' . esc_html( implode( ' ; ', array_slice( $r['deplacees'], 0, 30 ) ) ) . ( count( $r['deplacees'] ) > 30 ? '…' : '' );
		}
		if ( ! empty( $r['sans_module'] ) ) {
			$li[] = count( $r['sans_module'] ) . ' question(s) sans module trouvé, pas ajoutée(s) (ajoutez une catégorie « M… » dans Sensei) : ' . implode( ', ', array_map( $link, array_slice( $r['sans_module'], 0, 40 ) ) ) . ( count( $r['sans_module'] ) > 40 ? '…' : '' );
		}
		$done = (array) get_option( LB_Sync::LISTS, array() );
		foreach ( LB_Sync::lists() as $key => $l ) {
			if ( isset( $done[ $key ] ) ) {
				$li[] = (int) $done[ $key ] . ' question(s) écartée(s) des jeux : ' . esc_html( $l['titre'] ?? $key ) . ' (statut « exclue », mot-clé <a href="' . esc_url( admin_url( 'admin.php?page=logibanque&mot=' . rawurlencode( $l['mot'] ) ) ) . '"><code>' . esc_html( $l['mot'] ) . '</code></a>)';
			}
		}
		$motif = array( 'quotidienne' => 'comparaison de la nuit', 'hebdomadaire' => 'comparaison de la semaine', 'mensuelle' => 'comparaison du mois', 'manuelle' => 'comparaison demandée' );
		$out   = '<p><b>Dernière comparaison : ' . esc_html( mysql2date( 'd.m.Y H:i', $r['date'] ) ) . '</b> (' . esc_html( $motif[ $r['motif'] ?? '' ] ?? ( $r['motif'] ?? 'comparaison' ) ) . ')</p>';
		if ( ! empty( $r['arret'] ) ) {
			$out .= '<div class="notice notice-warning inline"><p>' . esc_html( $r['arret'] ) . '</p></div>';
		}
		return $out . '<ul class="lb-list"><li>' . implode( '</li><li>', $li ) . '</li></ul>';
	}

	public static function do_export_csv() {
		self::check( 'lb_export_csv' );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="logibanque-' . gmdate( 'Y-m-d' ) . '.csv"' );
		$out = fopen( 'php://output', 'w' );
		fwrite( $out, "\xEF\xBB\xBF" );
		fputcsv( $out, LB_Merge::CSV_HEAD, ';' );
		foreach ( LB_Merge::export_rows() as $r ) {
			fputcsv( $out, $r, ';' );
		}
		fclose( $out );
		exit;
	}

	public static function do_import_csv() {
		self::check( 'lb_import_csv' );
		$file = $_FILES['csv']['tmp_name'] ?? ''; // phpcs:ignore
		if ( ! $file || ! is_uploaded_file( $file ) ) {
			self::back( 'lb-import', 'Aucun fichier reçu.' );
		}
		$txt = (string) file_get_contents( $file ); // phpcs:ignore
		$txt = preg_replace( '/^\xEF\xBB\xBF/', '', $txt );
		$sep = substr_count( strtok( $txt, "\n" ), ';' ) >= substr_count( strtok( $txt, "\n" ), ',' ) ? ';' : ',';
		$fh  = fopen( 'php://temp', 'r+' );
		fwrite( $fh, $txt );
		rewind( $fh );
		$head = array_map( function ( $h ) { return sanitize_key( trim( $h ) ); }, (array) fgetcsv( $fh, 0, $sep ) );
		$rows = array();
		while ( ( $r = fgetcsv( $fh, 0, $sep ) ) !== false ) {
			if ( count( $r ) >= count( $head ) ) {
				$rows[] = array_combine( $head, array_slice( $r, 0, count( $head ) ) );
			}
		}
		fclose( $fh );
		$n = LB_Merge::import_rows( $rows );
		self::back( 'lb-import', $n . ' question(s) importée(s) ou mise(s) à jour.' );
	}

	public static function do_merge() {
		self::check( 'lb_merge' );
		if ( empty( $_POST['ok'] ) ) {
			self::back( 'lb-import', 'Fusion annulée.' );
		}
		list( $q, $m, $e ) = LB_Merge::merge();
		self::back( 'lb-import', 'Fusion refaite : ' . $q . ' questions, ' . $m . ' modules, ' . $e . ' écart(s) à trancher.' );
	}
}
