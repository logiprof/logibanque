<?php
/**
 * Plugin Name:       LogiQ – banque de questions
 * Plugin URI:        https://github.com/logiprof/LogiBanque
 * Description:       Banque de questions commune à tous les jeux de LogiProf (LogiTour, LogiPoly…), en français, allemand et italien : copie des questions Sensei comparée chaque semaine, questions propres, traductions par l’IA du site, domaines, charges, mots-clés et statistiques communes. Anciennement LogiBanque.
 * Version:           1.8.0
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

define( 'LB_VERSION', '1.8.0' );
define( 'LB_FILE', __FILE__ );
define( 'LB_DIR', plugin_dir_path( __FILE__ ) );
define( 'LB_URL', plugin_dir_url( __FILE__ ) );

require_once LB_DIR . 'includes/class-lb-db.php';
require_once LB_DIR . 'includes/class-lb-content.php';
require_once LB_DIR . 'includes/class-lb-api.php';
require_once LB_DIR . 'includes/class-lb-merge.php';
require_once LB_DIR . 'includes/class-lb-sync.php';
require_once LB_DIR . 'includes/class-lb-store.php';
require_once LB_DIR . 'includes/class-lb-translate.php';
require_once LB_DIR . 'includes/class-lb-editor.php';
require_once LB_DIR . 'includes/class-lb-transfer.php';
require_once LB_DIR . 'includes/class-lb-trad-file.php';
require_once LB_DIR . 'includes/class-lb-admin.php';
require_once LB_DIR . 'includes/class-lb-admin-trad.php';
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

/** Modules : filtres annees, orientations, semestres (1.8.0), maths, domaine, actifs (défaut : actifs seulement). */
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

/**
 * Contenu d'une question prêt pour une appli de jeu, dans une langue (fr, de, it).
 * Sans traduction à jour, la question est donnée en français : la clé « langue » dit laquelle est servie.
 */
function lb_question( $id, $avec_reponse = false, $graine = 0, $langue = 'fr' ) {
	return LB_Content::payload( (int) $id, (bool) $avec_reponse, (int) $graine, (string) $langue );
}

/**
 * Condition SQL pour les jeux : question pas à la corbeille ni en brouillon (dans Sensei ou dans LogiQ).
 * Une question dont Sensei n'a plus l'article reste jouable, la banque a sa propre copie.
 */
function lb_jouable_sql( $alias = 'q' ) {
	return LB_API::jouable_sql( $alias );
}

/** Sensei est-il actif sur ce site ? (Sans lui, la banque continue avec sa propre copie.) */
function lb_sensei_present() {
	return LB_Sync::sensei_present();
}

/** Langues des questions : code => nom. */
function lb_langues() {
	return array(
		'fr' => 'Français',
		'de' => 'Deutsch',
		'it' => 'Italiano',
	);
}

/** Titre d'un module dans une langue (français si la traduction manque). */
function lb_module_titre( $code, $langue = 'fr' ) {
	return LB_API::module_title( (string) $code, (string) $langue );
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
		// Édition autonome (banque rangée dans banque/) : pas de reprise de Sensei ni des jeux, la banque incluse est importée.
		if ( ! glob( LB_DIR . 'banque/*.zip' ) ) {
			LB_Merge::first_fill();
		}
	}
);
register_deactivation_hook(
	__FILE__,
	function () {
		wp_clear_scheduled_hook( LB_Sync::CRON );
		wp_clear_scheduled_hook( LB_Translate::CRON );
	}
);

add_action( 'plugins_loaded', array( 'LB_DB', 'maybe_upgrade' ) );
LB_Editor::init();
LB_Sync::init();
LB_Translate::init();
LB_Updater::init();
LB_Transfer::init();
LB_Trad_File::init();
if ( is_admin() ) {
	LB_Admin::init();
	LB_Admin_Trad::init();
}
