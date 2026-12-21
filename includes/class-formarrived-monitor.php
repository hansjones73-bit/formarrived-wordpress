<?php
/**
 * FormArrived monitor: observes wp_mail() delivery outcomes, runs the WP-Cron
 * scheduled form + mail checks, honours the per-site Pause auto-scan toggle,
 * and syncs metadata-only results to the FormArrived API.
 *
 * wp_mail() arguments (recipients, subject, message, headers) are never read or stored.
 *
 * @package FormArrived
 */

defined( 'ABSPATH' ) || exit;

/**
 * Monitoring and scheduled checks.
 */
class FormArrived_Monitor {

	const MAIL_OPTION   = 'formarrived_mail_stats';
	const CHECK_OPTION  = 'formarrived_last_check';
	const LOG_OPTION    = 'formarrived_check_log';
	const MAX_LOG       = 20;

	/**
	 * Registers wp_mail() outcome hooks (WordPress 5.9+ fires these).
	 */
	public static function register_hooks() {
		add_action( 'wp_mail_succeeded', array( __CLASS__, 'on_mail_succeeded' ), 10, 1 );
		add_action( 'wp_mail_failed', array( __CLASS__, 'on_mail_failed' ), 10, 1 );
	}

	/**
	 * Returns settings merged with defaults.
	 *
	 * @return array
	 */
	public static function get_settings() {
		$defaults = array(
			'pause_auto_scan' => 0,
			'scan_interval'   => 'hourly',
		);
		$s = get_option( 'formarrived_settings', array() );
		if ( ! is_array( $s ) ) {
			$s = array();
		}
		return array_merge( $defaults, $s );
	}

	/**
	 * Per-site Pause auto-scan toggle state.
	 *
	 * @return bool
	 */
	public static function is_paused() {
		$s = self::get_settings();
		return ! empty( $s['pause_auto_scan'] );
	}

	/**
	 * Mail stats.
	 *
	 * @return array
	 */
	public static function get_mail_stats() {
		$defaults = array(
			'sent'            => 0,
			'failed'          => 0,
			'last_sent_at'    => 0,
			'last_failed_at'  => 0,
			'last_error_code' => '',
		);
		$s = get_option( self::MAIL_OPTION, array() );
		return array_merge( $defaults, is_array( $s ) ? $s : array() );
	}

	/**
	 * wp_mail() succeeded. The mail data argument is deliberately ignored.
	 *
	 * @param array $mail_data Mail data (never read).
	 */
	public static function on_mail_succeeded( $mail_data = array() ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		unset( $mail_data );
		$s = self::get_mail_stats();
		$s['sent']         = (int) $s['sent'] + 1;
		$s['last_sent_at'] = time();
		update_option( self::MAIL_OPTION, $s, false );
	}

	/**
	 * wp_mail() failed. Only the WP_Error code is kept; message and data are discarded.
	 *
	 * @param WP_Error|mixed $error Error object.
	 */
	public static function on_mail_failed( $error = null ) {
		$s = self::get_mail_stats();
		$s['failed']         = (int) $s['failed'] + 1;
		$s['last_failed_at'] = time();
		$code                = is_wp_error( $error ) ? (string) $error->get_error_code() : '';
		$s['last_error_code'] = substr( sanitize_key( $code ), 0, 40 );
		update_option( self::MAIL_OPTION, $s, false );
	}

	/**
	 * Name of the active mail transport, without configuration details.
	 *
	 * @return string
	 */
	public static function mailer_name() {
		$map = array(
			'WPMailSMTP\Core' => 'WP Mail SMTP',
			'FluentMail\App\Application' => 'FluentSMTP',
			'Postman\Postman' => 'Post SMTP',
			'EasyWPSMTP'      => 'Easy WP SMTP',
		);
		foreach ( $map as $class => $label ) {
			if ( class_exists( $class ) ) {
				return $label;
			}
		}
		if ( defined( 'WPMS_PLUGIN_VER' ) ) {
			return 'WP Mail SMTP';
		}
		return 'PHP mail / default';
	}

