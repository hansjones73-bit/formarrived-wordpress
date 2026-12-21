<?php
/**
 * FormArrived privacy helpers: PII stripping and metadata allow-listing.
 *
 * @package FormArrived
 */

defined( 'ABSPATH' ) || exit;

/**
 * Removes visitor personal data from arrays before anything is stored or sent.
 */
class FormArrived_Privacy {

	/**
	 * Keys that may carry visitor PII or message content. Compared after normalisation.
	 *
	 * @var string[]
	 */
	const PII_KEYS = array(
		'email', 'e_mail', 'mail', 'your_email', 'user_email', 'from', 'to', 'cc', 'bcc', 'reply_to', 'replyto',
		'name', 'first_name', 'firstname', 'last_name', 'lastname', 'full_name', 'your_name', 'fname', 'lname',
		'phone', 'telephone', 'tel', 'mobile', 'fax',
		'message', 'msg', 'body', 'comment', 'comments', 'content', 'subject', 'text', 'inquiry', 'enquiry',
		'address', 'street', 'city', 'zip', 'postcode', 'postal_code',
		'ip', 'ip_address', 'remote_addr', 'user_agent', 'useragent', 'referer', 'referrer',
		'password', 'pass', 'username', 'user_login', 'headers', 'attachments', 'fields', 'values', 'posted_data',
		'entry', 'submission', 'cookies', 'cookie',
	);

	/**
	 * Metadata keys allowed to leave the site in an API sync payload.
	 *
	 * @var string[]
	 */
	const SYNC_ALLOWED_KEYS = array(
		'schema', 'plugin_version', 'site_url', 'wp_version', 'php_version', 'generated_at', 'paused',
		'forms', 'form_count', 'monitored_count', 'submissions', 'mail', 'mailer', 'checks', 'trigger',
		'plugin', 'form_id', 'title_hash', 'enabled', 'never_test', 'last_submission_at', 'submission_count',
		'sent', 'failed', 'last_sent_at', 'last_failed_at', 'last_error_code', 'name',
		'mail_stats', 'forms_found', 'forms_enabled', 'mail_callable', 'mail_hooks_available', 'checked_at', 'status', 'mailer_name', 'mail_status',
	);

	/**
	 * Normalises a key for comparison.
	 *
	 * @param string $key Raw key.
	 * @return string
	 */
	private static function norm_key( $key ) {
		$key = strtolower( (string) $key );
		$key = preg_replace( '/[^a-z0-9]+/', '_', $key );
		return trim( (string) $key, '_' );
	}

	/**
	 * Returns true when a key name indicates visitor PII or content.
	 *
	 * @param string $key Key name.
	 * @return bool
	 */
	public static function is_pii_key( $key ) {
		$n = self::norm_key( $key );
		if ( in_array( $n, self::PII_KEYS, true ) ) {
			return true;
		}
		foreach ( array( 'email', 'phone', 'message', 'password' ) as $needle ) {
			if ( false !== strpos( $n, $needle ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Redacts PII-looking patterns inside a string (emails, phone numbers, IPs).
	 *
	 * @param string $value Input string.
	 * @return string
	 */
	public static function redact_string( $value ) {
		$value = (string) $value;
		$value = preg_replace( '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[redacted-email]', $value );
		$value = preg_replace( '/\b\d{1,3}(?:\.\d{1,3}){3}\b/', '[redacted-ip]', (string) $value );
		$value = preg_replace( '/(?<!\w)\+?\d[\d\s().\-]{7,}\d(?!\w)/', '[redacted-phone]', (string) $value );
		return (string) $value;
	}

	/**
	 * Recursively removes PII keys and redacts PII-looking string values.
	 *
	 * @param mixed $data Arbitrary data.
	 * @return mixed Cleaned data.
	 */
	public static function strip_pii( $data ) {
		if ( is_array( $data ) ) {
			$out = array();
			foreach ( $data as $k => $v ) {
				if ( is_string( $k ) && self::is_pii_key( $k ) ) {
					continue;
				}
				$out[ $k ] = self::strip_pii( $v );
			}
			return $out;
		}
		if ( is_object( $data ) ) {
			return self::strip_pii( get_object_vars( $data ) );
		}
		if ( is_string( $data ) ) {
			return self::redact_string( $data );
		}
		return $data;
	}

	/**
	 * Keeps only allow-listed metadata keys (recursively) and strips PII.
	 *
	 * @param mixed $data Payload.
	 * @return mixed
	 */
	public static function allowlist_sync_payload( $data ) {
		$data = self::strip_pii( $data );
		return self::keep_allowed( $data );
	}

	/**
	 * Recursive allow-list filter.
	 *
	 * @param mixed $data Data.
	 * @return mixed
	 */
	private static function keep_allowed( $data ) {
		if ( ! is_array( $data ) ) {
			return $data;
		}
		$out = array();
		foreach ( $data as $k => $v ) {
			if ( is_int( $k ) ) {
				$out[] = self::keep_allowed( $v );
				continue;
			}
			if ( in_array( (string) $k, self::SYNC_ALLOWED_KEYS, true ) ) {
				$out[ $k ] = self::keep_allowed( $v );
			}
		}
		return $out;
	}

	/**
	 * Returns true if the data still contains an email address or a PII key anywhere.
	 * Used by tests and as a last guard before sending.
	 *
	 * @param mixed $data Data.
	 * @return bool
	 */
	public static function contains_pii( $data ) {
		if ( is_array( $data ) ) {
			foreach ( $data as $k => $v ) {
				if ( is_string( $k ) && self::is_pii_key( $k ) ) {
					return true;
				}
				if ( self::contains_pii( $v ) ) {
					return true;
				}
			}
			return false;
		}
		if ( is_string( $data ) ) {
			return (bool) preg_match( '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $data );
		}
		return false;
	}
}
