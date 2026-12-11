<?php
/**
 * Contenu d'une question pour une appli de jeu : texte, image, propositions, réponse, explication.
 * Lit les questions Sensei (type « question ») et les questions propres (type « lb_question »)
 * avec les mêmes métadonnées, sans jamais modifier Sensei.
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

	/**
	 * Données d'une question pour l'appli.
	 *
	 * @param int  $id          ID de la question (Sensei ou propre).
	 * @param bool $with_answer Inclure la réponse et l'explication.
	 * @param int  $seed        Graine pour mélanger les propositions (même ordre pour un même tirage).
	 */
	public static function payload( $id, $with_answer = false, $seed = 0 ) {
		$row  = LB_API::row( $id );
		$post = get_post( $id );
		$out  = array(
			'id'      => (int) $id,
			'source'  => $row['source'] ?? 'sensei',
			'type'    => 'single-line',
			'texte'   => $row['titre'] ?? '',
			'contenu' => '',
			'image'   => '',
			'choix'   => array(),
		);
		if ( $post && in_array( $post->post_type, array( 'question', self::CPT ), true ) ) {
			$type           = self::type( $id );
			$out['type']    = $type;
			$out['texte']   = html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' );
			$content        = trim( (string) $post->post_content );
			$out['contenu'] = $content ? wp_kses_post( wpautop( strip_shortcodes( $content ) ) ) : '';
			$media          = (int) get_post_meta( $id, '_question_media', true );
			if ( $media && wp_attachment_is_image( $media ) ) {
				$out['image'] = (string) wp_get_attachment_image_url( $media, 'large' );
			}
			$right  = self::list_meta( $id, '_question_right_answer' );
			$wrong  = self::list_meta( $id, '_question_wrong_answers' );
			$answer = array();
			switch ( $type ) {
				case 'multiple-choice':
					$choices = self::shuffle( array_merge( $right, $wrong ), $seed ? $seed : $id );
					$letters = range( 'A', 'Z' );
					foreach ( $choices as $i => $c ) {
						$out['choix'][] = array( 'lettre' => $letters[ $i ] ?? '', 'texte' => wp_strip_all_tags( $c ) );
						if ( in_array( $c, $right, true ) ) {
							$answer[] = ( $letters[ $i ] ?? '' ) . ' · ' . wp_strip_all_tags( $c );
						}
					}
					break;
				case 'boolean':
					$out['choix'] = array(
						array( 'lettre' => 'V', 'texte' => 'Vrai' ),
						array( 'lettre' => 'F', 'texte' => 'Faux' ),
					);
					$answer[]     = ( 'true' === strtolower( $right[0] ?? '' ) ) ? 'Vrai' : 'Faux';
					break;
				case 'gap-fill':
					$parts        = explode( '||', $right[0] ?? '' );
					$out['texte'] = trim( ( $parts[0] ?? '' ) . ' … ' . ( $parts[2] ?? '' ) );
					if ( '' === trim( $out['texte'], ' …' ) ) {
						$out['texte'] = html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' );
					}
					$answer[] = str_replace( '|', ' / ', $parts[1] ?? '' );
					break;
				case 'ordering':
					$out['choix'] = array_map(
						function ( $t ) {
							return array( 'lettre' => '•', 'texte' => wp_strip_all_tags( $t ) );
						},
						self::shuffle( $right, $seed ? $seed : $id )
					);
					$answer       = array_map( 'wp_strip_all_tags', $right );
					break;
				default: // single-line, multi-line, file-upload.
					$answer = array_map( 'wp_strip_all_tags', $right );
					if ( ! $answer ) {
						$notes  = (string) get_post_meta( $id, '_question_grading_notes', true );
						$answer = $notes ? array( wp_strip_all_tags( $notes ) ) : array();
					}
			}
			if ( $with_answer ) {
				$out['reponse']     = $answer;
				$feedback           = (string) get_post_meta( $id, '_answer_feedback', true );
				$out['explication'] = $feedback ? wp_strip_all_tags( $feedback ) : '';
			}
		} elseif ( $with_answer ) {
			$out['reponse']     = array();
			$out['explication'] = 'Question introuvable dans Sensei : vérifiez-la sur le site.';
		}

		// Classement, repère (ex. « M102.4 ») et thème (texte de la catégorie Sensei, sinon titre du module).
		$mod                 = $row ? LB_API::module( $row['module'] ) : null;
		$out['module']       = $row['module'] ?? '';
		$out['module_titre'] = $mod['titre'] ?? '';
		$out['domaine']      = $row['domaine'] ?? '';
		$out['charge']       = (int) ( $row['charge'] ?? 0 );
		$out['niveau']       = $out['charge'];
		$out['repere']       = $out['module'];
		$out['theme']        = $out['module_titre'];
		$cat                 = trim( (string) ( $row['categorie'] ?? '' ) );
		if ( preg_match( '/^(M\d{3}(?:\.\d+)+)\s*(.*)$/u', $cat, $m ) ) {
			$out['repere'] = $m[1];
			$cat           = $m[2];
		} else {
			$cat = preg_replace( '/^(?:MES-)?M?\d+(?:\.\d+)*\s*/u', '', $cat );
		}
		$cat = trim( (string) $cat, " .–-" );
		if ( preg_match_all( '/\p{L}/u', $cat ) >= 4 ) {
			$out['theme'] = $cat;
		}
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
			$keyed[ md5( $seed . '|' . $i . '|' . $it ) ] = $it;
		}
		ksort( $keyed );
		return array_values( $keyed );
	}
}