	/**
	 * Runs the form discovery check and the wp_mail() delivery health check.
	 *
	 * @param string $trigger scheduled|manual.
	 * @return array Check result (metadata only).
	 */
	public static function run_checks( $trigger = 'scheduled' ) {
		$found = FormArrived_Forms::discover();
		$reg   = FormArrived_Forms::get_registry();
		$mail  = self::get_mail_stats();

		$enabled = 0;
		foreach ( $reg as $row ) {
			if ( ! empty( $row['enabled'] ) ) {
				$enabled++;
			}
		}

		$mail_status = 'unknown';
		if ( (int) $mail['failed'] > 0 && (int) $mail['last_failed_at'] >= (int) $mail['last_sent_at'] ) {
			$mail_status = 'failing';
		} elseif ( (int) $mail['sent'] > 0 ) {
			$mail_status = 'ok';
		}

		// Wave 2B fix (C-5): a wp_mail() outcome of "unknown" (no observed outcome, e.g.
		// WordPress 5.6-5.8 without wp_mail_succeeded, or no mail sent yet) is never
		// reported as ok. It is surfaced explicitly as unknown / unverified.
		if ( ! function_exists( 'wp_mail' ) || 'failing' === $mail_status ) {
			$status = 'attention';
		} elseif ( 'ok' === $mail_status ) {
			$status = 'ok';
		} else {
			$status = 'unknown';
		}

		$result = array(
			'checked_at'  => time(),
			'trigger'     => 'manual' === $trigger ? 'manual' : 'scheduled',
			'forms_found' => (int) $found,
			'forms_enabled' => $enabled,
			'mail_callable' => function_exists( 'wp_mail' ),
			'mail_hooks_available' => version_compare( get_bloginfo( 'version' ), '5.9', '>=' ),
			'mail_status' => $mail_status,
			'mailer_name' => self::mailer_name(),
			'status'      => $status,
		);
		update_option( self::CHECK_OPTION, $result, false );

		$log   = get_option( self::LOG_OPTION, array() );
		$log   = is_array( $log ) ? $log : array();
		$log[] = $result;
		if ( count( $log ) > self::MAX_LOG ) {
			$log = array_slice( $log, -self::MAX_LOG );
		}
		update_option( self::LOG_OPTION, $log, false );
		return $result;
	}

	/**
	 * Builds the metadata-only sync payload.
	 *
	 * @return array
	 */
	public static function build_sync_payload() {
		$forms      = array();
		$discovered = 0;
		foreach ( FormArrived_Forms::get_registry() as $row ) {
			$discovered++;
			// Wave 2B fix (C-5): only monitored forms are synced/tracked server-side.
			if ( ! FormArrived_Forms::is_monitored( $row ) ) {
				continue;
			}
			$forms[] = array(
				'plugin'             => isset( $row['plugin'] ) ? (string) $row['plugin'] : '',
				'form_id'            => isset( $row['form_id'] ) ? (string) $row['form_id'] : '',
				'title_hash'         => isset( $row['title_hash'] ) ? (string) $row['title_hash'] : '',
				'enabled'            => ! empty( $row['enabled'] ) ? 1 : 0,
				'never_test'         => isset( $row['classification'] ) && 'never_test' === $row['classification'] ? 1 : 0,
				'submission_count'   => isset( $row['submission_count'] ) ? (int) $row['submission_count'] : 0,
				'last_submission_at' => isset( $row['last_submission_at'] ) ? (int) $row['last_submission_at'] : 0,
			);
		}
		$mail  = self::get_mail_stats();
		$check = get_option( self::CHECK_OPTION, array() );
		return array(
			'schema'         => 'formarrived-wp-sync/1',
			'plugin_version' => FORMARRIVED_VERSION,
			'site_url'       => home_url( '/' ),
			'wp_version'     => get_bloginfo( 'version' ),
			'php_version'    => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
			'generated_at'   => time(),
			'paused'         => self::is_paused() ? 1 : 0,
			'form_count'     => $discovered,
			'monitored_count' => count( $forms ),
			'forms'          => $forms,
			'mail_stats'     => array(
				'sent'            => (int) $mail['sent'],
				'failed'          => (int) $mail['failed'],
				'last_sent_at'    => (int) $mail['last_sent_at'],
				'last_failed_at'  => (int) $mail['last_failed_at'],
				'last_error_code' => (string) $mail['last_error_code'],
				'mailer_name'     => self::mailer_name(),
			),
			'checks'         => is_array( $check ) ? $check : array(),
		);
	}

	/**
	 * WP-Cron callback: scheduled form and wp_mail() delivery checks.
	 * Skips when the per-site Pause auto-scan toggle is on.
	 *
	 * @return array|false Result, or false when skipped.
	 */
	public static function run_scheduled_check() {
		if ( self::is_paused() ) {
			update_option( 'formarrived_last_skip', array( 'at' => time(), 'reason' => 'auto_scan_paused' ), false );
			return false;
		}
		$result = self::run_checks( 'scheduled' );
		if ( FormArrived_API::is_connected() ) {
			FormArrived_API::sync( self::build_sync_payload(), 'scheduled' );
		}
		return $result;
	}

	/**
	 * Manual "Run check now" from the admin screen. Allowed while paused because it is
	 * an explicit administrator action, not an automatic scan.
	 *
	 * @return array
	 */
	public static function run_manual_check() {
		$result = self::run_checks( 'manual' );
		if ( FormArrived_API::is_connected() ) {
			FormArrived_API::sync( self::build_sync_payload(), 'manual' );
		}
		return $result;
	}
}
