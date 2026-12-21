<?php
/**
 * FormArrived admin UI: Settings > FormArrived.
 *
 * Every state-changing handler verifies the nonce first and then the
 * manage_options capability. All input is unslashed and sanitised; all output is escaped.
 *
 * @package FormArrived
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin screens and handlers.
 */
class FormArrived_Admin {

	const PAGE_SLUG = 'formarrived';

	/**
	 * Pricing table shown in the admin UI (USD per month).
	 *
	 * @return array
	 */
	public static function plans() {
		return array(
			array( 'name' => 'Free', 'price' => '$0', 'sites' => 1, 'forms' => 3 ),
			array( 'name' => 'Starter', 'price' => '$19', 'sites' => 5, 'forms' => 10 ),
			array( 'name' => 'Pro', 'price' => '$49', 'sites' => 25, 'forms' => 50 ),
			array( 'name' => 'Agency', 'price' => '$119', 'sites' => 100, 'forms' => 200 ),
		);
	}

	/**
	 * Registers admin hooks.
	 */
	public static function register_hooks() {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'admin_post_formarrived_save_settings', array( __CLASS__, 'handle_save_settings' ) );
		add_action( 'admin_post_formarrived_connect', array( __CLASS__, 'handle_connect' ) );
		add_action( 'admin_post_formarrived_disconnect', array( __CLASS__, 'handle_disconnect' ) );
		add_action( 'admin_post_formarrived_run_check', array( __CLASS__, 'handle_run_check' ) );
		add_action( 'admin_post_formarrived_save_forms', array( __CLASS__, 'handle_save_forms' ) );
		add_action( 'admin_notices', array( __CLASS__, 'maybe_key_notice' ) );
	}

	/**
	 * Adds the settings page.
	 */
	public static function add_menu() {
		add_options_page(
			__( 'FormArrived', 'formarrived' ),
			__( 'FormArrived', 'formarrived' ),
			'manage_options',
			self::PAGE_SLUG,
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Loads local admin assets on the FormArrived screen only.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public static function enqueue_assets( $hook ) {
		if ( 'settings_page_' . self::PAGE_SLUG !== $hook ) {
			return;
		}
		wp_enqueue_style( 'formarrived-admin', FORMARRIVED_URL . 'assets/admin.css', array(), FORMARRIVED_VERSION );
	}

	/**
	 * Gate for admin-post handlers: nonce first, then capability.
	 *
	 * @param string $action Nonce action.
	 * @return true|WP_Error
	 */
	public static function authorize( $action ) {
		$nonce = isset( $_REQUEST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, $action ) ) {
			return new WP_Error( 'formarrived_bad_nonce', __( 'The security check failed. Please reload the page and try again.', 'formarrived' ), array( 'status' => 403 ) );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'formarrived_forbidden', __( 'You do not have permission to manage FormArrived settings.', 'formarrived' ), array( 'status' => 403 ) );
		}
		return true;
	}

	/**
	 * Stops with 403 when authorization fails.
	 *
	 * @param string $action Nonce action.
	 */
	private static function require_authorized( $action ) {
		$ok = self::authorize( $action );
		if ( is_wp_error( $ok ) ) {
			$data   = $ok->get_error_data();
			$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 403;
			wp_die( esc_html( $ok->get_error_message() ), esc_html__( 'FormArrived', 'formarrived' ), array( 'response' => (int) esc_html( $status ) ) );
		}
	}

	/**
	 * Redirects back to the settings page with a status code.
	 *
	 * @param string $status Status slug.
	 */
	private static function redirect_back( $status ) {
		wp_safe_redirect( admin_url( 'options-general.php?page=' . self::PAGE_SLUG . '&formarrived_status=' . rawurlencode( sanitize_key( $status ) ) ) );
		exit;
	}

	/**
	 * Saves settings: pause toggle and scan interval.
	 */
	public static function handle_save_settings() {
		self::require_authorized( 'formarrived_save_settings' );
		$settings = FormArrived_Monitor::get_settings();
		// Checkbox absent means unchecked.
		$settings['pause_auto_scan'] = isset( $_POST['formarrived_pause_auto_scan'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['formarrived_pause_auto_scan'] ) ) ? 1 : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$interval = isset( $_POST['formarrived_scan_interval'] ) ? sanitize_key( wp_unslash( $_POST['formarrived_scan_interval'] ) ) : 'hourly'; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$settings['scan_interval'] = in_array( $interval, array( 'hourly', 'twicedaily', 'daily' ), true ) ? $interval : 'hourly';
		update_option( 'formarrived_settings', $settings );

		// Apply the interval to the scheduled event.
		$next = wp_next_scheduled( FORMARRIVED_CRON_HOOK );
		if ( $next ) {
			wp_clear_scheduled_hook( FORMARRIVED_CRON_HOOK );
		}
		wp_schedule_event( time() + HOUR_IN_SECONDS, $settings['scan_interval'], FORMARRIVED_CRON_HOOK );

		self::redirect_back( 'settings_saved' );
	}

	/**
	 * Connects the site using a connect token.
	 */
	public static function handle_connect() {
		self::require_authorized( 'formarrived_connect' );
		$token  = isset( $_POST['formarrived_connect_token'] ) ? sanitize_text_field( wp_unslash( $_POST['formarrived_connect_token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$result = FormArrived_API::connect( $token );
		self::redirect_back( is_wp_error( $result ) ? 'connect_failed' : 'connected' );
	}

	/**
	 * Disconnects locally.
	 */
	public static function handle_disconnect() {
		self::require_authorized( 'formarrived_disconnect' );
		FormArrived_API::disconnect();
		self::redirect_back( 'disconnected' );
	}

	/**
	 * Runs a manual check.
	 */
	public static function handle_run_check() {
		self::require_authorized( 'formarrived_run_check' );
		FormArrived_Monitor::run_manual_check();
		self::redirect_back( 'check_done' );
	}

	/**
	 * Saves per-form monitoring toggles.
	 */
	public static function handle_save_forms() {
		self::require_authorized( 'formarrived_save_forms' );
		$enabled = array();
		if ( isset( $_POST['formarrived_enabled'] ) && is_array( $_POST['formarrived_enabled'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$raw = wp_unslash( $_POST['formarrived_enabled'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			foreach ( $raw as $k ) {
				if ( is_scalar( $k ) ) {
					$enabled[] = sanitize_text_field( (string) $k );
				}
			}
		}
		foreach ( array_keys( FormArrived_Forms::get_registry() ) as $key ) {
			FormArrived_Forms::set_enabled( $key, in_array( (string) $key, $enabled, true ) );
		}
		self::redirect_back( 'forms_saved' );
	}

	/**
	 * Notice when the stored credential cannot be decrypted.
	 */
	public static function maybe_key_notice() {
		if ( ! current_user_can( 'manage_options' ) || ! get_option( FormArrived_API::DECRYPT_FAILED, 0 ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>' . esc_html__( 'FormArrived could not read its stored site credential (WordPress salts may have changed). Please reconnect the site.', 'formarrived' ) . ' <a href="' . esc_url( admin_url( 'options-general.php?page=' . self::PAGE_SLUG ) ) . '">' . esc_html__( 'Open FormArrived settings', 'formarrived' ) . '</a></p></div>';
	}

	/**
	 * Renders a small admin-post form.
	 *
	 * @param string $action  Action name.
	 * @param string $label   Button label.
	 * @param string $class   Button class.
	 * @param string $extra   Extra escaped inner HTML.
	 */
	private static function action_form_open( $action ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="fa-inline-form">';
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '" />';
		wp_nonce_field( $action );
	}

	/**
	 * Formats a timestamp for display.
	 *
	 * @param int $ts Timestamp.
	 * @return string
	 */
	private static function when( $ts ) {
		$ts = (int) $ts;
		if ( $ts <= 0 ) {
			return __( 'never', 'formarrived' );
		}
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts );
	}

	/**
	 * Renders the settings page.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'formarrived' ), '', array( 'response' => 403 ) );
		}
		$settings  = FormArrived_Monitor::get_settings();
		$paused    = ! empty( $settings['pause_auto_scan'] );
		$connected = FormArrived_API::is_connected();
		$site_id   = (string) get_option( FormArrived_API::SITE_ID_OPTION, '' );
		$registry  = FormArrived_Forms::get_registry();
		$labels    = FormArrived_Forms::plugin_labels();
		$mail      = FormArrived_Monitor::get_mail_stats();
		$check     = get_option( FormArrived_Monitor::CHECK_OPTION, array() );
		$counts    = FormArrived_Forms::counts();
		// Wave 2B fix (C-5): show the check status explicitly; "unknown" is shown as unverified, never as ok.
		$check_status = is_array( $check ) && isset( $check['status'] ) ? (string) $check['status'] : '';
		$status_labels = array(
			'ok'        => __( 'OK: wp_mail() handoff succeeded', 'formarrived' ),
			'attention' => __( 'Attention: wp_mail() failures observed', 'formarrived' ),
			'unknown'   => __( 'Unknown / unverified: no wp_mail() outcome observed yet', 'formarrived' ),
		);
		$status_label = isset( $status_labels[ $check_status ] ) ? $status_labels[ $check_status ] : __( 'Not checked yet', 'formarrived' );
		$sync      = get_option( FormArrived_API::LAST_SYNC_OPTION, array() );
		$next      = wp_next_scheduled( FORMARRIVED_CRON_HOOK );
		$status    = isset( $_GET['formarrived_status'] ) ? sanitize_key( wp_unslash( $_GET['formarrived_status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		$messages = array(
			'settings_saved' => __( 'Settings saved.', 'formarrived' ),
			'connected'      => __( 'Site connected to FormArrived.', 'formarrived' ),
			'connect_failed' => __( 'Could not connect. Check the connect token and try again.', 'formarrived' ),
			'disconnected'   => __( 'Site disconnected.', 'formarrived' ),
			'check_done'     => __( 'Check completed.', 'formarrived' ),
			'forms_saved'    => __( 'Form monitoring choices saved.', 'formarrived' ),
		);
		?>
		<div class="wrap fa-wrap">
			<header class="fa-header">
				<div>
					<h1 class="fa-title"><?php esc_html_e( 'FormArrived', 'formarrived' ); ?></h1>
					<p class="fa-sub"><?php esc_html_e( 'Form and email delivery watchdog for WordPress', 'formarrived' ); ?> &middot; <a href="https://tessarallc.com/"><?php esc_html_e( 'by Tessara', 'formarrived' ); ?></a></p>
				</div>
				<span class="fa-badge <?php echo $paused ? 'fa-badge-warn' : 'fa-badge-ok'; ?>"><?php echo $paused ? esc_html__( 'Auto-scan paused', 'formarrived' ) : esc_html__( 'Auto-scan active', 'formarrived' ); ?></span>
			</header>

			<?php if ( '' !== $status && isset( $messages[ $status ] ) ) : ?>
				<div class="notice <?php echo 'connect_failed' === $status ? 'notice-error' : 'notice-success'; ?> is-dismissible"><p><?php echo esc_html( $messages[ $status ] ); ?></p></div>
			<?php endif; ?>

			<div class="fa-grid">
				<section class="fa-card" aria-labelledby="fa-connection-title">
					<h2 id="fa-connection-title"><?php esc_html_e( 'Connection', 'formarrived' ); ?></h2>
					<?php if ( $connected ) : ?>
						<p><?php esc_html_e( 'Connected. Site ID:', 'formarrived' ); ?> <code><?php echo esc_html( $site_id ); ?></code></p>
						<p class="fa-muted"><?php esc_html_e( 'Sync requests are signed with HMAC-SHA256 and sent only to api.formarrived.com.', 'formarrived' ); ?></p>
						<?php self::action_form_open( 'formarrived_disconnect' ); ?>
							<button type="submit" class="button fa-btn-secondary"><?php esc_html_e( 'Disconnect', 'formarrived' ); ?></button>
						</form>
					<?php else : ?>
						<p class="fa-muted"><?php esc_html_e( 'Paste the connect token from your FormArrived dashboard (WordPress plugin panel). The token alone connects this site; no account ID is needed. Nothing is sent to FormArrived until you connect.', 'formarrived' ); ?></p>
						<?php self::action_form_open( 'formarrived_connect' ); ?>
							<label class="fa-label" for="formarrived_connect_token"><?php esc_html_e( 'Connect token', 'formarrived' ); ?></label>
							<input type="password" class="fa-input" id="formarrived_connect_token" name="formarrived_connect_token" autocomplete="off" />
							<button type="submit" class="button fa-btn"><?php esc_html_e( 'Connect site', 'formarrived' ); ?></button>
						</form>
					<?php endif; ?>
					<?php if ( is_array( $sync ) && ! empty( $sync['at'] ) ) : ?>
						<p class="fa-muted"><?php echo esc_html( sprintf( /* translators: 1: time, 2: result */ __( 'Last sync: %1$s (%2$s)', 'formarrived' ), self::when( $sync['at'] ), ! empty( $sync['ok'] ) ? __( 'ok', 'formarrived' ) : __( 'failed', 'formarrived' ) ) ); ?></p>
					<?php endif; ?>
				</section>

				<section class="fa-card" aria-labelledby="fa-scan-title">
					<h2 id="fa-scan-title"><?php esc_html_e( 'Scheduled checks', 'formarrived' ); ?></h2>
					<?php self::action_form_open( 'formarrived_save_settings' ); ?>
						<p class="fa-check">
							<label><input type="checkbox" name="formarrived_pause_auto_scan" value="1" <?php checked( $paused ); ?> /> <?php esc_html_e( 'Pause auto-scan for this site', 'formarrived' ); ?></label>
						</p>
						<p class="fa-muted"><?php esc_html_e( 'When paused, the WP-Cron scheduled form and wp_mail() delivery checks and automatic syncs are skipped. Manual checks still work.', 'formarrived' ); ?></p>
						<p>
							<label class="fa-label" for="formarrived_scan_interval"><?php esc_html_e( 'Check interval', 'formarrived' ); ?></label>
							<select class="fa-input" id="formarrived_scan_interval" name="formarrived_scan_interval">
								<?php foreach ( array( 'hourly' => __( 'Hourly', 'formarrived' ), 'twicedaily' => __( 'Twice daily', 'formarrived' ), 'daily' => __( 'Daily', 'formarrived' ) ) as $val => $lab ) : ?>
									<option value="<?php echo esc_attr( $val ); ?>" <?php selected( $settings['scan_interval'], $val ); ?>><?php echo esc_html( $lab ); ?></option>
								<?php endforeach; ?>
							</select>
						</p>
						<button type="submit" class="button fa-btn"><?php esc_html_e( 'Save settings', 'formarrived' ); ?></button>
					</form>
					<p class="fa-muted"><?php echo esc_html( sprintf( /* translators: %s: time */ __( 'Next scheduled check: %s', 'formarrived' ), $next ? esc_html( self::when( $next ) ) : esc_html__( 'not scheduled', 'formarrived' ) ) ); ?></p>
					<?php self::action_form_open( 'formarrived_run_check' ); ?>
						<button type="submit" class="button fa-btn-secondary"><?php esc_html_e( 'Run check now', 'formarrived' ); ?></button>
					</form>
				</section>
			</div>

			<section class="fa-card" aria-labelledby="fa-status-title">
				<h2 id="fa-status-title"><?php esc_html_e( 'Delivery status', 'formarrived' ); ?></h2>
				<div class="fa-kpis">
					<div class="fa-kpi"><span class="fa-kpi-label"><?php esc_html_e( 'Forms found', 'formarrived' ); ?></span><span class="fa-kpi-value"><?php echo esc_html( (string) count( $registry ) ); ?></span></div>
					<div class="fa-kpi"><span class="fa-kpi-label"><?php esc_html_e( 'Forms monitored', 'formarrived' ); ?></span><span class="fa-kpi-value"><?php echo esc_html( (string) (int) $counts['monitored'] ); ?></span></div>
					<div class="fa-kpi"><span class="fa-kpi-label"><?php esc_html_e( 'wp_mail() sent', 'formarrived' ); ?></span><span class="fa-kpi-value"><?php echo esc_html( (string) (int) $mail['sent'] ); ?></span></div>
					<div class="fa-kpi"><span class="fa-kpi-label"><?php esc_html_e( 'wp_mail() failed', 'formarrived' ); ?></span><span class="fa-kpi-value"><?php echo esc_html( (string) (int) $mail['failed'] ); ?></span></div>
					<div class="fa-kpi"><span class="fa-kpi-label"><?php esc_html_e( 'Last check', 'formarrived' ); ?></span><span class="fa-kpi-value fa-kpi-small"><?php echo esc_html( is_array( $check ) && ! empty( $check['checked_at'] ) ? self::when( $check['checked_at'] ) : __( 'never', 'formarrived' ) ); ?></span></div>
				</div>
				<p class="fa-muted"><?php echo esc_html( sprintf( /* translators: %s: mailer name */ __( 'Active mailer: %s', 'formarrived' ), FormArrived_Monitor::mailer_name() ) ); ?></p>
				<p class="fa-muted" id="fa-check-status"><?php echo esc_html( sprintf( /* translators: %s: check status */ __( 'Last check status: %s', 'formarrived' ), $status_label ) ); ?></p>
				<p class="fa-muted"><?php esc_html_e( 'wp_mail() outcomes show whether WordPress handed the message to your mailer. They do not prove final inbox delivery.', 'formarrived' ); ?></p>
			</section>

			<section class="fa-card" aria-labelledby="fa-forms-title">
				<h2 id="fa-forms-title"><?php esc_html_e( 'Forms', 'formarrived' ); ?></h2>
				<p class="fa-muted"><?php esc_html_e( 'Forms are discovered from Contact Form 7, WPForms, Gravity Forms, Elementor Forms and native WordPress. Monitoring is off by default. Payment, checkout, donation, login, registration, password reset and account forms can never be enabled.', 'formarrived' ); ?></p>
				<?php if ( empty( $registry ) ) : ?>
					<p><?php esc_html_e( 'No forms discovered yet. Run a check to discover forms.', 'formarrived' ); ?></p>
				<?php else : ?>
					<?php self::action_form_open( 'formarrived_save_forms' ); ?>
					<div class="fa-table-wrap">
						<table class="fa-table">
							<thead><tr>
								<th scope="col"><?php esc_html_e( 'Monitor', 'formarrived' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Form plugin', 'formarrived' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Form ID', 'formarrived' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Type', 'formarrived' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Submissions seen', 'formarrived' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Last submission', 'formarrived' ); ?></th>
							</tr></thead>
							<tbody>
							<?php foreach ( $registry as $key => $row ) : ?>
								<?php $never = isset( $row['classification'] ) && 'never_test' === $row['classification']; ?>
								<tr>
									<td data-label="<?php esc_attr_e( 'Monitor', 'formarrived' ); ?>"><input type="checkbox" name="formarrived_enabled[]" value="<?php echo esc_attr( $key ); ?>" <?php checked( ! empty( $row['enabled'] ) ); ?> <?php disabled( $never ); ?> aria-label="<?php esc_attr_e( 'Monitor this form', 'formarrived' ); ?>" /></td>
									<td data-label="<?php esc_attr_e( 'Form plugin', 'formarrived' ); ?>"><?php echo esc_html( isset( $labels[ $row['plugin'] ] ) ? $labels[ $row['plugin'] ] : $row['plugin'] ); ?></td>
									<td data-label="<?php esc_attr_e( 'Form ID', 'formarrived' ); ?>"><code><?php echo esc_html( $row['form_id'] ); ?></code></td>
									<td data-label="<?php esc_attr_e( 'Type', 'formarrived' ); ?>"><?php echo $never ? esc_html__( 'Never tested', 'formarrived' ) : esc_html( isset( $row['classification'] ) ? ucfirst( $row['classification'] ) : '' ); ?></td>
									<td data-label="<?php esc_attr_e( 'Submissions seen', 'formarrived' ); ?>"><?php echo esc_html( (string) (int) $row['submission_count'] ); ?></td>
									<td data-label="<?php esc_attr_e( 'Last submission', 'formarrived' ); ?>"><?php echo esc_html( self::when( isset( $row['last_submission_at'] ) ? $row['last_submission_at'] : 0 ) ); ?></td>
								</tr>
							<?php endforeach; ?>
							</tbody>
						</table>
					</div>
					<button type="submit" class="button fa-btn"><?php esc_html_e( 'Save form choices', 'formarrived' ); ?></button>
					</form>
				<?php endif; ?>
			</section>

			<section class="fa-card" aria-labelledby="fa-privacy-title">
				<h2 id="fa-privacy-title"><?php esc_html_e( 'Privacy', 'formarrived' ); ?></h2>
				<p><?php esc_html_e( 'FormArrived never reads, stores or sends visitor names, email addresses, phone numbers, message content or IP addresses. Only form metadata, counters, mail outcomes and timing are kept.', 'formarrived' ); ?></p>
			</section>

			<section class="fa-card" aria-labelledby="fa-plans-title">
				<h2 id="fa-plans-title"><?php esc_html_e( 'Plans', 'formarrived' ); ?></h2>
				<div class="fa-table-wrap">
					<table class="fa-table fa-plans">
						<thead><tr>
							<th scope="col"><?php esc_html_e( 'Plan', 'formarrived' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Price', 'formarrived' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Sites', 'formarrived' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Forms per site', 'formarrived' ); ?></th>
						</tr></thead>
						<tbody>
						<?php foreach ( self::plans() as $plan ) : ?>
							<tr>
								<td data-label="<?php esc_attr_e( 'Plan', 'formarrived' ); ?>"><?php echo esc_html( $plan['name'] ); ?></td>
								<td data-label="<?php esc_attr_e( 'Price', 'formarrived' ); ?>"><?php echo esc_html( $plan['price'] . ' / ' . __( 'month', 'formarrived' ) ); ?></td>
								<td data-label="<?php esc_attr_e( 'Sites', 'formarrived' ); ?>"><?php echo esc_html( (string) $plan['sites'] ); ?></td>
								<td data-label="<?php esc_attr_e( 'Forms per site', 'formarrived' ); ?>"><?php echo esc_html( (string) $plan['forms'] ); ?></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				</div>
				<p><a class="button fa-btn-secondary" href="https://formarrived.com/#pricing"><?php esc_html_e( 'View plans on formarrived.com', 'formarrived' ); ?></a></p>
			</section>

			<footer class="fa-footer">
				<nav aria-label="<?php esc_attr_e( 'FormArrived legal and support links', 'formarrived' ); ?>">
					<a href="https://formarrived.com/privacy.html"><?php esc_html_e( 'Privacy', 'formarrived' ); ?></a>
					<a href="https://formarrived.com/terms.html"><?php esc_html_e( 'Terms', 'formarrived' ); ?></a>
					<a href="https://formarrived.com/refund.html"><?php esc_html_e( 'Refunds', 'formarrived' ); ?></a>
					<a href="https://formarrived.com/support/"><?php esc_html_e( 'Support', 'formarrived' ); ?></a>
				</nav>
				<p><?php esc_html_e( 'Independent & Veteran-Owned · by Tessara LLC · Goose Creek, SC', 'formarrived' ); ?></p>
			</footer>
		</div>
		<?php
	}
}
