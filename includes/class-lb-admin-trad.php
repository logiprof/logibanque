<?php
/**
 * Pages « Traductions » (état, réglages, traduction en continu, liste à relire) et « Relire une traduction ».
 *
 * @package LogiBanque
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LB_Admin_Trad {

	const PER_PAGE = 40;

	public static function init() {
		foreach ( array( 'lb_trad_settings', 'lb_trad_lot', 'lb_trad_retry', 'lb_trad_save', 'lb_trad_redo', 'lb_fr_save', 'lb_fr_delete', 'lb_fr_purge', 'lb_fr_forget' ) as $a ) {
			add_action( 'admin_post_' . $a, array( __CLASS__, str_replace( array( 'lb_trad_', 'lb_fr_' ), array( 'do_', 'do_fr_' ), $a ) ) );
		}
	}

	private static function langs() {
		return array( 'de' => 'Allemand', 'it' => 'Italien' );
	}

	/* ---------- État et réglages ---------- */

	public static function page() {
		global $wpdb;
		if ( ! LB_Admin::header( 'Traductions', 'Les questions de LogiQ en allemand et en italien, traduites par l’IA du site' ) ) {
			return;
		}
		$c    = LB_Store::counts();
		$s    = LB_Translate::settings();
		$ok   = LB_Translate::available( true );
		$post = esc_url( admin_url( 'admin-post.php' ) );

		if ( ! $ok ) {
			echo '<div class="notice notice-error inline"><p><b>Aucune IA n’est prête sur le site.</b> LogiQ traduit avec l’IA de WordPress : installez et activez un fournisseur (par exemple « AI Provider for Anthropic »), puis enregistrez sa clé dans <a href="' . esc_url( LB_Translate::connectors_url() ) . '">Réglages › Connecteurs</a>. En attendant, les jeux affichent les questions en français.</p></div>';
		}
		echo '<div class="lb-cards">';
		echo '<div class="lb-card"><b>' . number_format_i18n( $c['fr'] ) . '</b><span>questions en français</span><span>copie de Sensei et questions propres</span></div>';
		foreach ( self::langs() as $l => $name ) {
			$x    = $c[ $l ];
			$done = $x['auto'] + $x['relue'];
			$pct  = $c['fr'] ? floor( 100 * $done / $c['fr'] ) : 0;
			echo '<div class="lb-card"><b>' . esc_html( $name ) . ' · ' . (int) $pct . ' %</b><span><progress max="' . (int) $c['fr'] . '" value="' . (int) $done . '" data-lang="' . esc_attr( $l ) . '"></progress></span>';
			echo '<span><a href="' . esc_url( admin_url( 'admin.php?page=lb-traductions&etat=auto&langue=' . $l ) ) . '">' . number_format_i18n( $x['auto'] ) . ' à relire</a> · ' . number_format_i18n( $x['relue'] ) . ' relues · <span data-afaire="' . esc_attr( $l ) . '">' . number_format_i18n( $x['a_faire'] ) . '</span> à faire' . ( $x['perime'] ? ' (dont <a href="' . esc_url( admin_url( 'admin.php?page=lb-traductions&etat=perime&langue=' . $l ) ) . '">' . number_format_i18n( $x['perime'] ) . ' français modifié(s)</a>)' : '' ) . ( $x['erreur'] ? ' · <a href="' . esc_url( admin_url( 'admin.php?page=lb-traductions&etat=erreur&langue=' . $l ) ) . '" class="lb-hard">' . number_format_i18n( $x['erreur'] ) . ' en erreur</a>' : '' ) . '</span></div>';
		}
		echo '</div>';

		self::purge_box( $post );

		// Traduire maintenant.
		$rest = $c['de']['a_faire'] + $c['it']['a_faire'];
		echo '<div class="lb-box"><h2>Traduire</h2><p>En arrière-plan, LogiQ traduit quelques lots toutes les 10 minutes jusqu’à ce que tout soit fait ; les questions modifiées dans Sensei lors de la comparaison de la semaine sont retraduites. Une traduction automatique est jouable tout de suite et marquée <b>à relire</b>. Pour aller plus vite, gardez cette page ouverte avec « Traduire en continu ».</p>';
		echo '<p><button type="button" class="button button-primary" id="lb-trad-go" data-nonce="' . esc_attr( wp_create_nonce( 'lb_traduire' ) ) . '"' . disabled( ! $ok || ! $rest, true, false ) . '>Traduire en continu</button> <button type="button" class="button" id="lb-trad-stop" hidden>Arrêter</button> <span id="lb-trad-msg" class="lb-muted" aria-live="polite">' . ( $rest ? number_format_i18n( $rest ) . ' traduction(s) à faire.' : 'Tout est traduit.' ) . '</span></p>';
		if ( $c['de']['erreur'] + $c['it']['erreur'] ) {
			echo '<form method="post" action="' . $post . '">' . wp_nonce_field( 'lb_trad_retry', '_wpnonce', true, false ) . '<input type="hidden" name="action" value="lb_trad_retry"><button class="button">Réessayer les traductions en erreur</button></form>'; // phpcs:ignore
		}
		$log = (array) get_option( LB_Translate::LOG, array() );
		if ( $log ) {
			echo '<details><summary>Derniers messages de l’IA</summary><ul class="lb-list">';
			foreach ( array_reverse( $log ) as $e ) {
				echo '<li>' . esc_html( mysql2date( 'd.m.Y H:i', $e[0] ) . ' : ' . $e[1] ) . '</li>';
			}
			echo '</ul></details>';
		}
		echo '</div>';

		// Réglages.
		LB_Trad_File::box();

		echo '<div class="lb-box"><h2>Réglages</h2><form method="post" action="' . $post . '">' . wp_nonce_field( 'lb_trad_settings', '_wpnonce', true, false ) . '<input type="hidden" name="action" value="lb_trad_settings">'; // phpcs:ignore
		echo '<p><label><input type="checkbox" name="auto" value="1"' . checked( (int) $s['auto'], 1, false ) . '> Traduire automatiquement en arrière-plan</label></p>';
		echo '<p><label>Questions par appel à l’IA <input type="number" name="lot" min="1" max="20" value="' . (int) $s['lot'] . '" class="small-text"></label></p>';
		echo '<p><label>Modèle préféré (facultatif) <input type="text" name="modele" value="' . esc_attr( $s['modele'] ) . '" class="regular-text" placeholder="vide : modèle par défaut du fournisseur"></label></p>';
		echo '<p><button class="button">Enregistrer</button></p></form></div>';

		self::listing();
		echo '</div>';
		self::script();
	}

	/** Liste filtrée des traductions (à relire par défaut). */
	private static function listing() {
		global $wpdb;
		$g     = wp_unslash( $_GET ); // phpcs:ignore
		$etat  = in_array( $g['etat'] ?? '', array( 'auto', 'relue', 'erreur', 'perime' ), true ) ? $g['etat'] : 'auto';
		$lang  = isset( self::langs()[ $g['langue'] ?? '' ] ) ? $g['langue'] : 'de';
		$mod   = strtoupper( sanitize_text_field( $g['module'] ?? '' ) );
		$paged = max( 1, (int) ( $g['paged'] ?? 1 ) );
		$t     = LB_Store::t();
		$tq    = LB_DB::t( 'questions' );
		$old   = 'perime' === $etat; // traduction faite d'après un ancien français
		$w     = ( $old ? $wpdb->prepare( "x.langue = %s AND x.titre <> ''", $lang ) : $wpdb->prepare( 'x.langue = %s AND x.etat = %s', $lang, $etat ) ) . ( $mod ? $wpdb->prepare( ' AND q.module = %s', $mod ) : '' );
		$from  = "$t x JOIN $t f ON f.question_id = x.question_id AND f.langue = 'fr' AND f.empreinte " . ( $old ? '<>' : '=' ) . " x.empreinte JOIN $tq q ON q.question_id = x.question_id";
		$n     = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $from WHERE $w" ); // phpcs:ignore
		$rows  = (array) $wpdb->get_results( "SELECT q.question_id, q.module, f.titre AS fr, x.titre AS tr, x.note FROM $from WHERE $w ORDER BY q.module, q.question_id LIMIT " . self::PER_PAGE . ' OFFSET ' . ( ( $paged - 1 ) * self::PER_PAGE ), ARRAY_A ); // phpcs:ignore

		echo '<div class="lb-box"><h2>Liste</h2><form method="get" class="lb-filters"><input type="hidden" name="page" value="lb-traductions">';
		echo LB_Admin::select( 'langue', self::langs(), $lang, 'aria-label="Langue"' ); // phpcs:ignore
		echo LB_Admin::select( 'etat', array( 'auto' => 'À relire', 'relue' => 'Relues', 'erreur' => 'En erreur', 'perime' => 'Français modifié : à retraduire' ), $etat, 'aria-label="État"' ); // phpcs:ignore
		$mo = array( '' => 'Tous les modules' );
		foreach ( LB_API::all_modules() as $m ) {
			$mo[ $m['code'] ] = $m['code'] . ' ' . $m['titre'];
		}
		echo LB_Admin::select( 'module', $mo, $mod, 'aria-label="Module"' ); // phpcs:ignore
		echo '<button class="button">Afficher</button></form>';
		echo '<p class="lb-count"><strong>' . number_format_i18n( $n ) . '</strong> traduction(s)' . ( $old ? ' faite(s) d’après un ancien français : la question a été modifiée depuis, la traduction est à refaire (les jeux affichent ces questions en français en attendant). Pour les faire traduire par fichiers : exporter « Questions : à traduire ».' : '' ) . '</p>';
		if ( $rows ) {
			echo '<table class="widefat lb-table"><thead><tr><th>N°</th><th>Module</th><th>Français</th><th>' . esc_html( self::langs()[ $lang ] ) . ( $old ? ' (ancienne traduction)' : '' ) . '</th><th></th></tr></thead><tbody>';
			foreach ( $rows as $r ) {
				$u = admin_url( 'admin.php?page=lb-traduction&id=' . (int) $r['question_id'] . '#lb-' . $lang );
				echo '<tr><td>' . (int) $r['question_id'] . '</td><td>' . esc_html( $r['module'] ) . '</td><td>' . esc_html( $r['fr'] ) . '</td><td>' . ( 'erreur' === $etat ? '<span class="lb-hard">' . esc_html( $r['note'] ) . '</span>' : esc_html( $r['tr'] ) ) . '</td><td><a class="button" href="' . esc_url( $u ) . '">' . ( $old ? 'Retraduire' : 'Relire' ) . '</a></td></tr>';
			}
			echo '</tbody></table>';
			$pages = (int) ceil( $n / self::PER_PAGE );
			if ( $pages > 1 ) {
				echo '<nav class="lb-pages">';
				for ( $p = max( 1, $paged - 3 ); $p <= min( $pages, $paged + 3 ); $p++ ) {
					echo $p === $paged ? '<span class="button disabled">' . (int) $p . '</span> ' : '<a class="button" href="' . esc_url( add_query_arg( 'paged', $p ) ) . '">' . (int) $p . '</a> ';
				}
				echo '</nav>';
			}
		}
		echo '</div>';
	}

	private static function script() {
		?>
		<script>
		( function () {
			const go = document.getElementById( 'lb-trad-go' ), stop = document.getElementById( 'lb-trad-stop' ), msg = document.getElementById( 'lb-trad-msg' );
			if ( ! go ) { return; }
			let on = false, total = 0;
			const step = () => {
				if ( ! on ) { return; }
				const body = new URLSearchParams( { action: 'lb_traduire', _ajax_nonce: go.dataset.nonce } );
				fetch( ajaxurl, { method: 'POST', credentials: 'same-origin', body } ).then( r => r.json() ).then( r => {
					if ( ! r.success ) { msg.textContent = r.data || 'Erreur.'; end(); return; }
					const d = r.data; total += d.faites;
					[ 'de', 'it' ].forEach( l => {
						const p = document.querySelector( 'progress[data-lang="' + l + '"]' ), a = document.querySelector( '[data-afaire="' + l + '"]' );
						if ( p ) { p.value = d.counts[ l ].auto + d.counts[ l ].relue; }
						if ( a ) { a.textContent = d.counts[ l ].a_faire.toLocaleString( 'fr-CH' ); }
					} );
					msg.textContent = total + ' traduction(s) faite(s) · ' + Math.max( 0, d.reste ) + ' à faire' + ( d.erreurs ? ' · ' + d.erreurs + ' erreur(s)' : '' ) + ( ! d.faites && d.dernier ? ' · ' + d.dernier : '' );
					if ( d.reste > 0 && ( d.faites || d.erreurs ) ) { setTimeout( step, 500 ); } else { if ( d.reste <= 0 ) { msg.textContent += ' · Terminé.'; } end(); }
				} ).catch( () => { msg.textContent = 'Connexion interrompue : réessayez.'; end(); } );
			};
			const end = () => { on = false; go.hidden = false; stop.hidden = true; };
			go.addEventListener( 'click', () => { on = true; go.hidden = true; stop.hidden = false; msg.textContent = 'Traduction en cours…'; step(); } );
			stop.addEventListener( 'click', end );
		} )();
		</script>
		<?php
	}

	/* ---------- Une question ---------- */

	public static function page_one() {
		$id  = (int) ( $_GET['id'] ?? 0 ); // phpcs:ignore
		$row = LB_API::row( $id );
		if ( ! LB_Admin::header( 'Texte et traductions', $row ? 'Question n° ' . $id . ' · ' . $row['module'] : '' ) ) {
			return;
		}
		$all = LB_Store::all( $id );
		if ( ! $row || empty( $all['fr'] ) ) {
			echo '<p>Cette question n’a pas encore de copie dans LogiQ (elle sera faite à la prochaine comparaison avec Sensei).</p><p><a href="' . esc_url( admin_url( 'admin.php?page=lb-traductions' ) ) . '">← Traductions</a></p></div>';
			return;
		}
		$fr   = $all['fr'];
		$post = esc_url( admin_url( 'admin-post.php' ) );
		$link = get_edit_post_link( $id );
		echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=lb-traductions' ) ) . '">← Traductions</a> · <a href="' . esc_url( admin_url( 'admin.php?page=logibanque&s=' . $id ) ) . '">Classement de la question</a>' . ( $link ? ' · <a href="' . esc_url( $link ) . '">' . ( 'banque' === $row['source'] ? 'Modifier le français' : 'Ouvrir dans Sensei' ) . '</a>' : '' ) . '</p>';
		echo '<div class="lb-tr-grid">';
		echo '<section class="lb-box"><h2>Français <span class="lb-muted">(' . ( self::fr_editable( $id, $row ) ? 'banque de LogiQ' : 'copie de ' . ( 'banque' === $row['source'] ? 'la question propre' : 'Sensei' ) ) . ', ' . esc_html( mysql2date( 'd.m.Y', $fr['maj'] ) ) . ')</span></h2>' . self::view( $fr );
		if ( self::fr_editable( $id, $row ) ) {
			self::fr_form( $id, $fr, $post );
			self::delete_form( $id, $post );
		} elseif ( 'sensei' === $row['source'] ) {
			echo '<p class="lb-muted">Le français se modifie dans Sensei : LogiQ reprend la modification à la prochaine comparaison.</p>';
		}
		echo '</section>';
		foreach ( self::langs() as $l => $name ) {
			$tr  = $all[ $l ] ?? null;
			$st  = LB_Store::state( $fr, $tr );
			$old = LB_Store::outdated( $fr, $tr );
			$lab = array( 'a_faire' => 'à faire', 'auto' => 'traduction automatique, à relire', 'relue' => 'relue', 'erreur' => 'erreur' );
			$d   = ( $tr && ( $old || in_array( $st, array( 'auto', 'relue' ), true ) ) ) ? $tr : null;
			echo '<section class="lb-box" id="lb-' . esc_attr( $l ) . '"><h2>' . esc_html( $name ) . ' <span class="lb-tb lb-tb-' . esc_attr( $old ? 'perime' : $st ) . '">' . esc_html( $old ? 'à refaire : français modifié' : $lab[ $st ] ) . '</span></h2>';
			if ( $old ) {
				echo '<p class="lb-hard">La question a été modifiée en français après cette traduction : la traduction ci-dessous est l’ancienne, elle doit être refaite d’après le nouveau français. En attendant, les jeux affichent la question en français.</p>';
			}
			if ( 'erreur' === $st ) {
				echo '<p class="lb-hard">' . esc_html( $tr['note'] ) . '</p>';
			}
			echo '<form method="post" action="' . $post . '">' . wp_nonce_field( 'lb_trad_save', '_wpnonce', true, false ) . '<input type="hidden" name="action" value="lb_trad_save"><input type="hidden" name="id" value="' . (int) $id . '"><input type="hidden" name="langue" value="' . esc_attr( $l ) . '">'; // phpcs:ignore
			echo self::field( 'titre', 'Question', $d['titre'] ?? '', 2 ); // phpcs:ignore
			if ( '' !== trim( (string) $fr['contenu'] ) ) {
				echo self::field( 'contenu', 'Texte complémentaire (HTML)', $d['contenu'] ?? '', 4 ); // phpcs:ignore
			}
			if ( 'boolean' !== $fr['type'] && $fr['bonnes'] ) {
				echo self::field( 'bonnes', 'gap-fill' === $fr['type'] ? 'Texte à trous (avant||réponse||après)' : ( 'ordering' === $fr['type'] ? 'Éléments dans le bon ordre (un par ligne)' : 'Bonne(s) réponse(s), une par ligne (' . count( $fr['bonnes'] ) . ')' ), implode( "\n", (array) ( $d['bonnes'] ?? array() ) ), max( 2, count( $fr['bonnes'] ) ) ); // phpcs:ignore
			}
			if ( $fr['fausses'] ) {
				echo self::field( 'fausses', 'Mauvaises réponses, une par ligne (' . count( $fr['fausses'] ) . ')', implode( "\n", (array) ( $d['fausses'] ?? array() ) ), max( 2, count( $fr['fausses'] ) ) ); // phpcs:ignore
			}
			echo self::field( 'explication', 'Explication', $d['explication'] ?? '', 3 ); // phpcs:ignore
			echo self::field( 'theme', 'Thème', $d['theme'] ?? '', 1 ); // phpcs:ignore
			echo '<p><button class="button button-primary">Enregistrer et marquer comme relue</button></p></form>';
			echo '<form method="post" action="' . $post . '">' . wp_nonce_field( 'lb_trad_redo', '_wpnonce', true, false ) . '<input type="hidden" name="action" value="lb_trad_redo"><input type="hidden" name="id" value="' . (int) $id . '"><input type="hidden" name="langue" value="' . esc_attr( $l ) . '"><button class="button-link">Faire retraduire par l’IA</button></form></section>'; // phpcs:ignore
		}
		echo '</div></div>';
	}

	/**
	 * Le français se modifie-t-il dans LogiQ ? Oui quand la banque ne suit pas Sensei (sauvegarde importée,
	 * LogiQ autonome) ou que Sensei n'a pas (ou plus) la question ; les questions propres se modifient dans leur éditeur.
	 */
	public static function fr_editable( $id, $row ) {
		if ( 'banque' === ( $row['source'] ?? '' ) ) {
			return false;
		}
		if ( 'fichier' === LB_Sync::source() || ! LB_Sync::sensei_present() ) {
			return true;
		}
		$p = get_post( $id );
		return ! $p || 'question' !== $p->post_type;
	}

	/** Formulaire du texte français (banque autonome). */
	private static function fr_form( $id, $fr, $post ) {
		$t = $fr['type'];
		echo '<details class="lb-fr-edit"' . ( isset( $_GET['fr'] ) ? ' open' : '' ) . '><summary class="button">Modifier le français</summary>'; // phpcs:ignore
		echo '<form method="post" action="' . $post . '">' . wp_nonce_field( 'lb_fr_save', '_wpnonce', true, false ) . '<input type="hidden" name="action" value="lb_fr_save"><input type="hidden" name="id" value="' . (int) $id . '">'; // phpcs:ignore
		echo self::field( 'titre', 'Question (avec l’énoncé complet pour un exercice)', $fr['titre'], 4 ); // phpcs:ignore
		echo self::field( 'contenu', 'Texte complémentaire (HTML : tableau, image… ; vide si rien)', $fr['contenu'], 3 ); // phpcs:ignore
		if ( 'boolean' === $t ) {
			$v = 'true' === strtolower( (string) ( $fr['bonnes'][0] ?? '' ) );
			echo '<p><b>Réponse</b><br><label><input type="radio" name="vrai" value="1"' . checked( $v, true, false ) . '> Vrai</label> <label><input type="radio" name="vrai" value="0"' . checked( $v, false, false ) . '> Faux</label></p>';
		} else {
			$lab = array(
				'gap-fill'    => 'Texte à trous (avant||réponse||après ; réponses possibles séparées par |)',
				'ordering'    => 'Éléments dans le bon ordre, un par ligne',
				'single-line' => 'Réponse attendue',
				'multi-line'  => 'Réponse attendue',
			);
			echo self::field( 'bonnes', $lab[ $t ] ?? 'Bonne(s) réponse(s), une par ligne', implode( "\n", (array) $fr['bonnes'] ), max( 2, count( (array) $fr['bonnes'] ) ) ); // phpcs:ignore
			if ( 'multiple-choice' === $t ) {
				echo self::field( 'fausses', 'Mauvaises réponses, une par ligne', implode( "\n", (array) $fr['fausses'] ), max( 3, count( (array) $fr['fausses'] ) ) ); // phpcs:ignore
			}
		}
		echo self::field( 'explication', 'Explication', $fr['explication'], 3 ); // phpcs:ignore
		echo self::field( 'theme', 'Thème', $fr['theme'], 1 ); // phpcs:ignore
		echo '<p class="lb-muted">Les traductions allemande et italienne de cette question seront à refaire.</p>';
		echo '<p><button class="button button-primary">Enregistrer le français</button></p></form></details>';
	}

	/** Suppression d'une question de la banque autonome (toutes les langues). */
	private static function delete_form( $id, $post ) {
		echo '<details class="lb-fr-edit"><summary class="button-link lb-hard">Supprimer cette question</summary>';
		echo '<form method="post" action="' . $post . '">' . wp_nonce_field( 'lb_fr_delete', '_wpnonce', true, false ) . '<input type="hidden" name="action" value="lb_fr_delete"><input type="hidden" name="id" value="' . (int) $id . '">'; // phpcs:ignore
		echo '<p>La question est retirée de la banque et des jeux, en <b>français</b>, en <b>allemand</b> et en <b>italien</b> (avec son classement et ses mots-clés). Pour seulement l’écarter des jeux, mettez plutôt son statut sur « exclue » (page Questions).</p>';
		echo '<p><label><input type="checkbox" name="confirme" value="1" required> Je confirme : supprimer la question ' . (int) $id . ' dans toutes les langues.</label></p>';
		echo '<p><button class="button">Supprimer la question</button></p></form></details>';
	}

	public static function do_fr_delete() {
		LB_Admin::check( 'lb_fr_delete' );
		$p   = wp_unslash( $_POST );
		$id  = (int) ( $p['id'] ?? 0 );
		$row = LB_API::row( $id );
		if ( ! $row || ! self::fr_editable( $id, $row ) ) {
			LB_Admin::back( 'lb-traductions', 'Cette question ne se supprime pas ici.' );
		}
		if ( empty( $p['confirme'] ) ) {
			wp_safe_redirect( add_query_arg( array( 'page' => 'lb-traduction', 'id' => $id, 'lb_msg' => rawurlencode( 'Pas supprimée : cochez la confirmation.' ) ), admin_url( 'admin.php' ) ) );
			exit;
		}
		LB_Store::delete_questions( array( $id ) );
		LB_API::flush();
		do_action( 'logibanque_question_deleted', $id );
		LB_Admin::back( 'logibanque', 'Question ' . $id . ' supprimée en français, en allemand et en italien.' );
	}

	/** La banque ne suit pas Sensei (sauvegarde importée, édition autonome) : on peut y supprimer des questions. */
	public static function autonome() {
		return 'fichier' === LB_Sync::source() || ! LB_Sync::sensei_present();
	}

	/** Encadré « Questions écartées des jeux » : les supprimer dans les trois langues. */
	private static function purge_box( $post ) {
		$e    = LB_Store::ecartees();
		$ne   = count( $e['exclues'] );
		$nd   = count( $e['doublons'] );
		$gone = count( LB_Store::supprimees() );
		if ( ! $ne && ! $nd && ! $gone ) {
			return;
		}
		echo '<div class="lb-box"><h2>Questions écartées des jeux</h2>';
		if ( $ne || $nd ) {
			$lk = function ( $statut, $n, $txt ) {
				return '<a href="' . esc_url( admin_url( 'admin.php?page=logibanque&statut=' . $statut ) ) . '">' . number_format_i18n( $n ) . ' ' . $txt . '</a>';
			};
			echo '<p>' . number_format_i18n( $ne + $nd ) . ' question(s) ne sont jamais tirées par les jeux : ' . $lk( 'exclu', $ne, 'exclue(s)' ) . ' et ' . $lk( 'doublon', $nd, 'doublon(s) d’une autre question' ) . '. Elles comptent pourtant dans les questions en français et dans les traductions « à faire ».</p>'; // phpcs:ignore
			if ( self::autonome() ) {
				echo '<form method="post" action="' . $post . '">' . wp_nonce_field( 'lb_fr_purge', '_wpnonce', true, false ) . '<input type="hidden" name="action" value="lb_fr_purge">'; // phpcs:ignore
				echo '<p>Les supprimer retire ces questions de la banque en <b>français</b>, en <b>allemand</b> et en <b>italien</b>, avec leur classement et leurs mots-clés (les statistiques sont gardées). <b>Impossible à annuler</b>, sauf en réimportant une sauvegarde après avoir oublié la liste ci-dessous. Une sauvegarde importée plus tard ne les remet pas. Les questions propres ne sont pas touchées.</p>';
				echo '<p><label><input type="checkbox" name="confirme" value="1" required> Je confirme : supprimer ces ' . number_format_i18n( $ne + $nd ) . ' questions dans toutes les langues.</label></p>';
				echo '<p><button class="button">Supprimer les questions écartées</button></p></form>';
			} else {
				echo '<p class="lb-muted">Cette banque suit Sensei : pour retirer ces questions, supprimez-les dans Sensei (elles seraient sinon recopiées à la prochaine comparaison). Elles restent de toute façon hors des jeux.</p>';
			}
		}
		if ( $gone ) {
			echo '<form method="post" action="' . $post . '">' . wp_nonce_field( 'lb_fr_forget', '_wpnonce', true, false ) . '<input type="hidden" name="action" value="lb_fr_forget">'; // phpcs:ignore
			echo '<p class="lb-muted">' . number_format_i18n( $gone ) . ' question(s) supprimée(s) sur ce site : une sauvegarde importée les laisse de côté. <button class="button-link">Oublier cette liste</button> (une sauvegarde pourra alors les remettre).</p></form>';
		}
		echo '</div>';
	}

	public static function do_fr_purge() {
		LB_Admin::check( 'lb_fr_purge' );
		$p = wp_unslash( $_POST );
		if ( ! self::autonome() ) {
			LB_Admin::back( 'lb-traductions', 'Cette banque suit Sensei : supprimez les questions dans Sensei.' );
		}
		if ( empty( $p['confirme'] ) ) {
			LB_Admin::back( 'lb-traductions', 'Rien supprimé : cochez la confirmation.' );
		}
		$e   = LB_Store::ecartees();
		$ids = array_merge( $e['exclues'], $e['doublons'] );
		foreach ( array_chunk( $ids, 200 ) as $chunk ) {
			LB_Store::delete_questions( $chunk );
		}
		LB_API::flush();
		foreach ( $ids as $id ) {
			do_action( 'logibanque_question_deleted', $id );
		}
		LB_Admin::back( 'lb-traductions', number_format_i18n( count( $ids ) ) . ' question(s) supprimée(s) en français, en allemand et en italien (' . count( $e['exclues'] ) . ' exclue(s), ' . count( $e['doublons'] ) . ' doublon(s)).' );
	}

	public static function do_fr_forget() {
		LB_Admin::check( 'lb_fr_forget' );
		LB_Store::forget_supprimees();
		LB_Admin::back( 'lb-traductions', 'Liste des questions supprimées oubliée : une sauvegarde importée pourra les remettre.' );
	}

	public static function do_fr_save() {
		global $wpdb;
		LB_Admin::check( 'lb_fr_save' );
		$p   = wp_unslash( $_POST );
		$id  = (int) ( $p['id'] ?? 0 );
		$fr  = LB_Store::get( $id, 'fr' );
		$row = LB_API::row( $id );
		$go  = function ( $msg, $open = false ) use ( $id ) {
			wp_safe_redirect( add_query_arg( array_filter( array( 'page' => 'lb-traduction', 'id' => $id, 'fr' => $open ? 1 : null, 'lb_msg' => rawurlencode( $msg ) ) ), admin_url( 'admin.php' ) ) );
			exit;
		};
		if ( ! $fr || ! $row || ! self::fr_editable( $id, $row ) ) {
			LB_Admin::back( 'lb-traductions', 'Cette question ne se modifie pas ici.' );
		}
		$lines = function ( $v ) {
			return array_values( array_filter( array_map( 'trim', explode( "\n", str_replace( "\r", '', (string) $v ) ) ), 'strlen' ) );
		};
		$t     = $fr['type'];
		$titre = sanitize_textarea_field( $p['titre'] ?? '' );
		$titre = trim( preg_replace( '/\s+/u', ' ', $titre ) );
		if ( 'boolean' === $t ) {
			$bonnes  = array( ! empty( $p['vrai'] ) ? 'true' : 'false' );
			$fausses = array();
		} else {
			$bonnes  = array_map( array( 'LB_Translate', 'clean' ), $lines( $p['bonnes'] ?? '' ) );
			$fausses = 'multiple-choice' === $t ? array_map( array( 'LB_Translate', 'clean' ), $lines( $p['fausses'] ?? '' ) ) : (array) $fr['fausses'];
		}
		if ( '' === $titre ) {
			$go( 'Pas enregistré : la question est vide.', true );
		}
		if ( 'boolean' !== $t && ! $bonnes ) {
			$go( 'Pas enregistré : il faut au moins une bonne réponse.', true );
		}
		if ( 'gap-fill' === $t && 2 !== substr_count( $bonnes[0], '||' ) ) {
			$go( 'Pas enregistré : le texte à trous doit avoir la forme « avant||réponse||après ».', true );
		}
		$d = array(
			'type'        => $t,
			'titre'       => $titre,
			'contenu'     => wp_kses_post( trim( (string) ( $p['contenu'] ?? '' ) ) ),
			'bonnes'      => $bonnes,
			'fausses'     => $fausses,
			'explication' => sanitize_textarea_field( $p['explication'] ?? '' ),
			'image'       => $fr['image'],
			'theme'       => sanitize_text_field( $p['theme'] ?? '' ),
		);
		LB_Store::put(
			array(
				array_merge(
					$d,
					array(
						'question_id' => $id,
						'langue'      => 'fr',
						'empreinte'   => LB_Store::fingerprint( $d ),
						'etat'        => 'source',
						'note'        => 'Modifiée dans LogiQ le ' . wp_date( 'd.m.Y' ),
					)
				),
			)
		);
		$wpdb->update( LB_DB::t( 'questions' ), array( 'titre' => $titre ), array( 'question_id' => $id ) );
		LB_API::flush();
		do_action( 'logibanque_question_updated', $id );
		$had = false;
		foreach ( array_keys( self::langs() ) as $l ) {
			$x   = LB_Store::get( $id, $l );
			$had = $had || ( $x && '' !== trim( (string) $x['titre'] ) );
		}
		$changed = LB_Store::fingerprint( $d ) !== $fr['empreinte'];
		$go( ! $changed ? 'Français enregistré (rien n’a changé).' : ( $had ? 'Français enregistré. Attention : la traduction en allemand et en italien de cette question doit aussi être refaite (voir ci-dessous).' : 'Français enregistré. La question est à traduire en allemand et en italien.' ) );
	}

	private static function view( $c ) {
		$h = '<p><b>' . esc_html( $c['titre'] ) . '</b> <span class="lb-muted">(' . esc_html( lb_types()[ $c['type'] ] ?? $c['type'] ) . ')</span></p>';
		if ( '' !== trim( (string) $c['contenu'] ) ) {
			$h .= '<div class="lb-tr-content">' . wp_kses_post( $c['contenu'] ) . '</div>';
		}
		if ( $c['image'] ) {
			$h .= '<p><img src="' . esc_url( $c['image'] ) . '" alt="" style="max-width:100%;height:auto"></p>';
		}
		if ( 'boolean' === $c['type'] ) {
			$h .= '<p>Réponse : <b>' . ( 'true' === strtolower( (string) ( $c['bonnes'][0] ?? '' ) ) ? 'Vrai' : 'Faux' ) . '</b></p>';
		} else {
			$h .= '<ul class="lb-list">';
			foreach ( (array) $c['bonnes'] as $b ) {
				$h .= '<li>✓ ' . esc_html( wp_strip_all_tags( $b ) ) . '</li>';
			}
			foreach ( (array) $c['fausses'] as $b ) {
				$h .= '<li class="lb-muted">✗ ' . esc_html( wp_strip_all_tags( $b ) ) . '</li>';
			}
			$h .= '</ul>';
		}
		if ( '' !== $c['explication'] ) {
			$h .= '<p><i>' . esc_html( $c['explication'] ) . '</i></p>';
		}
		return $h . '<p class="lb-muted">Thème : ' . esc_html( $c['theme'] ) . '</p>';
	}

	private static function field( $name, $label, $value, $rows ) {
		return '<p><label><b>' . esc_html( $label ) . '</b><br><textarea name="' . esc_attr( $name ) . '" rows="' . (int) $rows . '" class="large-text">' . esc_textarea( (string) $value ) . '</textarea></label></p>';
	}

	/* ---------- Actions ---------- */

	public static function do_settings() {
		LB_Admin::check( 'lb_trad_settings' );
		$p = wp_unslash( $_POST );
		update_option(
			LB_Translate::OPT,
			array(
				'auto'   => empty( $p['auto'] ) ? 0 : 1,
				'lot'    => max( 1, min( 20, (int) ( $p['lot'] ?? 8 ) ) ),
				'modele' => sanitize_text_field( $p['modele'] ?? '' ),
			),
			false
		);
		delete_transient( 'lb_ai_ok' );
		LB_Admin::back( 'lb-traductions', 'Réglages enregistrés.' );
	}

	public static function do_lot() {
		LB_Admin::check( 'lb_trad_lot' );
		list( $d, $e ) = LB_Translate::run( 25 );
		LB_Admin::back( 'lb-traductions', $d . ' traduction(s) faite(s)' . ( $e ? ', ' . $e . ' en erreur' : '' ) . '.' );
	}

	public static function do_retry() {
		LB_Admin::check( 'lb_trad_retry' );
		$n = LB_Translate::retry_errors();
		LB_Admin::back( 'lb-traductions', $n . ' traduction(s) remise(s) dans la file.' );
	}

	public static function do_save() {
		LB_Admin::check( 'lb_trad_save' );
		$p    = wp_unslash( $_POST );
		$id   = (int) ( $p['id'] ?? 0 );
		$lang = isset( self::langs()[ $p['langue'] ?? '' ] ) ? $p['langue'] : '';
		$fr   = LB_Store::get( $id, 'fr' );
		if ( ! $fr || ! $lang ) {
			LB_Admin::back( 'lb-traductions', 'Question introuvable.' );
		}
		$lines  = function ( $v ) {
			return array_values( array_filter( array_map( 'trim', explode( "\n", str_replace( "\r", '', (string) $v ) ) ), 'strlen' ) );
		};
		$bonnes  = 'boolean' === $fr['type'] ? $fr['bonnes'] : array_map( array( 'LB_Translate', 'clean' ), $lines( $p['bonnes'] ?? '' ) );
		$fausses = array_map( array( 'LB_Translate', 'clean' ), $lines( $p['fausses'] ?? '' ) );
		$titre   = sanitize_text_field( $p['titre'] ?? '' );
		$back    = array( 'id' => $id );
		if ( '' === $titre || ( 'boolean' !== $fr['type'] && count( $bonnes ) !== count( $fr['bonnes'] ) ) || count( $fausses ) !== count( $fr['fausses'] ) ) {
			wp_safe_redirect( add_query_arg( array( 'page' => 'lb-traduction', 'id' => $id, 'lb_msg' => rawurlencode( 'Pas enregistré : il faut la question et le même nombre de réponses qu’en français.' ) ), admin_url( 'admin.php' ) ) . '#lb-' . $lang );
			exit;
		}
		LB_Store::put(
			array(
				array(
					'question_id' => $id,
					'langue'      => $lang,
					'type'        => $fr['type'],
					'titre'       => $titre,
					'contenu'     => wp_kses_post( $p['contenu'] ?? '' ),
					'bonnes'      => $bonnes,
					'fausses'     => $fausses,
					'explication' => sanitize_textarea_field( $p['explication'] ?? '' ),
					'theme'       => sanitize_text_field( $p['theme'] ?? '' ),
					'image'       => $fr['image'],
					'empreinte'   => $fr['empreinte'],
					'etat'        => 'relue',
				),
			)
		);
		wp_safe_redirect( add_query_arg( array( 'page' => 'lb-traduction', 'id' => $id, 'lb_msg' => rawurlencode( strtoupper( $lang ) . ' enregistré et marqué comme relu.' ) ), admin_url( 'admin.php' ) ) . '#lb-' . $lang );
		exit;
	}

	public static function do_redo() {
		global $wpdb;
		LB_Admin::check( 'lb_trad_redo' );
		$p    = wp_unslash( $_POST );
		$id   = (int) ( $p['id'] ?? 0 );
		$lang = isset( self::langs()[ $p['langue'] ?? '' ] ) ? $p['langue'] : '';
		$wpdb->delete( LB_Store::t(), array( 'question_id' => $id, 'langue' => $lang ) );
		if ( LB_Translate::available() ) {
			LB_Translate::batch( array( $id => array( $lang ) ), true );
		}
		wp_safe_redirect( add_query_arg( array( 'page' => 'lb-traduction', 'id' => $id, 'lb_msg' => rawurlencode( 'Traduction refaite.' ) ), admin_url( 'admin.php' ) ) . '#lb-' . $lang );
		exit;
	}
}
