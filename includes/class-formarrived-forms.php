<?php
/**
 * FormArrived form integrations and discovery.
 *
 * Supported: Contact Form 7, WPForms, Gravity Forms, Elementor Forms, and native
 * WordPress forms (comment form and core hooks).
 *
 * Only metadata is recorded: which form plugin, the form ID, a one-way hash of the
 * form title, and counters. Visitor field values are never read, logged or stored.
 *
 * @package FormArrived
 */

defined( 'ABSPATH' ) || exit;

/**
 * Form discovery, classification and submission counters.
 */
class FormArrived_Forms {

	const REGISTRY_OPTION = 'formarrived_forms';
	const MAX_FORMS       = 500;

	/**
	 * Form categories that must never be tested.
	 *
	 * @var string[]
	 */
	const NEVER_TEST_WORDS = array( 'payment', 'checkout', 'donation', 'donate', 'login', 'log in', 'sign in', 'signin', 'register', 'registration', 'password', 'account', 'order', 'cart' );

	/**
	 * Registers hooks for every supported form plugin plus native WordPress.
	 */
	public static function register_hooks() {
		// Contact Form 7.
		add_action( 'wpcf7_mail_sent', array( __CLASS__, 'on_cf7_submission' ), 10, 1 );
		add_action( 'wpcf7_mail_failed', array( __CLASS__, 'on_cf7_submission' ), 10, 1 );

		// WPForms.
		add_action( 'wpforms_process_complete', array( __CLASS__, 'on_wpforms_submission' ), 10, 4 );

		// Gravity Forms.
		add_action( 'gform_after_submission', array( __CLASS__, 'on_gravity_submission' ), 10, 2 );

		// Elementor Forms.
		add_action( 'elementor_pro/forms/new_record', array( __CLASS__, 'on_elementor_submission' ), 10, 2 );

		// Native WordPress: comment form submissions.
		add_action( 'comment_post', array( __CLASS__, 'on_native_comment' ), 10, 1 );
	}

	/**
	 * Human labels for plugin slugs.
	 *
	 * @return array
	 */
	public static function plugin_labels() {
		return array(
			'cf7'       => 'Contact Form 7',
			'wpforms'   => 'WPForms',
			'gravity'   => 'Gravity Forms',
			'elementor' => 'Elementor Forms',
			'native'    => 'Native WordPress',
		);
	}

	/**
	 * Normalises a form ID to a safe short token.
	 *
	 * @param mixed $id Raw ID.
	 * @return string
	 */
	public static function normalize_form_id( $id ) {
		$id = is_scalar( $id ) ? (string) $id : '';
		$id = preg_replace( '/[^A-Za-z0-9_\-]/', '', $id );
		return substr( (string) $id, 0, 64 );
	}

	/**
	 * Registry key.
	 *
	 * @param string $plugin Plugin slug.
	 * @param string $form_id Form ID.
	 * @return string
	 */
	public static function key( $plugin, $form_id ) {
		return sanitize_key( $plugin ) . ':' . self::normalize_form_id( $form_id );
	}

	/**
	 * Classifies a form by its title. Returns 'never_test', 'contact' or 'unknown'.
	 * The title is only inspected locally and is never stored in clear text.
	 *
	 * @param string $title Form title.
	 * @return string
	 */
	public static function classify( $title ) {
		$t = strtolower( (string) $title );
		foreach ( self::NEVER_TEST_WORDS as $w ) {
			if ( '' !== $t && false !== strpos( $t, $w ) ) {
				return 'never_test';
			}
		}
		foreach ( array( 'contact', 'quote', 'inquiry', 'enquiry', 'support', 'feedback', 'request', 'get in touch' ) as $w ) {
			if ( false !== strpos( $t, $w ) ) {
				return 'contact';
			}
		}
		return 'unknown';
	}

	/**
	 * Returns the stored registry.
	 *
	 * @return array
	 */
	public static function get_registry() {
		$reg = get_option( self::REGISTRY_OPTION, array() );
		return is_array( $reg ) ? $reg : array();
	}

