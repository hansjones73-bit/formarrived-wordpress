<?php
/**
 * FormArrived uninstall: removes every option, transient and scheduled event the plugin created.
 * Local only; no remote calls.
 *
 * @package FormArrived
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Deletes all FormArrived data for the current blog.
 */
function formarrived_uninstall_site() {
	global $wpdb;

	$options = array(
		'formarrived_settings',
		'formarrived_site_secret_enc',
		'formarrived_site_id',
		'formarrived_connected',
		'formarrived_key_decrypt_failed',
		'formarrived_last_sync',
		'formarrived_forms',
		'formarrived_mail_stats',
		'formarrived_last_check',
		'formarrived_check_log',
		'formarrived_last_skip',
	);
	foreach ( $options as $option ) {
		delete_option( $option );
	}

	// Any other option created by the plugin (prefix formarrived_).
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$extra = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'formarrived_' ) . '%' ) );
	foreach ( (array) $extra as $option ) {
		delete_option( $option );
	}

	// Transients.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$transients = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( '_transient_formarrived_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_formarrived_' ) . '%'
		)
	);
	foreach ( (array) $transients as $transient ) {
		delete_option( $transient );
	}

	wp_clear_scheduled_hook( 'formarrived_scheduled_check' );
}

/**
 * Runs the uninstall cleanup for this site, or for every site on multisite.
 */
function formarrived_uninstall_cleanup() {
	if ( is_multisite() ) {
		// Current network only: get_sites() otherwise returns every network's sites.
		$fa_site_ids = get_sites(
			array(
				'fields'     => 'ids',
				'number'     => 0,
				'network_id' => get_current_network_id(),
			)
		);
		foreach ( $fa_site_ids as $fa_site_id ) {
			switch_to_blog( (int) $fa_site_id );
			formarrived_uninstall_site();
			restore_current_blog();
		}
		unset( $fa_site_ids, $fa_site_id );
		delete_network_option( get_current_network_id(), 'formarrived_settings' );
	} else {
		formarrived_uninstall_site();
	}
}
formarrived_uninstall_cleanup();
