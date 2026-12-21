<?php
/**
 * Plugin Name:       FormArrived
 * Plugin URI:        https://formarrived.com/
 * Description:       Form and Email Delivery Watchdog for WordPress. Discovers your forms, watches form submissions and wp_mail() delivery outcomes, runs scheduled checks with WP-Cron, and syncs metadata-only results to FormArrived with HMAC-signed requests. by <a href="https://tessarallc.com/">Tessara</a>
 * Version:           1.0.0
 * Author:            Tessara LLC
 * Author URI:        https://tessarallc.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       formarrived
 * Requires at least: 5.6
 * Requires PHP:      7.4
 *
 *
 * Privacy: FormArrived never reads, logs, stores or transmits visitor names, email
 * addresses, phone numbers, message content or IP addresses. Only form metadata
 * (form plugin, form ID, counts, mail outcome, timing, mailer name) is handled.
 *
 * @package FormArrived
 */

defined( 'ABSPATH' ) || exit;

define( 'FORMARRIVED_VERSION', '1.0.0' );
define( 'FORMARRIVED_FILE', __FILE__ );
define( 'FORMARRIVED_DIR', plugin_dir_path( __FILE__ ) );
define( 'FORMARRIVED_URL', plugin_dir_url( __FILE__ ) );
define( 'FORMARRIVED_BASENAME', plugin_basename( __FILE__ ) );
define( 'FORMARRIVED_API_BASE', 'https://api.formarrived.com' );
define( 'FORMARRIVED_CRON_HOOK', 'formarrived_scheduled_check' );

require_once FORMARRIVED_DIR . 'includes/class-formarrived-privacy.php';
require_once FORMARRIVED_DIR . 'includes/class-formarrived-crypto.php';
require_once FORMARRIVED_DIR . 'includes/class-formarrived-api.php';
require_once FORMARRIVED_DIR . 'includes/class-formarrived-forms.php';
require_once FORMARRIVED_DIR . 'includes/class-formarrived-monitor.php';
require_once FORMARRIVED_DIR . 'includes/class-formarrived-admin.php';

register_activation_hook( FORMARRIVED_FILE, 'formarrived_activate' );
register_deactivation_hook( FORMARRIVED_FILE, 'formarrived_deactivate' );

/**
 * Adds the hourly schedule used when the host removed the default one.
 *
 * @param array $schedules Existing cron schedules.
 * @return array
 */
function formarrived_cron_schedules( $schedules ) {
	if ( ! isset( $schedules['hourly'] ) ) {
		$schedules['hourly'] = array(
			'interval' => HOUR_IN_SECONDS,
			'display'  => __( 'Once Hourly', 'formarrived' ),
		);
	}
	return $schedules;
}
add_filter( 'cron_schedules', 'formarrived_cron_schedules' ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected

/**
 * Schedules the WP-Cron check if it is not scheduled yet.
 */
function formarrived_schedule_check() {
	if ( ! wp_next_scheduled( FORMARRIVED_CRON_HOOK ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', FORMARRIVED_CRON_HOOK );
	}
}

/**
 * Activation: local defaults and cron only. No remote calls.
 */
function formarrived_activate() {
	if ( false === get_option( 'formarrived_settings', false ) ) {
		add_option(
			'formarrived_settings',
			array(
				'pause_auto_scan' => 0,
				'scan_interval'   => 'hourly',
			)
		);
	}
	formarrived_schedule_check();
}

/**
 * Deactivation: clears scheduled events. Local only, no remote calls.
 */
function formarrived_deactivate() {
	wp_clear_scheduled_hook( FORMARRIVED_CRON_HOOK );
}

/**
 * Bootstraps hooks for form integrations, mail observation, cron and admin.
 */
function formarrived_init() {
	FormArrived_Forms::register_hooks();
	FormArrived_Monitor::register_hooks();
	add_action( FORMARRIVED_CRON_HOOK, array( 'FormArrived_Monitor', 'run_scheduled_check' ) );
	formarrived_schedule_check();

	if ( is_admin() ) {
		FormArrived_Admin::register_hooks();
	}
}
add_action( 'plugins_loaded', 'formarrived_init' );

/**
 * Settings link on the Plugins screen.
 *
 * @param array $links Existing action links.
 * @return array
 */
function formarrived_plugin_action_links( $links ) {
	$settings = '<a href="' . esc_url( admin_url( 'options-general.php?page=formarrived' ) ) . '">' . esc_html__( 'Settings', 'formarrived' ) . '</a>';
	array_unshift( $links, $settings );
	return $links;
}
add_filter( 'plugin_action_links_' . FORMARRIVED_BASENAME, 'formarrived_plugin_action_links' );
