<?php
/**
 * Signed HTTP calls to TrueTracked.
 *
 * @package TrueTracked
 */

defined( 'ABSPATH' ) || exit;

/**
 * Every call after Connect is signed with the site secret:
 * X-TT-Signature = hex HMAC-SHA256( "{timestamp}.{body}", secret ).
 * TrueTracked checks the same signature on every call.
 */
class TrueTracked_Api {

	/**
	 * This site's host as TrueTracked knows it.
	 *
	 * @return string
	 */
	public static function site_host() {
		return strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	}

	/**
	 * Sign a payload.
	 *
	 * @param string $timestamp Unix seconds.
	 * @param string $payload   Exact string to sign.
	 * @return string
	 */
	public static function sign( $timestamp, $payload ) {
		return hash_hmac( 'sha256', $timestamp . '.' . $payload, TrueTracked_Settings::secret() );
	}

	/**
	 * POST a signed JSON body.
	 *
	 * @param string $url     Full URL.
	 * @param array  $data    Body.
	 * @param int    $timeout Seconds.
	 * @return array{code:int, body:array, error:string}
	 */
	public static function signed_post( $url, array $data, $timeout = 15 ) {
		$body      = wp_json_encode( $data );
		$timestamp = (string) time();

		$response = wp_remote_post(
			$url,
			array(
				'timeout' => $timeout,
				'headers' => array(
					'Content-Type'        => 'application/json',
					'X-TT-Site'           => self::site_host(),
					'X-TT-Timestamp'      => $timestamp,
					'X-TT-Signature'      => self::sign( $timestamp, $body ),
					'X-TT-Plugin-Version' => TRUETRACKED_VERSION,
				),
				'body'    => $body,
			)
		);

		return self::parse( $response );
	}

	/**
	 * Unsigned JSON POST (only the connect code exchange).
	 *
	 * @param string $url  Full URL.
	 * @param array  $data Body.
	 * @return array{code:int, body:array, error:string}
	 */
	public static function post( $url, array $data ) {
		$response = wp_remote_post(
			$url,
			array(
				'timeout' => 15,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode( $data ),
			)
		);
		return self::parse( $response );
	}

	/**
	 * Normalise a wp_remote_* result.
	 *
	 * @param array|WP_Error $response Response.
	 * @return array{code:int, body:array, error:string}
	 */
	private static function parse( $response ) {
		if ( is_wp_error( $response ) ) {
			return array(
				'code'  => 0,
				'body'  => array(),
				'error' => $response->get_error_message(),
			);
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$json = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$body = is_array( $json ) ? $json : array();
		return array(
			'code'  => $code,
			'body'  => $body,
			'error' => ( $code >= 200 && $code < 300 ) ? '' : ( isset( $body['error'] ) ? (string) $body['error'] : 'HTTP ' . $code ),
		);
	}

	/**
	 * App endpoint URL.
	 *
	 * @param string $path e.g. "status".
	 * @return string
	 */
	public static function app_endpoint( $path ) {
		return TrueTracked_Settings::app_url() . '/api/v1/connect/wordpress/' . $path;
	}
}
