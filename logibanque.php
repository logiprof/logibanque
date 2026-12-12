<?php
/**
 * Plugin Name:       LogiBanque – banque de questions
 * Plugin URI:        https://github.com/logiprof/LogiBanque
 * Description:       Banque de questions commune à tous les jeux de LogiProf (LogiTour, LogiPoly…) : classement des questions Sensei et questions propres, domaines, charges, mots-clés et statistiques communes.
 * Version:           1.1.0
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Author:            Carlos Fontes – LogiProf
 * License:           GPL-2.0-or-later
 * Text Domain:       logibanque
 * Update URI:        https://github.com/logiprof/LogiBanque
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'LB_VERSION', '1.1.0' );
define( 'LB_FILE', __FILE__ );
define( 'LB_DIR', plugin_dir_path( __FILE__ ) );
define( 'LB_URL', plugin_dir_url( __FILE__ ) );

require_once LB_DIR . 'includes/class-lb-db.php';
require_once LB_DIR . 'includes/class-lb-content.php';
require_once LB_DIR . 'includes/class-lb-api.php';
require_once LB_DIR . 'includes/class-lb-merge.php';
require_once LB_DIR . 'includes/class-lb-sync.php';
require_once LB_DIR . 'includes/class-lb-editor.php';
require_once LB_DIR . 'includes/class-lb-admin.php';
require_once LB_DIR . 'includes/class-lb-updater.php';

/* ------------------------------------------------------------------ *
 * Vocabulaire commun à tous les jeux
 * ------------------------------------------------------------------ */

/** Domaines de la logistique : clé => libellé et couleur. */
function lb_domaines() {
	return array(
		'reception'  => array( 'label' => 'Réception', 'color' => '#0b6e70' ),
		'stockage'   => array( 'label' => 'Stockage', 'color' => '#3d5a80' ),
		'expedition' => array( 'label' => 'Expédition', 'color' => '#b04a34' ),
		'securite'   => array( 'label' => 'Sécurité', 'color' => '#067030' ),
		'maths'      => array( 'label' => 'Maths', 'color' => '#6d4c9f' ),
	);
}

/** Charges 1 à 4. */
function lb_charges() {
	return array(
		1 => array( 'label' => 'Je connais', 'aide' => 'définir, nommer' ),
		2 => array( 'label' => 'Je comprends', 'aide' => 'expliquer, comparer' ),
		3 => array( 'label' => 'J’applique', 'aide' => 'calcul, procédure' ),
		4 => array( 'label' => 'J’analyse et je décide', 'aide' => 'cas pratique' ),
	);
}

/** Statuts d'une question. */
function lb_statuts() {
	return array(
		'propose'  => 'Proposée',
		'valide'   => 'Validée',
		'a_revoir' => 'À revoir',
		'exclu'    => 'Exclue',
	);
}

/** Types de questions (les mêmes que Sensei). */
function lb_types() {
	return array(
		'multiple-choice' => 'QCM',
		'boolean'         => 'Vrai / faux',
		'single-line'     => 'Réponse courte',
		'multi-line'      => 'Réponse longue',
		'gap-fill'        => 'Texte à trous',
		'ordering'        => 'Remise en ordre',
	);
}

/** Seuls les administrateurs gèrent la banque. */
function lb_can_manage( $user = null ) {
	$user = $user ? $user : wp_get_current_user();
	return $user && $user->exists() && ( in_array( 'administrator', (array) $user->roles, true ) || is_super_admin( $user->ID ) );
}

/* ------------------------------------------------------------------ *
 * Interface pour les jeux (voir README.md)
 * ------------------------------------------------------------------ */

/** La banque est installée et contient des questions. */
function logibanque_ready() {
	return LB_DB::ready();
}

/** Modules : filtres annees, orientations, maths, domaine, actifs (défaut : actifs seulement). */
function lb_modules( $filtres = array() ) {
	return LB_API::modules( $filtres );
}

/** IDs des questions jouables selon des critères (voir LB_API::pool). */
function lb_pool( $criteres = array() ) {
	return LB_API::pool( $criteres );
}

/** Une question au hasard selon des critères, sans les IDs de $exclure. Retourne 0 si aucune. */
function lb_draw( $criteres = array(), $exclure = array() ) {
	return LB_API::draw( $criteres, $exclure );
}

/** Nombre de questions jouables par domaine et par charge. */
function lb_matrix( $criteres = array() ) {
	return LB_API::matrix( $criteres );
}

/** Contenu d'une question prêt pour une appli de jeu. */
function lb_question( $id, $avec_reponse = false, $graine = 0 ) {
	return LB_Content::payload( (int) $id, (bool) $avec_reponse, (int) $graine );
}

/** Classement d'une question (ligne de la banque) ou null. */
function lb_row( $id ) {
	return LB_API::row( (int) $id );
}

/** Enregistre un résultat dans les statistiques communes. $juste : true, false ou null (tirage sans verdict). */
function lb_record( $id, $jeu, $juste = null ) {
	LB_API::record( (int) $id, (string) $jeu, $juste );
}

/* ------------------------------------------------------------------ *
 * Démarrage
 * ------------------------------------------------------------------ */

register_activation_hook(
	__FILE__,
	function () {
		LB_DB::install();
		LB_Merge::first_fill();
	}
);
register_deactivation_hook(
	__FILE__,
	function () {
		wp_clear_scheduled_hook( LB_Sync::CRON );
	}
);

add_action( 'plugins_loaded', array( 'LB_DB', 'maybe_upgrade' ) );
LB_Editor::init();
LB_Sync::init();
LB_Updater::init();
if ( is_admin() ) {
	LB_Admin::init();
}
