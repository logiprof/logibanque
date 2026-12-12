<?php
/**
 * Contenu d'une question pour une appli de jeu : texte, image, propositions, réponse, explication.
 * Lit la copie gardée dans la banque (LB_Store), en français, allemand ou italien ; Sensei n'est
 * lu que lors des comparaisons (LB_Sync), jamais pendant une partie.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LB_Content {

	const CPT = 'lb_question';

	/** Type d'une question : taxonomie Sensei « question-type » ou méta « _lb_type » pour une question propre. */
	public static function type( $id ) {
		$post = get_post( $id );
		if ( $post && self::CPT === $post->post_type ) {
			$t = (string) get_post_meta( $id, '_lb_type', true );
			return isset( lb_types()[ $t ] ) ? $t : 'multiple-choice';
		}
		$terms = wp_get_post_terms( $id, 'question-type', array( 'fields' => 'slugs' ) );
		if ( is_wp_error( $terms ) || ! $terms ) {
			return 'multiple-choice';
		}
		return (string) $terms[0];
	}

	/** Libellés vrai / faux par langue. */
	public static function bool_labels( $lang ) {
		$l = array(
			'fr' => array( 'Vrai', 'Faux' ),
			'de' => array( 'Richtig', 'Falsch' ),
			'it' => array( 'Vero', 'Falso' ),
		);
		return $l[ $lang ] ?? $l['fr'];
	}

	/**
	 * Données d'une question pour l'appli, lues dans la copie de la banque (jamais dans Sensei).
	 *
	 * @param int    $id          ID de la question (Sensei ou propre).
	 * @param bool   $with_answer Inclure la réponse et l'explication.
	 * @param int    $seed        Graine pour mélanger les propositions (même ordre pour un même tirage, dans toutes les langues).
	 * @param string $lang        fr, de ou it ; sans traduction à jour, la question est donnée en français (clé « langue »).
	 */
	public static function payload( $id, $with_answer = false, $seed = 0, $lang = 'fr' ) {
		$row  = LB_API::row( $id );
		$lang = in_array( $lang, array( 'fr', 'de', 'it' ), true ) ? $lang : 'fr';
		$fr   = LB_Store::get( $id, 'fr' );
		if ( ! $fr && $row ) {
			// Pas encore de copie (avant la première comparaison) : on la fait pour cette question.
			if ( 'banque' === $row['source'] ) {
				LB_Store::refresh_own( $id );
			} else {
				LB_Sync::copy_one( $id );
			}
			$fr = LB_Store::get( $id, 'fr' );
		}
		$c    = $fr;
		$used = 'fr';
		if ( 'fr' !== $lang && $fr ) {
			$tr = LB_Store::get( $id, $lang );
			if ( $tr && in_array( LB_Store::state( $fr, $tr ), array( 'auto', 'relue' ), true ) ) {
				$c    = $tr;
				$used = $lang;
			}
		}
		$out = array(
			'id'       => (int) $id,
			'source'   => $row['source'] ?? 'sensei',
			'langue'   => $used,
			'a_relire' => 'fr' !== $used && 'auto' === ( $c['etat'] ?? '' ),
			'type'     => 'single-line',
			'texte'    => $row['titre'] ?? '',
			'contenu'  => '',
			'image'    => '',
			'choix'    => array(),
		);
		if ( $c ) {
			$type           = (string) $c['type'];
			$out['type']    = $type;
			$out['texte']   = (string) $c['titre'];
			$out['contenu'] = (string) $c['contenu'];
			$out['image']   = (string) $c['image'];
			$right          = array_values( (array) $c['bonnes'] );
			$wrong          = array_values( (array) $c['fausses'] );
			$answer         = array();
			$seed           = $seed ? $seed : $id;
			switch ( $type ) {
				case 'multiple-choice':
					// Ordre tiré d'après la position (pas le texte) : le même dans les trois langues.
					$all     = array_merge( $right, $wrong );
					$order   = self::shuffle( array_keys( $all ), $seed );
					$letters = range( 'A', 'Z' );
					foreach ( $order as $i => $k ) {
						$t              = wp_strip_all_tags( $all[ $k ] );
						$out['choix'][] = array( 'lettre' => $letters[ $i ] ?? '', 'texte' => $t );
						if ( $k < count( $right ) ) {
							$answer[] = ( $letters[ $i ] ?? '' ) . ' · ' . $t;
						}
					}
					break;
				case 'boolean':
					$b            = self::bool_labels( $used );
					$out['choix'] = array(
						array( 'lettre' => 'V', 'texte' => $b[0] ),
						array( 'lettre' => 'F', 'texte' => $b[1] ),
					);
					$answer[]     = ( 'true' === strtolower( (string) ( $fr['bonnes'][0] ?? '' ) ) ) ? $b[0] : $b[1];
					break;
				case 'gap-fill':
					$parts        = explode( '||', (string) ( $right[0] ?? '' ) );
					$out['texte'] = trim( ( $parts[0] ?? '' ) . ' … ' . ( $parts[2] ?? '' ) );
					if ( '' === trim( $out['texte'], ' …' ) ) {
						$out['texte'] = (string) $c['titre'];
					}
					$answer[] = str_replace( '|', ' / ', $parts[1] ?? '' );
					break;
				case 'ordering':
					$out['choix'] = array_map(
						function ( $k ) use ( $right ) {
							return array( 'lettre' => '•', 'texte' => wp_strip_all_tags( $right[ $k ] ) );
						},
						self::shuffle( array_keys( $right ), $seed )
					);
					$answer       = array_map( 'wp_strip_all_tags', $right );
					break;
				default: // single-line, multi-line, file-upload.
					$answer = array_map( 'wp_strip_all_tags', $right );
			}
			if ( $with_answer ) {
				$out['reponse']     = $answer;
				$out['explication'] = (string) $c['explication'];
			}
		} elseif ( $with_answer ) {
			$out['reponse']     = array();
			$out['explication'] = 'Question introuvable dans la banque.';
		}

		// Classement, repère (ex. « M102.4 ») et thème (catégorie Sensei, sinon titre du module), dans la langue.
		$mod                 = $row ? LB_API::module( $row['module'] ) : null;
		$out['module']       = $row['module'] ?? '';
		$out['module_titre'] = $mod ? LB_API::module_title( $mod, $used ) : '';
		$out['domaine']      = $row['domaine'] ?? '';
		$out['charge']       = (int) ( $row['charge'] ?? 0 );
		$out['niveau']       = $out['charge'];
		$out['repere']       = $out['module'];
		if ( preg_match( '/^(M\d{3}(?:\.\d+)+)/u', trim( (string) ( $row['categorie'] ?? '' ) ), $m ) ) {
			$out['repere'] = $m[1];
		}
		$out['theme'] = $c && '' !== (string) $c['theme'] ? (string) $c['theme'] : $out['module_titre'];
		return $out;
	}

	/** Méta en liste (Sensei enregistre parfois une chaîne seule). */
	public static function list_meta( $id, $key ) {
		$v = get_post_meta( $id, $key, true );
		if ( is_array( $v ) ) {
			return array_values( array_filter( array_map( 'strval', $v ), 'strlen' ) );
		}
		return '' === (string) $v ? array() : array( (string) $v );
	}

	private static function shuffle( $items, $seed ) {
		$keyed = array();
		foreach ( $items as $i => $it ) {
			$keyed[ md5( $seed . '|' . $i ) ] = $it;
		}
		ksort( $keyed );
		return array_values( $keyed );
	}
}
