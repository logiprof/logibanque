<?php
/**
 * Désinstallation : la banque est partagée par plusieurs jeux, ses tables sont donc GARDÉES.
 * Pour tout effacer, définir dans wp-config.php : define( 'LOGIBANQUE_EFFACER_TOUT', true );
 */
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}
if ( defined( 'LOGIBANQUE_EFFACER_TOUT' ) && LOGIBANQUE_EFFACER_TOUT ) {
	global $wpdb;
	foreach ( array( 'modules', 'questions', 'motscles', 'stats', 'ecarts' ) as $t ) {
		$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'lb_' . $t ); // phpcs:ignore
	}
	delete_option( 'lb_db_version' );
	delete_option( 'lb_merged' );
}
