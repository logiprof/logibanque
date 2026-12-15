<?php
/**
 * Questions propres à la banque : type de contenu « lb_question », avec les mêmes métadonnées que Sensei
 * (_question_right_answer, _question_wrong_answers, _answer_feedback, _question_media) pour que les jeux
 * les lisent comme les questions Sensei. Seules les questions publiées entrent dans la banque.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LB_Editor {

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_action( 'add_meta_boxes_' . LB_Content::CPT, array( __CLASS__, 'boxes' ) );
		add_action( 'save_post_' . LB_Content::CPT, array( __CLASS__, 'save' ), 10, 2 );
		add_action( 'transition_post_status', array( __CLASS__, 'status' ), 10, 3 );
		add_action( 'before_delete_post', array( __CLASS__, 'deleted' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		add_filter( 'enter_title_here', array( __CLASS__, 'title_hint' ), 10, 2 );
		// La réponse juste sous le titre, avant le grand champ de texte (facultatif).
		add_action(
			'edit_form_after_title',
			function ( $post ) {
				if ( LB_Content::CPT === $post->post_type ) {
					do_meta_boxes( get_current_screen(), 'lb_top', $post );
				}
			}
		);
		add_filter( 'map_meta_cap', array( __CLASS__, 'caps' ), 10, 4 );
	}

	public static function register() {
		register_post_type(
			LB_Content::CPT,
			array(
				'labels'          => array(
					'name'          => 'Questions propres',
					'singular_name' => 'Question propre',
					'add_new'       => 'Nouvelle question',
					'add_new_item'  => 'Nouvelle question de la banque',
					'edit_item'     => 'Modifier la question',
					'all_items'     => 'Questions propres',
					'search_items'  => 'Chercher',
					'not_found'     => 'Aucune question propre.',
				),
				'public'          => false,
				'show_ui'         => true,
				'show_in_menu'    => false, // ajouté par LB_Admin::menu(), après « Questions »
				'supports'        => array( 'title', 'editor' ),
				'capability_type' => 'post',
				'map_meta_cap'    => true,
				'show_in_rest'    => false,
			)
		);
	}

	/** Seuls les administrateurs créent et modifient les questions propres. */
	public static function caps( $caps, $cap, $user_id, $args ) {
		$post_caps = array( 'edit_post', 'delete_post', 'read_post', 'publish_post' );
		if ( in_array( $cap, $post_caps, true ) && ! empty( $args[0] ) && LB_Content::CPT === get_post_type( $args[0] ) && ! lb_can_manage( get_userdata( $user_id ) ) ) {
			return array( 'do_not_allow' );
		}
		return $caps;
	}

	public static function title_hint( $text, $post ) {
		return LB_Content::CPT === $post->post_type ? 'Texte de la question' : $text;
	}

	public static function boxes() {
		add_meta_box( 'lb_answer', 'Réponse', array( __CLASS__, 'box_answer' ), LB_Content::CPT, 'lb_top', 'high' );
		add_meta_box( 'lb_class', 'Classement dans la banque', array( __CLASS__, 'box_class' ), LB_Content::CPT, 'side', 'high' );
	}

	public static function box_answer( $post ) {
		wp_nonce_field( 'lb_question', 'lb_question_nonce' );
		$type  = LB_Content::type( $post->ID );
		$right = LB_Content::list_meta( $post->ID, '_question_right_answer' );
		$wrong = LB_Content::list_meta( $post->ID, '_question_wrong_answers' );
		$gap   = 'gap-fill' === $type ? explode( '||', $right[0] ?? '' ) : array( '', '', '' );
		$media = (int) get_post_meta( $post->ID, '_question_media', true );
		$img   = $media ? wp_get_attachment_image_url( $media, 'medium' ) : '';
		echo '<div class="lb-qe" data-type="' . esc_attr( $type ) . '">';
		echo '<p><label for="lb_type"><strong>Type de question</strong></label><br><select id="lb_type" name="lb_type">';
		foreach ( lb_types() as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $type, $k, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select></p>';
		// QCM.
		echo '<div class="lb-f" data-for="multiple-choice"><p><label for="lb_right_mc"><strong>Bonnes réponses</strong> (une par ligne)</label><textarea id="lb_right_mc" name="lb_right_mc" rows="3" class="widefat">' . esc_textarea( 'multiple-choice' === $type ? implode( "\n", $right ) : '' ) . '</textarea></p>';
		echo '<p><label for="lb_wrong"><strong>Mauvaises réponses</strong> (une par ligne)</label><textarea id="lb_wrong" name="lb_wrong" rows="4" class="widefat">' . esc_textarea( implode( "\n", $wrong ) ) . '</textarea></p></div>';
		// Vrai / faux.
		$bool = strtolower( $right[0] ?? 'true' );
		echo '<div class="lb-f" data-for="boolean"><p><strong>Bonne réponse</strong><br><label><input type="radio" name="lb_bool" value="true"' . checked( 'false' !== $bool, true, false ) . '> Vrai</label> &nbsp; <label><input type="radio" name="lb_bool" value="false"' . checked( 'false', $bool, false ) . '> Faux</label></p></div>';
		// Réponse courte ou longue.
		echo '<div class="lb-f" data-for="single-line multi-line"><p><label for="lb_right_text"><strong>Réponse attendue</strong></label><textarea id="lb_right_text" name="lb_right_text" rows="3" class="widefat">' . esc_textarea( in_array( $type, array( 'single-line', 'multi-line' ), true ) ? implode( "\n", $right ) : '' ) . '</textarea></p></div>';
		// Texte à trous.
		echo '<div class="lb-f" data-for="gap-fill"><p><label for="lb_gap_a"><strong>Texte avant le trou</strong></label><input id="lb_gap_a" name="lb_gap_a" class="widefat" value="' . esc_attr( $gap[0] ?? '' ) . '"></p>';
		echo '<p><label for="lb_gap_b"><strong>Mot ou mots à trouver</strong> (réponses acceptées séparées par |)</label><input id="lb_gap_b" name="lb_gap_b" class="widefat" value="' . esc_attr( $gap[1] ?? '' ) . '"></p>';
		echo '<p><label for="lb_gap_c"><strong>Texte après le trou</strong></label><input id="lb_gap_c" name="lb_gap_c" class="widefat" value="' . esc_attr( $gap[2] ?? '' ) . '"></p></div>';
		// Remise en ordre.
		echo '<div class="lb-f" data-for="ordering"><p><label for="lb_order"><strong>Éléments dans le bon ordre</strong> (un par ligne ; l’appli les mélange)</label><textarea id="lb_order" name="lb_order" rows="5" class="widefat">' . esc_textarea( 'ordering' === $type ? implode( "\n", $right ) : '' ) . '</textarea></p></div>';
		// Explication et image.
		echo '<p><label for="lb_feedback"><strong>Explication</strong> (affichée avec la réponse)</label><textarea id="lb_feedback" name="lb_feedback" rows="3" class="widefat">' . esc_textarea( (string) get_post_meta( $post->ID, '_answer_feedback', true ) ) . '</textarea></p>';
		echo '<p><strong>Image</strong> (facultative)<br><input type="hidden" id="lb_media" name="lb_media" value="' . (int) $media . '"><span id="lb_media_prev">' . ( $img ? '<img src="' . esc_url( $img ) . '" alt="" style="max-width:240px;height:auto;display:block;margin:6px 0">' : '' ) . '</span>';
		echo '<button type="button" class="button" id="lb_media_pick">Choisir une image</button> <button type="button" class="button-link" id="lb_media_clear"' . ( $media ? '' : ' hidden' ) . '>Retirer l’image</button></p>';
		echo '<p class="description">Le champ de texte principal, au-dessus, est facultatif : il sert à ajouter un énoncé plus long (mise en situation, tableau).</p></div>';
	}

	public static function box_class( $post ) {
		$row  = LB_API::row( $post->ID );
		$mods = LB_API::all_modules();
		echo '<p><label for="lb_module"><strong>Module</strong></label><br><select id="lb_module" name="lb_module" class="widefat"><option value="">—</option>';
		foreach ( $mods as $m ) {
			echo '<option value="' . esc_attr( $m['code'] ) . '" data-domaine="' . esc_attr( $m['domaine'] ) . '"' . selected( $row['module'] ?? '', $m['code'], false ) . '>' . esc_html( $m['code'] . ' ' . $m['titre'] ) . '</option>';
		}
		echo '</select></p><p><label for="lb_domaine"><strong>Domaine</strong></label><br><select id="lb_domaine" name="lb_domaine" class="widefat"><option value="">celui du module</option>';
		foreach ( lb_domaines() as $k => $d ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $row['domaine'] ?? '', $k, false ) . '>' . esc_html( $d['label'] ) . '</option>';
		}
		echo '</select></p><p><label for="lb_charge"><strong>Charge</strong></label><br><select id="lb_charge" name="lb_charge" class="widefat">';
		foreach ( lb_charges() as $k => $c ) {
			echo '<option value="' . (int) $k . '"' . selected( (int) ( $row['charge'] ?? 1 ), $k, false ) . '>' . (int) $k . ' · ' . esc_html( $c['label'] ) . '</option>';
		}
		echo '</select></p><p><label for="lb_statut"><strong>Statut</strong></label><br><select id="lb_statut" name="lb_statut" class="widefat">';
		foreach ( lb_statuts() as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $row['statut'] ?? 'valide', $k, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select></p><p><label><input type="checkbox" name="lb_contexte" value="1"' . checked( ! empty( $row['contexte'] ), true, false ) . '> Demande un document de contexte</label></p>';
		echo '<p><label for="lb_mots"><strong>Mots-clés</strong> (séparés par des virgules)</label><input id="lb_mots" name="lb_mots" class="widefat" value="' . esc_attr( implode( ', ', LB_DB::mots_of( $post->ID ) ) ) . '" placeholder="ex. FIFO, chariot"></p>';
		if ( $row ) {
			$st = LB_API::stats( array( $post->ID ) )[ $post->ID ] ?? null;
			echo '<p class="description">ID dans la banque : ' . (int) $post->ID . ( $st ? '<br>Tirée ' . (int) $st['vues'] . ' fois · ' . (int) $st['justes'] . ' juste(s), ' . (int) $st['faux'] . ' faux' : '' ) . '</p>';
		} else {
			echo '<p class="description">La question entre dans la banque dès qu’elle est publiée.</p>';
		}
	}

	private static function lines( $txt ) {
		return array_values( array_filter( array_map( 'trim', preg_split( '/\r\n|\r|\n/', (string) $txt ) ), 'strlen' ) );
	}

	public static function save( $post_id, $post ) {
		if ( ! isset( $_POST['lb_question_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['lb_question_nonce'] ) ), 'lb_question' ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || ! lb_can_manage() ) {
			return;
		}
		$p    = wp_unslash( $_POST );
		$type = isset( lb_types()[ $p['lb_type'] ?? '' ] ) ? $p['lb_type'] : 'multiple-choice';
		$kses = function ( $v ) { return wp_kses_post( $v ); };
		switch ( $type ) {
			case 'multiple-choice':
				$right = array_map( $kses, self::lines( $p['lb_right_mc'] ?? '' ) );
				$wrong = array_map( $kses, self::lines( $p['lb_wrong'] ?? '' ) );
				break;
			case 'boolean':
				$right = array( 'false' === ( $p['lb_bool'] ?? 'true' ) ? 'false' : 'true' );
				$wrong = array();
				break;
			case 'gap-fill':
				$right = array( sanitize_text_field( $p['lb_gap_a'] ?? '' ) . '||' . sanitize_text_field( $p['lb_gap_b'] ?? '' ) . '||' . sanitize_text_field( $p['lb_gap_c'] ?? '' ) );
				$wrong = array();
				break;
			case 'ordering':
				$right = array_map( $kses, self::lines( $p['lb_order'] ?? '' ) );
				$wrong = array();
				break;
			default:
				$right = array( wp_kses_post( trim( (string) ( $p['lb_right_text'] ?? '' ) ) ) );
				$wrong = array();
		}
		update_post_meta( $post_id, '_lb_type', $type );
		update_post_meta( $post_id, '_question_right_answer', $right );
		update_post_meta( $post_id, '_question_wrong_answers', $wrong );
		update_post_meta( $post_id, '_answer_feedback', sanitize_textarea_field( $p['lb_feedback'] ?? '' ) );
		update_post_meta( $post_id, '_question_media', absint( $p['lb_media'] ?? 0 ) );
		update_post_meta(
			$post_id,
			'_lb_class',
			array(
				'module'   => strtoupper( sanitize_text_field( $p['lb_module'] ?? '' ) ),
				'domaine'  => LB_DB::clean_domaine( $p['lb_domaine'] ?? '' ),
				'charge'   => max( 1, min( 4, (int) ( $p['lb_charge'] ?? 1 ) ) ),
				'statut'   => LB_DB::clean_statut( $p['lb_statut'] ?? 'valide' ),
				'contexte' => ! empty( $p['lb_contexte'] ) ? 1 : 0,
			)
		);
		LB_DB::set_mots( $post_id, LB_DB::clean_mots( $p['lb_mots'] ?? '' ) );
		self::sync( $post_id );
	}

	/** Met la banque à jour : une question propre publiée y figure, sinon elle en sort. */
	public static function sync( $post_id ) {
		global $wpdb;
		$post = get_post( $post_id );
		if ( ! $post || LB_Content::CPT !== $post->post_type ) {
			return;
		}
		if ( 'publish' !== $post->post_status ) {
			$wpdb->delete( LB_DB::t( 'questions' ), array( 'question_id' => (int) $post_id ) );
			LB_Store::delete( array( (int) $post_id ) );
			return;
		}
		$c   = (array) get_post_meta( $post_id, '_lb_class', true );
		$mod = LB_API::module( $c['module'] ?? '' );
		LB_DB::put_questions(
			array(
				array(
					'question_id' => $post_id,
					'source'      => 'banque',
					'module'      => $c['module'] ?? '',
					'domaine'     => ! empty( $c['domaine'] ) ? $c['domaine'] : ( $mod['domaine'] ?? '' ),
					'charge'      => (int) ( $c['charge'] ?? 1 ),
					'statut'      => $c['statut'] ?? 'valide',
					'contexte'    => (int) ( $c['contexte'] ?? 0 ),
					'titre'       => html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' ),
					'categorie'   => 'Question propre',
				),
			),
			true
		);
		LB_API::flush();
		if ( LB_Store::refresh_own( (int) $post_id ) ) { // copie en français ; l'allemand et l'italien sont à refaire
			set_transient( 'lb_notice_' . get_current_user_id(), (int) $post_id, 5 * MINUTE_IN_SECONDS );
		}
		do_action( 'logibanque_question_updated', (int) $post_id );
	}

	public static function status( $new, $old, $post ) {
		if ( LB_Content::CPT === $post->post_type && $new !== $old ) {
			self::sync( $post->ID );
		}
	}

	/** Après la modification d'une question propre déjà traduite : traductions à refaire. */
	public static function notice() {
		$k  = 'lb_notice_' . get_current_user_id();
		$id = (int) get_transient( $k );
		if ( ! $id || ! lb_can_manage() ) {
			return;
		}
		delete_transient( $k );
		echo '<div class="notice notice-warning is-dismissible"><p><b>Question modifiée en français :</b> la traduction en <b>allemand</b> et en <b>italien</b> doit aussi être refaite. <a href="' . esc_url( admin_url( 'admin.php?page=lb-traduction&id=' . $id ) ) . '">Voir les traductions de la question ' . (int) $id . '</a> · <a href="' . esc_url( admin_url( 'admin.php?page=lb-traductions&etat=perime' ) ) . '">toutes les questions à retraduire</a></p></div>';
	}

	public static function deleted( $post_id ) {
		global $wpdb;
		if ( LB_Content::CPT !== get_post_type( $post_id ) ) {
			return;
		}
		$wpdb->delete( LB_DB::t( 'questions' ), array( 'question_id' => (int) $post_id ) );
		$wpdb->delete( LB_DB::t( 'motscles' ), array( 'question_id' => (int) $post_id ) );
		LB_Store::delete( array( (int) $post_id ) );
	}
}
