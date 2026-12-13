<?php
/**
 * Traduction par fichiers : exporter les questions à traduire, les faire traduire hors du site
 * (par exemple en déposant les fichiers dans une conversation avec Claude), puis importer les traductions.
 *
 * Fichier « logiq-traduction » (JSON) : consignes de traduction, modules, et pour chaque question
 * son numéro, l'empreinte du français, le texte français et les champs allemand et italien à remplir.
 * À l'import, chaque traduction passe les mêmes contrôles que celles de l'IA du site ;
 * une question dont le français a changé depuis l'export est laissée de côté.
 *
 * @package LogiBanque
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LB_Trad_File {

	const FORMAT = 'logiq-traduction';
	const REPORT = 'lb_trad_import_report';
	const FIELDS = array( 'titre', 'contenu', 'bonnes', 'fausses', 'explication', 'theme' );

	public static function init() {
		add_action( 'admin_post_lb_trad_export', array( __CLASS__, 'do_export' ) );
		add_action( 'admin_post_lb_trad_import', array( __CLASS__, 'do_import' ) );
		add_action( 'admin_post_lb_trad_modele', array( __CLASS__, 'do_modele' ) );
	}

	/* ---------- Export ---------- */

	/** Consignes écrites dans chaque fichier, pour la personne ou l'IA qui traduit. */
	private static function consignes( $langs, $relecture ) {
		$names = array( 'de' => 'allemand de Suisse (champ "de")', 'it' => 'italien de Suisse (champ "it")' );
		$to    = implode( ' et ', array_intersect_key( $names, array_flip( $langs ) ) );
		return array(
			'Traduire les questions de ce fichier du français vers : ' . $to . '. Questions de révision pour apprenti·e·s logisticien·ne·s CFC en Suisse (Logistiker/in EFZ, Logistico/a AFC), 15 à 20 ans : garder le sens, la difficulté et le ton.',
			$relecture
				? 'Les champs "de" et "it" contiennent déjà une traduction automatique : la relire et la corriger si besoin (sens, termes suisses, fautes), sinon la laisser telle quelle.'
				: 'Remplir les champs "de" et "it" de chaque question ; ne rien changer dans "fr", "id", "empreinte", "type" ni "module".',
			'Allemand : allemand standard de Suisse — toujours « ss », jamais « ß » ; vouvoiement « Sie » ; guillemets « » ; montants « CHF 1000.– » ; noms officiels suisses (RPLP → LSVA, OFROU → ASTRA, OFDF → BAZG, TVA → MWST, CO → OR, LAA → UVG, LTr → ArG, SUVA reste SUVA, CFC → EFZ, AFP → EBA).',
			'Italien : italien de Suisse — vouvoiement « Lei » ; noms officiels suisses (CFC → AFC, OFROU → USTRA, OFDF → UDSC, RPLP → TTPCP, LAA → LAINF, TVA → IVA, CO → CO, LTr → LL) ; francs « fr. » ou « CHF ».',
			'Traduire tous les champs de texte : titre, contenu, bonnes, fausses, explication, theme. Un champ vide en français reste vide.',
			'Garder exactement les balises HTML et leurs attributs ; ne traduire que le texte visible. Garder les nombres, unités, dates, formules, codes de modules (M101, M102.4…) et abréviations sans traduction officielle.',
			'"bonnes" et "fausses" : exactement le même nombre d\'éléments, dans le même ordre qu\'en français ; ne rien fusionner, couper, ajouter ni enlever, et ne pas révéler la bonne réponse.',
			'Type "gap-fill" (texte à trous) : l\'élément unique de "bonnes" est « texte avant||réponse||texte après » ; garder les deux séparateurs « || » et les « | » entre réponses possibles.',
			'Type "boolean" (vrai ou faux) : "bonnes" reste vide ; traduire seulement l\'énoncé, l\'explication et le thème.',
			'Modules : remplir "de" et "it" avec le titre traduit (garder le code).',
			'Rendre le fichier complet, au même format JSON (mêmes clés), sans commentaire : il sera importé dans LogiQ › Traductions › « Importer des traductions ». Plusieurs fichiers peuvent être importés ensemble (ou dans un zip).',
		);
	}

	public static function do_export() {
		LB_Admin::check( 'lb_trad_export' );
		global $wpdb;
		$quoi   = sanitize_key( wp_unslash( $_POST['quoi'] ?? 'a_faire' ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$langs  = array_values( array_intersect( array( 'de', 'it' ), array_map( 'sanitize_key', (array) wp_unslash( $_POST['langues'] ?? array() ) ) ) ); // phpcs:ignore
		$module = sanitize_text_field( wp_unslash( $_POST['module'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$taille = max( 10, min( 500, (int) ( $_POST['taille'] ?? 50 ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$jeu    = ! empty( $_POST['jouables'] ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! $langs ) {
			LB_Admin::back( 'lb-traductions', 'Choisissez au moins une langue.' );
		}
		$ids = self::select( $quoi, $langs, $module, $jeu );
		if ( ! $ids ) {
			LB_Admin::back( 'lb-traductions', 'Aucune question à exporter avec ces choix.' );
		}
		$relecture = 'a_relire' === $quoi || 'toutes' === $quoi;
		$chunks    = array_chunk( $ids, $taille );
		$n         = count( $chunks );
		$stamp     = wp_date( 'Y-m-d' );
		$files     = array();
		$tm        = LB_DB::t( 'modules' );
		foreach ( $chunks as $i => $chunk ) {
			$qs   = array();
			$mods = array();
			foreach ( $chunk as $id ) {
				$q = self::item( $id, $langs, $relecture );
				if ( $q ) {
					$qs[]                   = $q;
					$mods[ $q['module'] ] = 1;
				}
			}
			$mrows = array();
			if ( $mods ) {
				$in = implode( ',', array_fill( 0, count( $mods ), '%s' ) );
				foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT code, titre, titre_de, titre_it FROM $tm WHERE code IN ($in) ORDER BY code", array_keys( $mods ) ), ARRAY_A ) as $m ) { // phpcs:ignore
					$row = array( 'code' => $m['code'], 'fr' => $m['titre'] );
					foreach ( $langs as $l ) {
						$row[ $l ] = (string) $m[ 'titre_' . $l ];
					}
					$mrows[] = $row;
				}
			}
			$doc  = array(
				'format'    => self::FORMAT,
				'version'   => 1,
				'site'      => home_url(),
				'date'      => gmdate( 'c' ),
				'fichier'   => ( $i + 1 ) . '/' . $n,
				'langues'   => $langs,
				'relecture' => $relecture,
				'consignes' => self::consignes( $langs, $relecture ),
				'modules'   => $mrows,
				'questions' => $qs,
			);
			$name           = sprintf( 'logiq-traduction-%s-%s-%03d.json', $stamp, implode( '-', $langs ), $i + 1 );
			$files[ $name ] = wp_json_encode( $doc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT );
		}
		nocache_headers();
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		if ( 1 === count( $files ) || ! class_exists( 'ZipArchive' ) ) {
			$name = key( $files );
			header( 'Content-Type: application/json; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="' . $name . '"' );
			echo reset( $files ); // phpcs:ignore
			exit;
		}
		$tmp = wp_tempnam( 'logiq-traduction.zip' );
		$zip = new ZipArchive();
		$zip->open( $tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE );
		foreach ( $files as $name => $json ) {
			$zip->addFromString( $name, $json );
		}
		$zip->addFromString( 'LISEZMOI.txt', "Fichiers de traduction LogiQ (" . count( $ids ) . " questions, $n fichiers de $taille questions au plus).\n\n1. Donnez les fichiers un par un (ou quelques-uns à la fois) à Claude : « Traduis ce fichier LogiQ en suivant ses consignes et rends-moi le fichier JSON complet. »\n2. Importez les fichiers rendus dans LogiQ › Traductions › « Importer des traductions » (plusieurs fichiers ou un zip).\n\nLes consignes de traduction sont écrites au début de chaque fichier (clé \"consignes\").\nCes fichiers contiennent le matériel de cours : gardez-les privés.\n" );
		$zip->close();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="logiq-traduction-' . $stamp . '-' . implode( '-', $langs ) . '.zip"' );
		header( 'Content-Length: ' . filesize( $tmp ) );
		readfile( $tmp ); // phpcs:ignore
		@unlink( $tmp ); // phpcs:ignore
		exit;
	}

	/**
	 * Numéros des questions à exporter.
	 *
	 * @param string $quoi a_faire (pas traduites, plus à jour ou en erreur), a_relire (traduction automatique), toutes.
	 * @param bool   $jeu  Seulement les questions que les jeux peuvent tirer (ni exclues ni doublons).
	 */
	private static function select( $quoi, $langs, $module, $jeu ) {
		global $wpdb;
		$t     = LB_Store::t();
		$tq    = LB_DB::t( 'questions' );
		$conds = array();
		foreach ( $langs as $l ) {
			$x = "(SELECT 1 FROM $t x WHERE x.question_id = f.question_id AND x.langue = '$l' AND x.empreinte = f.empreinte AND x.etat %s)";
			if ( 'a_faire' === $quoi ) {
				$conds[] = 'NOT EXISTS ' . sprintf( $x, "IN ('auto','relue')" );
			} elseif ( 'a_relire' === $quoi ) {
				$conds[] = 'EXISTS ' . sprintf( $x, "= 'auto'" );
			}
		}
		$where = "f.langue = 'fr'";
		if ( $conds ) {
			$where .= ' AND (' . implode( ' OR ', $conds ) . ')';
		}
		if ( $module ) {
			$where .= $wpdb->prepare( ' AND q.module = %s', $module );
		}
		if ( $jeu ) {
			$where .= " AND q.statut <> 'exclu' AND q.doublon_de = 0";
		}
		return array_map( 'intval', (array) $wpdb->get_col( "SELECT f.question_id FROM $t f JOIN $tq q ON q.question_id = f.question_id WHERE $where ORDER BY q.module, f.question_id" ) ); // phpcs:ignore
	}

	private static function item( $id, $langs, $relecture ) {
		$f = LB_Store::get( $id, 'fr' );
		if ( ! $f ) {
			return null;
		}
		$row  = LB_API::row( $id );
		$text = function ( $c, $type ) {
			return array(
				'titre'       => (string) $c['titre'],
				'contenu'     => (string) $c['contenu'],
				'bonnes'      => 'boolean' === $type ? array() : array_values( (array) $c['bonnes'] ),
				'fausses'     => array_values( (array) $c['fausses'] ),
				'explication' => (string) $c['explication'],
				'theme'       => (string) $c['theme'],
			);
		};
		$q = array(
			'id'        => (int) $id,
			'empreinte' => $f['empreinte'],
			'type'      => $f['type'],
			'module'    => (string) ( $row['module'] ?? '' ),
			'fr'        => $text( $f, $f['type'] ),
		);
		foreach ( $langs as $l ) {
			$x = $relecture ? LB_Store::get( $id, $l ) : null;
			if ( $x && $x['empreinte'] === $f['empreinte'] && in_array( $x['etat'], array( 'auto', 'relue' ), true ) ) {
				$q[ $l ] = $text( $x, $f['type'] );
			} else {
				$q[ $l ] = array_map(
					function ( $v ) {
						return is_array( $v ) ? array() : '';
					},
					$text( $f, $f['type'] )
				);
			}
		}
		return $q;
	}

	/**
	 * Modèle de fichier de traduction (questions inventées, numéros fictifs) :
	 * « vide » = comme un export, à remplir ; « rempli » = ce que LogiQ attend à l'import.
	 * Les consignes sont celles de l'export actuel.
	 */
	public static function do_modele() {
		LB_Admin::check( 'lb_trad_modele' );
		$rempli = 'rempli' === sanitize_key( wp_unslash( $_GET['type'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$data   = json_decode( (string) file_get_contents( LB_DIR . 'data/modele-traduction.json' ), true ); // phpcs:ignore
		if ( ! is_array( $data ) ) {
			LB_Admin::back( 'lb-traductions', 'Le modèle est introuvable dans l’extension.' );
		}
		$langs = array( 'de', 'it' );
		$mods  = (array) $data['modules'];
		$qs    = (array) $data['questions'];
		if ( ! $rempli ) {
			foreach ( $mods as &$m ) {
				$m['de'] = '';
				$m['it'] = '';
			}
			unset( $m );
			foreach ( $qs as &$q ) {
				foreach ( $langs as $l ) {
					$q[ $l ] = array( 'titre' => '', 'contenu' => '', 'bonnes' => array(), 'fausses' => array(), 'explication' => '', 'theme' => '' );
				}
			}
			unset( $q );
		}
		$doc = array(
			'format'    => self::FORMAT,
			'version'   => 1,
			'site'      => 'modèle (questions inventées, numéros fictifs : à ne pas importer)',
			'date'      => gmdate( 'c' ),
			'fichier'   => '1/1',
			'langues'   => $langs,
			'relecture' => false,
			'consignes' => self::consignes( $langs, false ),
			'modules'   => $mods,
			'questions' => $qs,
		);
		nocache_headers();
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="logiq-traduction-modele-' . ( $rempli ? 'rempli' : 'a-remplir' ) . '.json"' );
		echo wp_json_encode( $doc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ); // phpcs:ignore
		exit;
	}

	/* ---------- Import ---------- */

	public static function do_import() {
		LB_Admin::check( 'lb_trad_import' );
		$relue = ! empty( $_POST['relue'] ); // phpcs:ignore WordPress.Security.NonceVerification
		$docs  = array();
		$bad   = array();
		$f     = $_FILES['fichiers'] ?? null; // phpcs:ignore
		if ( $f && is_array( $f['name'] ) ) {
			foreach ( $f['name'] as $i => $name ) {
				$tmp = $f['tmp_name'][ $i ] ?? '';
				if ( ! $tmp || ! is_uploaded_file( $tmp ) ) {
					continue;
				}
				$name = sanitize_file_name( $name );
				if ( '.zip' === strtolower( substr( $name, -4 ) ) && class_exists( 'ZipArchive' ) ) {
					$zip = new ZipArchive();
					if ( true === $zip->open( $tmp ) ) {
						for ( $k = 0; $k < $zip->numFiles; $k++ ) {
							$n = (string) $zip->getNameIndex( $k );
							if ( '.json' === strtolower( substr( $n, -5 ) ) ) {
								$docs[ basename( $n ) ] = (string) $zip->getFromIndex( $k );
							}
						}
						$zip->close();
					} else {
						$bad[] = $name . ' : zip illisible';
					}
				} else {
					$docs[ $name ] = (string) file_get_contents( $tmp ); // phpcs:ignore
				}
			}
		}
		if ( ! $docs ) {
			LB_Admin::back( 'lb-traductions', 'Choisissez un ou plusieurs fichiers de traduction (.json, ou .zip de fichiers .json).' );
		}
		$rep = array(
			'date'     => current_time( 'mysql' ),
			'fichiers' => 0,
			'relue'    => $relue,
			'ok'       => array( 'de' => 0, 'it' => 0 ),
			'vides'    => 0,
			'change'   => 0,
			'inconnu'  => 0,
			'modules'  => 0,
			'gardees'  => 0,
			'erreurs'  => array(),
		);
		foreach ( $docs as $name => $json ) {
			$d = json_decode( $json, true );
			if ( ! is_array( $d ) ) {
				$d = LB_Translate::decode( $json ); // texte autour du JSON, bloc de code…
			}
			if ( ! is_array( $d ) || self::FORMAT !== ( $d['format'] ?? '' ) || ! isset( $d['questions'] ) ) {
				$bad[] = $name . ' : pas un fichier de traduction LogiQ (JSON illisible ou format différent)';
				continue;
			}
			++$rep['fichiers'];
			self::import_doc( $d, $relue, $rep, $name );
		}
		$rep['erreurs'] = array_merge( $bad, $rep['erreurs'] );
		update_option( self::REPORT, $rep, false );
		LB_API::flush();
		$msg = sprintf(
			'%d fichier(s) lu(s) : %d traduction(s) allemande(s) et %d italienne(s) enregistrée(s)%s.',
			$rep['fichiers'],
			$rep['ok']['de'],
			$rep['ok']['it'],
			$relue ? ', marquées relues' : ', marquées à relire'
		);
		LB_Admin::back( 'lb-traductions', $msg . ( $rep['erreurs'] || $rep['change'] ? ' Voir le compte rendu de l’import.' : '' ) );
	}

	private static function import_doc( $d, $relue, &$rep, $name ) {
		global $wpdb;
		$rows = array();
		$when = wp_date( 'd.m.Y' );
		foreach ( (array) $d['questions'] as $q ) {
			$id = (int) ( $q['id'] ?? 0 );
			$fr = $id ? LB_Store::get( $id, 'fr' ) : null;
			if ( ! $fr ) {
				++$rep['inconnu'];
				continue;
			}
			if ( (string) ( $q['empreinte'] ?? '' ) !== (string) $fr['empreinte'] ) {
				++$rep['change']; // le français a changé depuis l'export : à réexporter
				continue;
			}
			foreach ( array( 'de', 'it' ) as $l ) {
				$t = isset( $q[ $l ] ) && is_array( $q[ $l ] ) ? $q[ $l ] : null;
				if ( ! $t || '' === trim( (string) ( $t['titre'] ?? '' ) ) ) {
					if ( $t ) {
						++$rep['vides'];
					}
					continue;
				}
				$t['bonnes']  = array_values( array_map( 'strval', (array) ( $t['bonnes'] ?? array() ) ) );
				$t['fausses'] = array_values( array_map( 'strval', (array) ( $t['fausses'] ?? array() ) ) );
				$why          = LB_Translate::check( $fr, $t );
				if ( $why ) {
					if ( count( $rep['erreurs'] ) < 40 ) {
						$rep['erreurs'][] = $name . ' — question ' . $id . ' (' . $l . ') : ' . $why;
					}
					continue;
				}
				$old = LB_Store::get( $id, $l );
				if ( $old && 'relue' === $old['etat'] && $old['empreinte'] === $fr['empreinte'] && ! $relue ) {
					++$rep['gardees']; // une traduction déjà relue n'est pas remplacée par une traduction à relire
					continue;
				}
				$rows[] = array(
					'question_id' => $id,
					'langue'      => $l,
					'type'        => $fr['type'],
					'titre'       => sanitize_text_field( (string) $t['titre'] ),
					'contenu'     => wp_kses_post( (string) ( $t['contenu'] ?? '' ) ),
					'bonnes'      => 'boolean' === $fr['type'] ? $fr['bonnes'] : array_map( array( 'LB_Translate', 'clean' ), $t['bonnes'] ),
					'fausses'     => array_map( array( 'LB_Translate', 'clean' ), $t['fausses'] ),
					'explication' => sanitize_textarea_field( (string) ( $t['explication'] ?? '' ) ),
					'theme'       => sanitize_text_field( (string) ( $t['theme'] ?? '' ) ),
					'image'       => $fr['image'],
					'empreinte'   => $fr['empreinte'],
					'etat'        => $relue ? 'relue' : 'auto',
					'note'        => 'Fichier de traduction importé le ' . $when,
				);
				++$rep['ok'][ $l ];
			}
			if ( count( $rows ) >= 200 ) {
				LB_Store::put( $rows );
				$rows = array();
			}
		}
		if ( $rows ) {
			LB_Store::put( $rows );
		}
		$tm = LB_DB::t( 'modules' );
		foreach ( (array) ( $d['modules'] ?? array() ) as $m ) {
			$set = array();
			foreach ( array( 'de', 'it' ) as $l ) {
				if ( ! empty( $m[ $l ] ) && is_string( $m[ $l ] ) ) {
					$set[ 'titre_' . $l ] = sanitize_text_field( $m[ $l ] );
				}
			}
			if ( $set && ! empty( $m['code'] ) && is_string( $m['code'] ) && $wpdb->update( $tm, $set, array( 'code' => sanitize_text_field( $m['code'] ) ) ) ) {
				++$rep['modules'];
			}
		}
	}

	/* ---------- Affichage (page Traductions) ---------- */

	public static function box() {
		global $wpdb;
		$post = esc_url( admin_url( 'admin-post.php' ) );
		$mods = (array) $wpdb->get_results( 'SELECT code, titre FROM ' . LB_DB::t( 'modules' ) . ' ORDER BY code', ARRAY_A ); // phpcs:ignore
		echo '<div class="lb-box" id="lb-trad-fichiers"><h2>Traduire avec Claude (par fichiers)</h2>';
		echo '<p>Exportez les questions à traduire, donnez les fichiers à Claude (« Traduis ce fichier LogiQ en suivant ses consignes et rends-moi le fichier JSON complet »), puis importez les fichiers rendus. Les consignes de traduction (allemand et italien de Suisse, réponses, HTML, textes à trous) sont écrites dans chaque fichier. Les fichiers contiennent le matériel de cours : gardez-les privés.</p>';
		echo '<form method="post" action="' . $post . '" class="lb-grid">' . wp_nonce_field( 'lb_trad_export', '_wpnonce', true, false ) . '<input type="hidden" name="action" value="lb_trad_export">'; // phpcs:ignore
		echo '<p><b>1. Exporter</b></p>';
		echo '<p><label>Questions : <select name="quoi"><option value="a_faire">à traduire</option><option value="a_relire">à relire (traduites par l’IA)</option><option value="toutes">toutes</option></select></label> <span class="description">« À traduire » : pas encore traduites, en erreur, ou dont le français a changé. « À relire » et « toutes » : la traduction actuelle est dans le fichier, à corriger.</span></p>';
		echo '<p>Langues : <label><input type="checkbox" name="langues[]" value="de" checked> allemand</label> <label><input type="checkbox" name="langues[]" value="it" checked> italien</label></p>';
		echo '<p><label>Module : <select name="module"><option value="">tous</option>';
		foreach ( $mods as $m ) {
			echo '<option value="' . esc_attr( $m['code'] ) . '">' . esc_html( $m['code'] . ' – ' . $m['titre'] ) . '</option>';
		}
		echo '</select></label></p>';
		echo '<p><label>Questions par fichier : <select name="taille"><option>25</option><option selected>50</option><option>100</option><option>200</option></select></label> <span class="description">50 convient bien pour une conversation avec Claude ; s’il y a plusieurs fichiers, vous recevez un zip.</span></p>';
		echo '<p><label><input type="checkbox" name="jouables" value="1" checked> Seulement les questions que les jeux peuvent tirer (sans les exclues ni les doublons)</label></p>';
		echo '<p><button class="button button-primary">Exporter les questions à traduire</button></p></form>';
		$modele = wp_nonce_url( admin_url( 'admin-post.php?action=lb_trad_modele' ), 'lb_trad_modele' );
		echo '<p class="lb-modele"><b>Modèle de fichier :</b> <a class="button button-small" href="' . esc_url( add_query_arg( 'type', 'vide', $modele ) ) . '">Télécharger le modèle à remplir</a> <a class="button button-small" href="' . esc_url( add_query_arg( 'type', 'rempli', $modele ) ) . '">Télécharger le modèle rempli</a><br><span class="description">Cinq questions inventées (QCM avec HTML, texte à trous, vrai ou faux, calcul, remise en ordre) : le modèle à remplir a la forme d’un export, le modèle rempli montre ce que LogiQ attend à l’import. Pour voir le format ou essayer Claude, pas pour importer (numéros fictifs).</span></p>';

		echo '<form method="post" enctype="multipart/form-data" action="' . $post . '">' . wp_nonce_field( 'lb_trad_import', '_wpnonce', true, false ) . '<input type="hidden" name="action" value="lb_trad_import">'; // phpcs:ignore
		echo '<p><b>2. Importer des traductions</b></p>';
		echo '<p><label>Fichiers rendus (.json, plusieurs à la fois, ou un .zip) : <input type="file" name="fichiers[]" multiple accept=".json,.zip,application/json,application/zip"></label></p>';
		echo '<p><label><input type="checkbox" name="relue" value="1"> Marquer ces traductions comme <b>relues</b> (je les ai vérifiées) ; sinon elles sont marquées <b>à relire</b>.</label></p>';
		echo '<p><button class="button">Importer des traductions</button></p></form>';
		echo self::report_html(); // phpcs:ignore
		echo '</div>';
	}

	public static function report_html() {
		$r = (array) get_option( self::REPORT, array() );
		if ( empty( $r['date'] ) ) {
			return '';
		}
		$li = array(
			(int) $r['fichiers'] . ' fichier(s) lu(s)',
			(int) $r['ok']['de'] . ' traduction(s) allemande(s) et ' . (int) $r['ok']['it'] . ' italienne(s) enregistrée(s), ' . ( $r['relue'] ? 'marquées relues' : 'marquées à relire' ),
		);
		if ( $r['modules'] ) {
			$li[] = (int) $r['modules'] . ' titre(s) de module mis à jour';
		}
		if ( ! empty( $r['gardees'] ) ) {
			$li[] = (int) $r['gardees'] . ' traduction(s) déjà relue(s) gardée(s) (cochez « relues » pour les remplacer)';
		}
		if ( $r['vides'] ) {
			$li[] = (int) $r['vides'] . ' traduction(s) vide(s) dans les fichiers, ignorée(s)';
		}
		if ( $r['change'] ) {
			$li[] = (int) $r['change'] . ' question(s) laissée(s) de côté : le français a changé depuis l’export (à exporter de nouveau)';
		}
		if ( $r['inconnu'] ) {
			$li[] = (int) $r['inconnu'] . ' question(s) inconnue(s) dans cette banque';
		}
		$h = '<h3>Dernier import de traductions : ' . esc_html( mysql2date( 'd.m.Y H:i', $r['date'] ) ) . '</h3><ul class="lb-list"><li>' . implode( '</li><li>', array_map( 'esc_html', $li ) ) . '</li></ul>';
		if ( $r['erreurs'] ) {
			$h .= '<div class="notice notice-warning inline"><p><b>Pas importées (la traduction actuelle est gardée) :</b></p><ul class="lb-list"><li>' . implode( '</li><li>', array_map( 'esc_html', (array) $r['erreurs'] ) ) . '</li></ul></div>';
		}
		return $h;
	}
}