	/**
	 * Records or updates a form in the registry (metadata only).
	 *
	 * @param string $plugin    Plugin slug.
	 * @param mixed  $form_id   Form ID.
	 * @param string $title     Form title (hashed, used for classification only).
	 * @param bool   $submitted Whether this call is a submission event.
	 * @return string Registry key.
	 */
	public static function record_form( $plugin, $form_id, $title = '', $submitted = false ) {
		$labels = self::plugin_labels();
		if ( ! isset( $labels[ $plugin ] ) ) {
			return '';
		}
		$key = self::key( $plugin, $form_id );
		$reg = self::get_registry();
		if ( ! isset( $reg[ $key ] ) && count( $reg ) >= self::MAX_FORMS ) {
			return $key;
		}
		$row = isset( $reg[ $key ] ) && is_array( $reg[ $key ] ) ? $reg[ $key ] : array(
			'plugin'             => $plugin,
			'form_id'            => self::normalize_form_id( $form_id ),
			'title_hash'         => '',
			'classification'     => 'unknown',
			'enabled'            => 0,
			'submission_count'   => 0,
			'last_submission_at' => 0,
		);
		if ( '' !== (string) $title ) {
			$row['title_hash']     = substr( hash( 'sha256', (string) $title ), 0, 16 );
			$row['classification'] = self::classify( $title );
		}
		if ( 'never_test' === $row['classification'] ) {
			$row['enabled'] = 0;
		}
		// Wave 2B fix (C-5): honour the per-form Monitor toggle. Submissions on a
		// form whose monitoring is off (the default) or on a never-test form are
		// not counted or tracked. The form itself is still registered (metadata
		// only) so it appears in the Forms table where it can be enabled.
		if ( $submitted && self::is_monitored( $row ) ) {
			$row['submission_count']   = (int) $row['submission_count'] + 1;
			$row['last_submission_at'] = time();
		}
		$reg[ $key ] = $row;
		update_option( self::REGISTRY_OPTION, $reg, false );
		return $key;
	}

	/**
	 * True when a registry row is monitored: its Monitor toggle is on and it is not a never-test form.
	 *
	 * @param array $row Registry row.
	 * @return bool
	 */
	public static function is_monitored( $row ) {
		if ( ! is_array( $row ) || empty( $row['enabled'] ) ) {
			return false;
		}
		return ! ( isset( $row['classification'] ) && 'never_test' === $row['classification'] );
	}

	/**
	 * Counts for discovered vs monitored forms and submissions on monitored forms.
	 *
	 * @return array array( 'discovered' => int, 'monitored' => int, 'submissions' => int )
	 */
	public static function counts() {
		$out = array( 'discovered' => 0, 'monitored' => 0, 'submissions' => 0 );
		foreach ( self::get_registry() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$out['discovered']++;
			if ( self::is_monitored( $row ) ) {
				$out['monitored']++;
				$out['submissions'] += isset( $row['submission_count'] ) ? (int) $row['submission_count'] : 0;
			}
		}
		return $out;
	}

	/**
	 * Enables or disables monitoring for a form. Never-test forms cannot be enabled.
	 *
	 * @param string $key     Registry key.
	 * @param bool   $enabled Desired state.
	 * @return bool True if applied.
	 */
	public static function set_enabled( $key, $enabled ) {
		$reg = self::get_registry();
		if ( ! isset( $reg[ $key ] ) ) {
			return false;
		}
		if ( $enabled && isset( $reg[ $key ]['classification'] ) && 'never_test' === $reg[ $key ]['classification'] ) {
			return false;
		}
		$reg[ $key ]['enabled'] = $enabled ? 1 : 0;
		update_option( self::REGISTRY_OPTION, $reg, false );
		return true;
	}

	/**
	 * Contact Form 7 submission. The contact form object exposes id() and title().
	 *
	 * @param object $contact_form CF7 form object.
	 */
	public static function on_cf7_submission( $contact_form ) {
		$id    = is_object( $contact_form ) && method_exists( $contact_form, 'id' ) ? $contact_form->id() : '';
		$title = is_object( $contact_form ) && method_exists( $contact_form, 'title' ) ? $contact_form->title() : '';
		self::record_form( 'cf7', $id, $title, true );
	}

