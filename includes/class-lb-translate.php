<?php
/**
 * Traduction des questions en allemand et en italien par l'IA du site (AI Client de WordPress :
 * fournisseur configuré dans Réglages › Connecteurs, par exemple « AI Provider for Anthropic »).
 *
 * - Travail en arrière-plan : toutes les 10 minutes, quelques lots de questions (plusieurs questions par appel,
 *   allemand et italien ensemble), jusqu'à ce que tout soit traduit. Les questions changées dans Sensei
 *   à la comparaison de la semaine sont retraduites.
 * - Une traduction automatique est jouable tout de suite et marquée « à relire » ; corrigée ou validée
 *   dans LogiQ › Traductions, elle devient « relue ».
 * - Filtre « logibanque_traduire » ( null, $prompt, $items ) : renvoyer le texte JSON pour remplacer l'IA (tests, autre moteur).
 *
 * @package LogiBanque
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LB_Translate {

	const CRON = 'lb_traduire';
	const OPT  = 'lb_trad';
	const LOG  = 'lb_trad_journal';

	/**
	 * Adresse de la page « Réglages › Connecteurs » de WordPress, où se met la clé du fournisseur d'IA.
	 * Son adresse change selon la version de WordPress : elle est lue dans le menu Réglages.
	 */
	public static function connectors_url() {
		global $submenu;
		foreach ( (array) ( $submenu['options-general.php'] ?? array() ) as $item ) {
			$slug = (string) ( $item[2] ?? '' );
			if ( false !== stripos( $slug, 'connectors' ) ) {
				return false !== strpos( $slug, '.php' ) ? admin_url( $slug ) : admin_url( 'options-general.php?page=' . $slug );
			}
		}
		if ( file_exists( ABSPATH . 'wp-admin/options-connectors.php' ) ) {
			return admin_url( 'options-connectors.php' );
		}
		return admin_url( 'options-general.php' );
	}

	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval
		add_action( 'init', array( __CLASS__, 'schedule' ) );
		add_action( self::CRON, array( __CLASS__, 'cron' ) );
		add_action( 'wp_ajax_lb_traduire', array( __CLASS__, 'ajax' ) );
	}

	public static function settings() {
		return wp_parse_args( (array) get_option( self::OPT, array() ), array( 'auto' => 1, 'modele' => '', 'lot' => 8 ) );
	}

	public static function schedules( $s ) {
		$s['lb_10min'] = array( 'interval' => 600, 'display' => 'LogiQ : toutes les 10 minutes' );
		return $s;
	}

	public static function schedule() {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + 120, 'lb_10min', self::CRON );
		}
	}

	public static function cron() {
		LB_Sync::maybe_first_run(); // une mise à jour sans visite de l'administration
		$s = self::settings();
		if ( $s['auto'] && ! get_transient( 'lb_sync_lock' ) && self::available() ) {
			self::run( 45 );
		}
	}

	/* ---------- IA du site ---------- */

	/** L'IA du site peut écrire du texte (fournisseur installé et réglé). */
	public static function available( $fresh = false ) {
		if ( has_filter( 'logibanque_traduire' ) ) {
			return true;
		}
		$c = $fresh ? false : get_transient( 'lb_ai_ok' );
		if ( false !== $c ) {
			return 'oui' === $c;
		}
		$ok = false;
		if ( function_exists( 'wp_ai_client_prompt' ) ) {
			try {
				$b  = wp_ai_client_prompt( 'Test' );
				$ok = (bool) $b->is_supported_for_text_generation();
			} catch ( \Throwable $e ) {
				$ok = false;
			}
		}
		set_transient( 'lb_ai_ok', $ok ? 'oui' : 'non', 10 * MINUTE_IN_SECONDS );
		return $ok;
	}

	/** Envoie une demande à l'IA ; texte ou WP_Error. */
	private static function ask( $prompt, $items ) {
		$f = apply_filters( 'logibanque_traduire', null, $prompt, $items );
		if ( null !== $f ) {
			return $f;
		}
		if ( ! function_exists( 'wp_ai_client_prompt' ) ) {
			return new WP_Error( 'lb_ia', 'L’IA de WordPress n’est pas disponible sur ce site (WordPress 7.0 ou plus récent).' );
		}
		try {
			$b = wp_ai_client_prompt( $prompt )->using_temperature( 0.2 )->using_max_tokens( 16000 );
			$m = trim( (string) self::settings()['modele'] );
			if ( '' !== $m ) {
				$b = $b->using_model_preference( $m );
			}
			return $b->generate_text();
		} catch ( \Throwable $e ) {
			return new WP_Error( 'lb_ia', $e->getMessage() );
		}
	}

	private static function rules() {
		return <<<TXT
You translate multiple-choice revision questions for Swiss apprentices in logistics (Logistiker/in EFZ, Logistico/a AFC, about 15 to 20 years old) from French into Swiss German ("de") and Swiss Italian ("it"). The questions come from a Swiss vocational course; keep their meaning, difficulty and tone.

German ("de"): Swiss Standard German — always "ss", never "ß"; formal "Sie"; Swiss guillemets « »; amounts like "CHF 1000.–"; Swiss terminology and official German names of Swiss bodies and laws (e.g. RPLP → LSVA, OFROU → ASTRA, OFDF → BAZG, TVA → MWST, CO → OR, LAA → UVG, LTr → ArG, SUVA stays SUVA, CFC → EFZ, AFP → EBA).
Italian ("it"): Swiss Italian — formal "Lei"; Swiss official Italian names (CFC → AFC, OFROU → USTRA, OFDF → UDSC, RPLP → TTPCP, LAA → LAINF, TVA → IVA, CO → CO, LTr → LL); francs written "fr." or "CHF".

Rules:
- Translate every text field: titre, contenu, bonnes, fausses, explication, theme. Leave empty fields empty.
- Keep HTML tags and attributes exactly as they are; translate only the visible text.
- Keep numbers, units, dates, formulas, module codes (M101, M102.4…), product names and abbreviations that have no official translation.
- "bonnes" and "fausses" must have exactly the same number of items, in the same order, as in French. Do not merge, split, add or drop answers, and do not reveal which answer is right.
- Type "gap-fill": the single item of "bonnes" is "text before||answer||text after"; keep both "||" separators and any "|" between alternative answers.
- Translate only into the languages listed in "langues" for each question.
- Answer with JSON only, no comment and no code fence, in this form:
{"traductions":[{"id":123,"de":{"titre":"…","contenu":"…","bonnes":["…"],"fausses":["…"],"explication":"…","theme":"…"},"it":{…}}]}
TXT;
	}

	/* ---------- Traduction ---------- */

	/**
	 * Traduit des lots pendant au plus $seconds secondes.
	 *
	 * @return array( faites, erreurs, reste )
	 */
	public static function run( $seconds = 40 ) {
		if ( ! self::available() ) {
			return array( 0, 0, -1 );
		}
		if ( get_transient( 'lb_trad_lock' ) ) {
			return array( 0, 0, count( LB_Store::queue( 1000 ) ) );
		}
		set_transient( 'lb_trad_lock', 1, 3 * MINUTE_IN_SECONDS );
		$start = microtime( true );
		$done  = 0;
		$err   = 0;
		self::modules();
		$lot = max( 1, min( 20, (int) self::settings()['lot'] ) );
		while ( microtime( true ) - $start < $seconds ) {
			$q = LB_Store::queue( $lot );
			if ( ! $q ) {
				break;
			}
			list( $d, $e ) = self::batch( $q );
			$done         += $d;
			$err          += $e;
			if ( ! $d && ! $e ) {
				break; // l'IA ne répond pas : on s'arrête jusqu'au prochain passage
			}
			set_transient( 'lb_trad_lock', 1, 3 * MINUTE_IN_SECONDS );
		}
		delete_transient( 'lb_trad_lock' );
		return array( $done, $err, count( LB_Store::queue( 1000 ) ) );
	}

	/**
	 * Un lot : id => array( langues ). Si la réponse du lot est inutilisable, chaque question est refaite seule.
	 *
	 * @return array( traductions enregistrées, erreurs )
	 */
	public static function batch( $queue, $single = false ) {
		$fr    = array();
		$items = array();
		foreach ( $queue as $id => $langs ) {
			$f = LB_Store::get( $id, 'fr' );
			if ( ! $f ) {
				continue;
			}
			$fr[ $id ] = $f;
			$items[]   = array(
				'id'          => (int) $id,
				'type'        => $f['type'],
				'langues'     => array_values( $langs ),
				'titre'       => $f['titre'],
				'contenu'     => $f['contenu'],
				'bonnes'      => 'boolean' === $f['type'] ? array() : $f['bonnes'],
				'fausses'     => $f['fausses'],
				'explication' => $f['explication'],
				'theme'       => $f['theme'],
			);
		}
		if ( ! $items ) {
			return array( 0, 0 );
		}
		$prompt = self::rules() . "\n\nQuestions (JSON):\n" . wp_json_encode( array( 'questions' => $items ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$text   = self::ask( $prompt, $items );
		$data   = is_wp_error( $text ) ? null : self::decode( (string) $text );
		if ( null === $data ) {
			$why = is_wp_error( $text ) ? $text->get_error_message() : 'réponse de l’IA illisible';
			self::log( $why );
			if ( is_wp_error( $text ) ) {
				// L'IA ne répond pas (clé, quota, réseau) : rien n'est marqué, on réessaiera plus tard.
				return array( 0, 0 );
			}
			if ( ! $single && count( $items ) > 1 ) {
				$d = 0;
				$e = 0;
				foreach ( $queue as $id => $langs ) {
					list( $a, $b ) = self::batch( array( $id => $langs ), true );
					$d += $a;
					$e += $b;
				}
				return array( $d, $e );
			}
			foreach ( $queue as $id => $langs ) {
				foreach ( $langs as $l ) {
					self::fail( $id, $l, $fr[ $id ] ?? null, $why );
				}
			}
			return array( 0, count( $queue ) );
		}
		$by   = array();
		$rows = array();
		$err  = 0;
		foreach ( (array) ( $data['traductions'] ?? array() ) as $t ) {
			$by[ (int) ( $t['id'] ?? 0 ) ] = $t;
		}
		foreach ( $queue as $id => $langs ) {
			$f = $fr[ $id ] ?? null;
			if ( ! $f ) {
				continue;
			}
			foreach ( $langs as $l ) {
				$t   = (array) ( $by[ $id ][ $l ] ?? array() );
				$why = self::check( $f, $t );
				if ( $why ) {
					if ( $single ) {
						self::fail( $id, $l, $f, $why );
						++$err;
					} else {
						list( $a, $b ) = self::batch( array( $id => array( $l ) ), true );
						$err          += $b;
						if ( $a ) {
							$rows[] = null; // compté
						}
					}
					continue;
				}
				$rows[] = array(
					'question_id' => (int) $id,
					'langue'      => $l,
					'type'        => $f['type'],
					'titre'       => sanitize_text_field( (string) $t['titre'] ),
					'contenu'     => wp_kses_post( (string) ( $t['contenu'] ?? '' ) ),
					'bonnes'      => 'boolean' === $f['type'] ? $f['bonnes'] : array_map( array( __CLASS__, 'clean' ), (array) $t['bonnes'] ),
					'fausses'     => array_map( array( __CLASS__, 'clean' ), (array) ( $t['fausses'] ?? array() ) ),
					'explication' => sanitize_textarea_field( (string) ( $t['explication'] ?? '' ) ),
					'theme'       => sanitize_text_field( (string) ( $t['theme'] ?? '' ) ),
					'image'       => $f['image'],
					'empreinte'   => $f['empreinte'],
					'etat'        => 'auto',
				);
			}
		}
		$real = array_values( array_filter( $rows ) );
		if ( $real ) {
			LB_Store::put( $real );
		}
		return array( count( $rows ), $err );
	}

	public static function clean( $v ) {
		return wp_kses_post( trim( (string) $v ) );
	}

	/** Contrôle d'une traduction : texte vide ou erreur. */
	private static function check( $f, $t ) {
		if ( ! $t || '' === trim( (string) ( $t['titre'] ?? '' ) ) ) {
			return 'traduction absente de la réponse';
		}
		if ( 'boolean' !== $f['type'] && count( (array) ( $t['bonnes'] ?? array() ) ) !== count( $f['bonnes'] ) ) {
			return 'nombre de bonnes réponses différent du français';
		}
		if ( count( (array) ( $t['fausses'] ?? array() ) ) !== count( $f['fausses'] ) ) {
			return 'nombre de mauvaises réponses différent du français';
		}
		if ( 'gap-fill' === $f['type'] && substr_count( (string) ( $t['bonnes'][0] ?? '' ), '||' ) !== substr_count( (string) ( $f['bonnes'][0] ?? '' ), '||' ) ) {
			return 'texte à trous : séparateurs « || » perdus';
		}
		return '';
	}

	private static function fail( $id, $l, $f, $why ) {
		if ( ! $f ) {
			return;
		}
		LB_Store::put(
			array(
				array(
					'question_id' => (int) $id,
					'langue'      => $l,
					'type'        => $f['type'],
					'titre'       => '',
					'contenu'     => '',
					'bonnes'      => array(),
					'fausses'     => array(),
					'explication' => '',
					'theme'       => '',
					'image'       => '',
					'empreinte'   => $f['empreinte'],
					'etat'        => 'erreur',
					'note'        => $why,
				),
			)
		);
	}

	/** JSON de la réponse (sans bloc de code ni texte autour). */
	public static function decode( $text ) {
		$text = trim( $text );
		$a    = strpos( $text, '{' );
		$b    = strrpos( $text, '}' );
		if ( false === $a || false === $b || $b < $a ) {
			return null;
		}
		$d = json_decode( substr( $text, $a, $b - $a + 1 ), true );
		return is_array( $d ) ? $d : null;
	}

	/** Titres des modules en allemand et en italien (un seul appel pour tous ceux qui manquent). */
	public static function modules() {
		global $wpdb;
		$tm   = LB_DB::t( 'modules' );
		$todo = (array) $wpdb->get_results( "SELECT code, titre FROM $tm WHERE titre <> '' AND (titre_de = '' OR titre_it = '')", ARRAY_A ); // phpcs:ignore
		if ( ! $todo ) {
			return;
		}
		$prompt = "Translate these Swiss logistics course module titles (apprentices Logistiker/in EFZ, Logistico/a AFC) from French into Swiss German (\"de\": ss instead of ß) and Swiss Italian (\"it\"). Keep codes and numbers. Answer with JSON only: {\"modules\":[{\"code\":\"M101\",\"de\":\"…\",\"it\":\"…\"}]}\n\n" . wp_json_encode( array( 'modules' => $todo ), JSON_UNESCAPED_UNICODE );
		$text   = self::ask( $prompt, $todo );
		$data   = is_wp_error( $text ) ? null : self::decode( (string) $text );
		if ( ! $data ) {
			self::log( 'titres des modules : ' . ( is_wp_error( $text ) ? $text->get_error_message() : 'réponse illisible' ) );
			return;
		}
		foreach ( (array) ( $data['modules'] ?? array() ) as $m ) {
			if ( ! empty( $m['code'] ) && ! empty( $m['de'] ) && ! empty( $m['it'] ) ) {
				$wpdb->update( $tm, array( 'titre_de' => sanitize_text_field( $m['de'] ), 'titre_it' => sanitize_text_field( $m['it'] ) ), array( 'code' => sanitize_text_field( $m['code'] ) ) );
			}
		}
		LB_API::flush();
	}

	/** Dernières erreurs de l'IA (pour la page Traductions). */
	private static function log( $msg ) {
		$l   = (array) get_option( self::LOG, array() );
		$l[] = array( current_time( 'mysql' ), mb_substr( wp_strip_all_tags( (string) $msg ), 0, 300 ) );
		update_option( self::LOG, array_slice( $l, -10 ), false );
	}

	/** Remet les traductions en erreur dans la file. */
	public static function retry_errors() {
		global $wpdb;
		return (int) $wpdb->query( 'DELETE FROM ' . LB_Store::t() . " WHERE langue IN ('de','it') AND etat = 'erreur'" ); // phpcs:ignore
	}

	/** Bouton « Traduire en continu » : un passage de 20 secondes, appelé en boucle par la page. */
	public static function ajax() {
		check_ajax_referer( 'lb_traduire' );
		if ( ! lb_can_manage() ) {
			wp_send_json_error( 'Accès refusé.' );
		}
		if ( ! self::available( true ) ) {
			wp_send_json_error( 'Aucune IA n’est réglée sur le site.' );
		}
		list( $d, $e, $rest ) = self::run( 20 );
		$c                    = LB_Store::counts();
		$log                  = (array) get_option( self::LOG, array() );
		wp_send_json_success(
			array(
				'faites'  => $d,
				'erreurs' => $e,
				'reste'   => $rest,
				'counts'  => $c,
				'dernier' => $log ? end( $log )[1] : '',
			)
		);
	}
}
