<?php
/**
 * Désinstallation : la banque est partagée par plusieurs jeux, ses tables sont donc GARDÉES.
 * Pour tout effacer, définir dans wp-config.php : define( 'LOGIBANQUE_EFFACER_TOUT', true );
 */
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}
wp_clear_scheduled_hook( 'lb_sync_daily' );
wp_clear_scheduled_hook( 'lb_sync_weekly' );
wp_clear_scheduled_hook( 'lb_traduire' );
if ( defined( 'LOGIBANQUE_EFFACER_TOUT' ) && LOGIBANQUE_EFFACER_TOUT ) {
	global $wpdb;
	foreach ( array( 'modules', 'questions', 'motscles', 'stats', 'ecarts', 'contenus' ) as $t ) {
		$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'lb_' . $t ); // phpcs:ignore
	}
	delete_option( 'lb_db_version' );
	foreach ( array( 'lb_merged', 'lb_sync_report', 'lb_retirees', 'lb_listes_appliquees', 'lb_sync_version', 'lb_trad', 'lb_trad_journal', 'lb_sync_frequence', 'lb_sync_essai', 'lb_source', 'lb_origine', 'lb_import_job', 'lb_import_report', 'lb_reserve_id', 'lb_trad_import_report', 'lb_enonces', 'lb_enonces_report' ) as $o ) {
		delete_option( $o );
	}
}