	/**
	 * WPForms submission. $form_data holds form settings; $entry_id and $fields are not read.
	 *
	 * @param array $fields    Submitted fields (never read).
	 * @param array $entry     Entry (never read).
	 * @param array $form_data Form settings.
	 * @param int   $entry_id  Entry ID (unused).
	 */
	public static function on_wpforms_submission( $fields, $entry, $form_data, $entry_id = 0 ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		unset( $fields, $entry, $entry_id );
		$id    = is_array( $form_data ) && isset( $form_data['id'] ) ? $form_data['id'] : '';
		$title = is_array( $form_data ) && isset( $form_data['settings']['form_title'] ) ? $form_data['settings']['form_title'] : '';
		self::record_form( 'wpforms', $id, $title, true );
	}

	/**
	 * Gravity Forms submission. The entry is never read.
	 *
	 * @param array $entry Entry (never read).
	 * @param array $form  Form object array.
	 */
	public static function on_gravity_submission( $entry, $form ) {
		unset( $entry );
		$id    = is_array( $form ) && isset( $form['id'] ) ? $form['id'] : '';
		$title = is_array( $form ) && isset( $form['title'] ) ? $form['title'] : '';
		self::record_form( 'gravity', $id, $title, true );
	}

	/**
	 * Elementor Forms submission. The record (field values) is never read.
	 *
	 * @param object $record       Record (never read).
	 * @param object $ajax_handler Ajax handler (unused).
	 */
	public static function on_elementor_submission( $record, $ajax_handler = null ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		unset( $ajax_handler );
		$id   = '';
		$name = '';
		if ( is_object( $record ) && method_exists( $record, 'get_form_settings' ) ) {
			$id   = $record->get_form_settings( 'id' );
			$name = $record->get_form_settings( 'form_name' );
		}
		self::record_form( 'elementor', $id, is_scalar( $name ) ? (string) $name : '', true );
	}

	/**
	 * Native WordPress comment form. Comment content and author are never read.
	 *
	 * @param int $comment_id Comment ID (unused).
	 */
	public static function on_native_comment( $comment_id ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		unset( $comment_id );
		self::record_form( 'native', 'comment-form', 'comment', true );
	}

	/**
	 * Discovers forms from installed form plugins (metadata only).
	 *
	 * @return int Number of forms in the registry after discovery.
	 */
	public static function discover() {
		// Contact Form 7.
		if ( class_exists( 'WPCF7_ContactForm' ) && method_exists( 'WPCF7_ContactForm', 'find' ) ) {
			$forms = WPCF7_ContactForm::find();
			if ( is_array( $forms ) ) {
				foreach ( $forms as $f ) {
					if ( is_object( $f ) && method_exists( $f, 'id' ) ) {
						self::record_form( 'cf7', $f->id(), method_exists( $f, 'title' ) ? $f->title() : '' );
					}
				}
			}
		}
		// WPForms.
		if ( function_exists( 'wpforms' ) ) {
			$wpforms = wpforms();
			if ( is_object( $wpforms ) && isset( $wpforms->form ) && is_object( $wpforms->form ) && method_exists( $wpforms->form, 'get' ) ) {
				$forms = $wpforms->form->get( '', array( 'posts_per_page' => self::MAX_FORMS ) );
				if ( is_array( $forms ) ) {
					foreach ( $forms as $f ) {
						if ( is_object( $f ) && isset( $f->ID ) ) {
							self::record_form( 'wpforms', $f->ID, isset( $f->post_title ) ? $f->post_title : '' );
						}
					}
				}
			}
		}
		// Gravity Forms.
		if ( class_exists( 'GFAPI' ) && method_exists( 'GFAPI', 'get_forms' ) ) {
			$forms = GFAPI::get_forms();
			if ( is_array( $forms ) ) {
				foreach ( $forms as $f ) {
					if ( is_array( $f ) && isset( $f['id'] ) ) {
						self::record_form( 'gravity', $f['id'], isset( $f['title'] ) ? $f['title'] : '' );
					}
				}
			}
		}
		// Elementor Forms: forms live inside Elementor documents; discovered when submitted.
		// Native WordPress comment form.
		self::record_form( 'native', 'comment-form', 'comment' );
		return count( self::get_registry() );
	}
}
