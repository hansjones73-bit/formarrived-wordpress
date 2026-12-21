<?php
/**
 * FormArrived API client: HMAC-signed requests pinned to api.formarrived.com.
 *
 * Signature scheme (matches the FormArrived API verifier):
 *   message   = UPPER(METHOD) "\n" PATH "\n" TIMESTAMP "\n" NONCE "\n" lowercase_hex( sha256( raw_body ) )
 *   signature = lowercase_hex( HMAC-SHA256( key = site_secret, message ) )
 * Headers: X-FA-Site-Id, X-FA-Timestamp, X-FA-Nonce, X-FA-Signature.
 *
 * Requests are only made after the site owner connects the site (opt-in), never follow
 * redirects, and are pinned to the fixed https://api.formarrived.com origin.
 *
 * @package FormArrived
 */

defined( 'ABSPATH' ) || exit;

/**
 * API client.
 */
class FormArrived_API {

	const SECRET_OPTION    = 'formarrived_site_secret_enc';
	const SITE_ID_OPTION   = 'formarrived_site_id';
	const CONNECTED_OPTION = 'formarrived_connected';
	const DECRYPT_FAILED   = 'formarrived_key_decrypt_failed';
	const LAST_SYNC_OPTION = 'formarrived_last_sync';

	/**
	 * Builds the canonical string to sign.
	 *
	 * @param string $method    HTTP method.
	 * @param string $path      Request path, e.g. /v1/heartbeat.
	 * @param string $timestamp Unix timestamp as string.
	 * @param string $nonce     Unique nonce.
	 * @param string $body      Raw request body.
	 * @return string
	 */
	public static function canonical_string( $method, $path, $timestamp, $nonce, $body ) {
		return strtoupper( (string) $method ) . "\n" . (string) $path . "\n" . (string) $timestamp . "\n" . (string) $nonce . "\n" . hash( 'sha256', (string) $body );
	}

	/**
	 * Computes the hex HMAC-SHA256 signature.
	 *
	 * @param string $secret    Site secret.
	 * @param string $method    HTTP method.
	 * @param string $path      Path.
	 * @param string $timestamp Timestamp.
	 * @param string $nonce     Nonce.
	 * @param string $body      Raw body.
	 * @return string
	 */
	public static function sign( $secret, $method, $path, $timestamp, $nonce, $body ) {
		return hash_hmac( 'sha256', self::canonical_string( $method, $path, $timestamp, $nonce, $body ), (string) $secret );
	}

	/**
	 * Builds signed headers for a request.
	 *
	 * @param string      $site_id   Site ID.
	 * @param string      $secret    Site secret.
	 * @param string      $method    Method.
	 * @param string      $path      Path.
	 * @param string      $body      Raw body.
	 * @param int|null    $timestamp Optional fixed timestamp (tests).
	 * @param string|null $nonce     Optional fixed nonce (tests).
	 * @return array
	 */
	public static function signed_headers( $site_id, $secret, $method, $path, $body, $timestamp = null, $nonce = null ) {
		$timestamp = null === $timestamp ? (string) time() : (string) $timestamp;
		$nonce     = null === $nonce ? bin2hex( random_bytes( 16 ) ) : (string) $nonce;
		return array(
			'Content-Type'   => 'application/json',
			'X-FA-Site-Id'   => (string) $site_id,
			'X-FA-Timestamp' => $timestamp,
			'X-FA-Nonce'     => $nonce,
			'X-FA-Signature' => self::sign( $secret, $method, $path, $timestamp, $nonce, $body ),
		);
	}

	/**
	 * True when the site owner has connected the site.
	 *
	 * @return bool
	 */
	public static function is_connected() {
		return (bool) get_option( self::CONNECTED_OPTION, 0 ) && '' !== (string) get_option( self::SITE_ID_OPTION, '' ) && '' !== (string) get_option( self::SECRET_OPTION, '' );
	}

	/**
	 * Stores the site secret encrypted at rest.
	 *
	 * @param string $secret Site secret.
	 * @return bool
	 */
	public static function store_secret( $secret ) {
		$enc = FormArrived_Crypto::encrypt( (string) $secret );
		if ( false === $enc ) {
			return false;
		}
		update_option( self::SECRET_OPTION, $enc, false );
		delete_option( self::DECRYPT_FAILED );
		return true;
	}

	/**
	 * Loads the decrypted site secret.
	 *
	 * @return string|false
	 */
	public static function load_secret() {
		$enc = (string) get_option( self::SECRET_OPTION, '' );
		if ( '' === $enc ) {
			return false;
		}
		$plain = FormArrived_Crypto::decrypt( $enc );
		if ( false === $plain || '' === $plain ) {
			update_option( self::DECRYPT_FAILED, 1, false );
			return false;
		}
		return $plain;
	}

	/**
	 * Removes connection credentials locally.
	 */
	public static function disconnect() {
		delete_option( self::SECRET_OPTION );
		delete_option( self::SITE_ID_OPTION );
		delete_option( self::CONNECTED_OPTION );
		delete_option( self::DECRYPT_FAILED );
		delete_option( self::LAST_SYNC_OPTION );
	}

	/**
	 * Verifies a URL is exactly on the pinned API origin.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public static function is_pinned_url( $url ) {
		$parts = wp_parse_url( (string) $url );
		$base  = wp_parse_url( FORMARRIVED_API_BASE );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return false;
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return false;
		}
		return 'https' === strtolower( $parts['scheme'] ) && strtolower( $parts['host'] ) === strtolower( $base['host'] ) && ( ! isset( $parts['port'] ) || 443 === (int) $parts['port'] );
	}

	/**
	 * Connects the site with a single-use connect token from the FormArrived dashboard.
	 *
	 * @param string $connect_token Connect token.
	 * @return true|WP_Error
	 */
	public static function connect( $connect_token ) {
		$connect_token = trim( (string) $connect_token );
		if ( '' === $connect_token ) {
			return new WP_Error( 'formarrived_empty_token', __( 'Enter a connect token.', 'formarrived' ) );
		}
		$path = '/v1/connect';
		$url  = FORMARRIVED_API_BASE . $path;
		if ( ! self::is_pinned_url( $url ) ) {
			return new WP_Error( 'formarrived_unpinned', __( 'API endpoint is not allowed.', 'formarrived' ) );
		}
		$body = wp_json_encode(
			array(
				'connect_token'  => $connect_token,
				'site_url'       => home_url( '/' ),
				'plugin_version' => FORMARRIVED_VERSION,
			)
		);
		$response = wp_remote_post(
			$url,
			array(
				'headers'     => array( 'Content-Type' => 'application/json' ),
				'body'        => $body,
				'timeout'     => 15,
				'redirection' => 0,
				'sslverify'   => true,
			)
		);
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'formarrived_connect_network', __( 'Could not reach the FormArrived API.', 'formarrived' ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			return new WP_Error( 'formarrived_connect_http', __( 'The connect token was not accepted.', 'formarrived' ) );
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) || empty( $data['site_id'] ) || ! is_scalar( $data['site_id'] ) || empty( $data['site_secret'] ) || ! is_scalar( $data['site_secret'] ) ) {
			return new WP_Error( 'formarrived_connect_body', __( 'The FormArrived API response was malformed.', 'formarrived' ) );
		}
		if ( ! self::store_secret( (string) $data['site_secret'] ) ) {
			return new WP_Error( 'formarrived_store_failed', __( 'Could not store the site credential securely.', 'formarrived' ) );
		}
		update_option( self::SITE_ID_OPTION, sanitize_text_field( (string) $data['site_id'] ), false );
		update_option( self::CONNECTED_OPTION, 1, false );
		return true;
	}

	/**
	 * Sends a signed POST to a pinned API path. Requires opt-in (connected site).
	 *
	 * @param string $path    Path beginning with /v1/.
	 * @param array  $payload Payload (will be PII-stripped and allow-listed).
	 * @return array|WP_Error array( 'code' => int, 'body' => array )
	 */
	public static function signed_post( $path, $payload ) {
		if ( ! self::is_connected() ) {
			return new WP_Error( 'formarrived_not_connected', __( 'This site is not connected to FormArrived.', 'formarrived' ) );
		}
		if ( ! preg_match( '#^/v1/[a-z0-9/_\-]+$#', (string) $path ) ) {
			return new WP_Error( 'formarrived_bad_path', __( 'API path is not allowed.', 'formarrived' ) );
		}
		$url = FORMARRIVED_API_BASE . $path;
		if ( ! self::is_pinned_url( $url ) ) {
			return new WP_Error( 'formarrived_unpinned', __( 'API endpoint is not allowed.', 'formarrived' ) );
		}
		$secret = self::load_secret();
		if ( false === $secret ) {
			return new WP_Error( 'formarrived_no_secret', __( 'The stored site credential could not be read. Please reconnect.', 'formarrived' ) );
		}
		$payload = FormArrived_Privacy::allowlist_sync_payload( $payload );
		if ( FormArrived_Privacy::contains_pii( $payload ) ) {
			return new WP_Error( 'formarrived_pii_blocked', __( 'Sync payload failed the privacy check.', 'formarrived' ) );
		}
		$body    = (string) wp_json_encode( $payload );
		$headers = self::signed_headers( (string) get_option( self::SITE_ID_OPTION, '' ), $secret, 'POST', $path, $body );
		$response = wp_remote_post(
			$url,
			array(
				'headers'     => $headers,
				'body'        => $body,
				'timeout'     => 15,
				'redirection' => 0,
				'sslverify'   => true,
			)
		);
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'formarrived_network', __( 'Could not reach the FormArrived API.', 'formarrived' ) );
		}
		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		return array(
			'code' => (int) wp_remote_retrieve_response_code( $response ),
			'body' => is_array( $decoded ) ? $decoded : array(),
		);
	}

	/**
	 * Syncs metadata-only status to the API heartbeat endpoint.
	 *
	 * @param array  $payload Metadata payload.
	 * @param string $trigger scheduled|manual.
	 * @return array Summary stored locally (no secrets).
	 */
	public static function sync( $payload, $trigger = 'scheduled' ) {
		$payload['trigger'] = in_array( $trigger, array( 'scheduled', 'manual' ), true ) ? $trigger : 'scheduled';
		$result             = self::signed_post( '/v1/heartbeat', $payload );
		$summary            = array(
			'at'     => time(),
			'ok'     => false,
			'code'   => 0,
			'reason' => '',
		);
		if ( is_wp_error( $result ) ) {
			$summary['reason'] = sanitize_key( $result->get_error_code() );
		} else {
			$summary['code'] = $result['code'];
			$summary['ok']   = $result['code'] >= 200 && $result['code'] < 300;
			if ( ! $summary['ok'] ) {
				$summary['reason'] = 'http_' . $result['code'];
			}
		}
		update_option( self::LAST_SYNC_OPTION, $summary, false );
		return $summary;
	}
}
