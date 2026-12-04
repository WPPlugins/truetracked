<?php
/**
 * Same-origin proxy: the fallback for blocked event requests.
 *
 * @package TrueTracked
 */

defined( 'ABSPATH' ) || exit;

/**
 * When an ad blocker stops the browser from reaching the tracker host, the SDK retries
 * `POST {site}/{proxy slug}/event`. This class answers that path on the store's own
 * domain and forwards the event to TrueTracked.
 *
 * The forwarded request comes from this server, so the visitor's IP is restated in
 * X-TT-Client-IP and signed with the site secret (X-TT-Ts / X-TT-Sig over "{ts}.{ip}");
 * the tracker trusts that IP only when the signature checks out.
 *
 * Only `event` and `health` are forwarded, nothing else, so the store is never an open
 * relay to the tracker.
 */
class TrueTracked_Proxy {

	const QUERY_VAR = 'truetracked_proxy';

	/** Same limit as the tracker. */
	const MAX_BODY = 50000;

	/** Deepest nesting kept inside an event's `payload`. */
	const MAX_DEPTH = 16;

	/*
	 * The fields the TrueTracked script sends with an event, by type. Every other field
	 * is dropped, and each kept value is sanitized for its type before it is forwarded.
	 * `workspace_id`, `email`, `cookies` and `payload` have their own rules.
	 */

	/** Plain text and ids: sanitize_text_field(). */
	const TEXT_FIELDS = array( 'tt_user_id', 'tt_session_id', 'event_id', 'event_name', 'event_category', 'event_source', 'page_title', 'phone', 'customer_id', 'external_id', 'checkout_token', 'currency', 'coupon', 'transaction_id', 'fp' );

	/** Addresses: esc_url_raw(), http and https only. */
	const URL_FIELDS = array( 'page_url', 'landing_page' );

	/** Numbers: kept only when numeric, else 0. */
	const NUMBER_FIELDS = array( 'is_landing', 'screen_width', 'screen_height', 'viewport_width', 'viewport_height', 'value', 'cart_quantity', 'cart_total', 'sub_total', 'shipping', 'tax' );

	/** Lists of text (one entry per cart item). */
	const TEXT_LIST_FIELDS = array( 'item_ids', 'item_variants', 'item_skus', 'item_names' );

	/** Lists of numbers (one entry per cart item). */
	const NUMBER_LIST_FIELDS = array( 'item_prices', 'item_quantities' );

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_rewrite' ) );
		add_filter( 'query_vars', array( __CLASS__, 'query_vars' ) );
		add_action( 'parse_request', array( __CLASS__, 'handle' ), 0 );
	}

	/**
	 * Rewrite rule for "{slug}/event" and "{slug}/health".
	 *
	 * @return void
	 */
	public static function register_rewrite() {
		$slug = TrueTracked_Settings::proxy_slug();
		add_rewrite_rule( '^' . preg_quote( $slug, '#' ) . '/(event|health)/?$', 'index.php?' . self::QUERY_VAR . '=$matches[1]', 'top' );
	}

	/**
	 * Public query var.
	 *
	 * @param array $vars Vars.
	 * @return array
	 */
	public static function query_vars( $vars ) {
		$vars[] = self::QUERY_VAR;
		return $vars;
	}

	/**
	 * Answer the proxy path before WordPress runs its main query.
	 *
	 * @param WP $wp Current request.
	 * @return void
	 */
	public static function handle( $wp ) {
		if ( empty( $wp->query_vars[ self::QUERY_VAR ] ) ) {
			return;
		}
		$route = (string) $wp->query_vars[ self::QUERY_VAR ];

		nocache_headers();
		header( 'X-Robots-Tag: noindex' );

		if ( ! TrueTracked_Settings::is_connected() ) {
			self::respond( array( 'success' => false ), 404 );
		}

		if ( 'health' === $route ) {
			self::health();
		}

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( 'POST' !== $method ) {
			self::respond( array( 'success' => false ), 405 );
		}
		self::forward_event();
	}

	/**
	 * GET {slug}/health: is the proxy path reachable, and does the tracker answer?
	 * Used by the self-test on the settings page.
	 *
	 * @return void
	 */
	private static function health() {
		$response = wp_remote_get( TrueTracked_Settings::tracker_url() . '/health', array( 'timeout' => 5 ) );
		$upstream = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		self::respond(
			array(
				'success'  => 200 === $upstream,
				'proxy'    => true,
				'upstream' => $upstream,
			)
		);
	}

	/**
	 * POST {slug}/event: forward one analytics event to the tracker.
	 *
	 * Public endpoint: it receives events from anonymous visitors, often on cached pages,
	 * and does not read or change any site data. Only a valid event for this site's own
	 * workspace is forwarded (see read_event()).
	 *
	 * @return void
	 */
	private static function forward_event() {
		$length = isset( $_SERVER['CONTENT_LENGTH'] ) ? absint( $_SERVER['CONTENT_LENGTH'] ) : 0;
		if ( $length > self::MAX_BODY ) {
			self::respond(
				array(
					'success' => false,
					'error'   => 'Payload too large',
				),
				413
			);
		}
		$body = self::read_event();
		if ( '' === $body ) {
			self::respond( array( 'success' => false ), 400 );
		}

		$ip        = self::client_ip();
		$timestamp = (string) time();
		$headers   = array(
			'Content-Type'   => 'text/plain',
			'X-TT-Proxy'     => 'wp',
			'X-TT-Client-IP' => $ip,
			'X-TT-Ts'        => $timestamp,
			'X-TT-Sig'       => TrueTracked_Api::sign( $timestamp, $ip ),
		);
		if ( ! empty( $_SERVER['HTTP_USER_AGENT'] ) ) {
			$headers['User-Agent'] = sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) );
		}
		if ( ! empty( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) ) {
			$headers['Accept-Language'] = sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) );
		}

		$response = wp_remote_post(
			TrueTracked_Settings::tracker_url() . '/event',
			array(
				'timeout'     => 5,
				'redirection' => 0,
				'headers'     => $headers,
				'body'        => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			self::respond( array( 'success' => false ), 502 );
		}

		// Only a JSON object or array from the tracker is passed back, re-encoded.
		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $code < 200 || $code > 599 || ! is_array( $data ) ) {
			self::respond( array( 'success' => false ), 502 );
		}
		self::respond( $data, $code );
	}

	/**
	 * The posted event, sanitized and re-encoded, or '' if it is not a valid event.
	 *
	 * The SDK posts JSON as text/plain, so the body is read from php://input. Nothing from
	 * it is forwarded as received: sanitize_event() builds a new event from the known
	 * fields only, each one sanitized for its type.
	 *
	 * @return string
	 */
	private static function read_event() {
		$raw = file_get_contents( 'php://input', false, null, 0, self::MAX_BODY + 1 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading php://input.
		if ( ! is_string( $raw ) || '' === $raw || strlen( $raw ) > self::MAX_BODY ) {
			return '';
		}

		$input = json_decode( $raw, false, 32 );
		if ( ! $input instanceof stdClass ) {
			return '';
		}
		$event = self::sanitize_event( $input );
		if ( null === $event ) {
			return '';
		}

		$body = wp_json_encode( $event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		return ( is_string( $body ) && strlen( $body ) <= self::MAX_BODY ) ? $body : '';
	}

	/**
	 * Build the event to forward from the decoded body: known fields only, each value
	 * sanitized and validated for its type. Null when the event is not valid (another
	 * workspace, no event name, no http(s) page address).
	 *
	 * @param stdClass $input Decoded request body.
	 * @return array|null
	 */
	private static function sanitize_event( $input ) {
		$workspace_id = (string) TrueTracked_Settings::get( 'workspace_id' );
		if ( '' === $workspace_id || ! isset( $input->workspace_id ) || ! is_string( $input->workspace_id ) || ! hash_equals( $workspace_id, $input->workspace_id ) ) {
			return null;
		}

		$event = array( 'workspace_id' => $workspace_id );
		foreach ( get_object_vars( $input ) as $key => $value ) {
			$key = (string) $key;
			if ( in_array( $key, self::TEXT_FIELDS, true ) ) {
				$clean = self::clean_scalar( $value );
				if ( null !== $clean ) {
					$event[ $key ] = $clean;
				}
			} elseif ( in_array( $key, self::URL_FIELDS, true ) ) {
				$event[ $key ] = is_string( $value ) ? self::clean_url( $value, array( 'http', 'https' ) ) : '';
			} elseif ( 'referrer' === $key ) {
				// Android apps report themselves as android-app://{package}/.
				$event[ $key ] = is_string( $value ) ? self::clean_url( $value, array( 'http', 'https', 'android-app' ) ) : '';
			} elseif ( 'email' === $key ) {
				$event[ $key ] = is_string( $value ) ? sanitize_email( $value ) : '';
			} elseif ( in_array( $key, self::NUMBER_FIELDS, true ) ) {
				$event[ $key ] = self::clean_number( $value );
			} elseif ( in_array( $key, self::TEXT_LIST_FIELDS, true ) ) {
				$event[ $key ] = is_array( $value ) ? array_map( array( __CLASS__, 'clean_list_text' ), array_values( $value ) ) : array();
			} elseif ( in_array( $key, self::NUMBER_LIST_FIELDS, true ) ) {
				$event[ $key ] = is_array( $value ) ? array_map( array( __CLASS__, 'clean_number' ), array_values( $value ) ) : array();
			} elseif ( 'cookies' === $key ) {
				$event[ $key ] = self::clean_cookies( $value );
			} elseif ( 'payload' === $key ) {
				$event[ $key ] = self::clean_payload( $value );
			}
		}

		if ( empty( $event['event_name'] ) || ! is_string( $event['event_name'] ) || strlen( $event['event_name'] ) > 200 ) {
			return null;
		}
		if ( empty( $event['page_url'] ) ) {
			return null;
		}
		return $event;
	}

	/**
	 * A text field: strings through sanitize_text_field(), numbers kept as numbers (a
	 * customer id can be one), anything else dropped (null).
	 *
	 * @param mixed $value Value.
	 * @return string|int|float|null
	 */
	private static function clean_scalar( $value ) {
		if ( is_string( $value ) ) {
			return sanitize_text_field( $value );
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			return $value;
		}
		return null;
	}

	/**
	 * One entry of a text list: like clean_scalar(), with '' for anything else.
	 *
	 * @param mixed $value Value.
	 * @return string|int|float
	 */
	private static function clean_list_text( $value ) {
		$clean = self::clean_scalar( $value );
		return null === $clean ? '' : $clean;
	}

	/**
	 * A number, or a string holding one (kept as sent); 0 for anything else.
	 *
	 * @param mixed $value Value.
	 * @return int|float|string
	 */
	private static function clean_number( $value ) {
		if ( is_int( $value ) || is_float( $value ) ) {
			return $value;
		}
		if ( is_string( $value ) && is_numeric( trim( $value ) ) ) {
			return trim( $value );
		}
		return 0;
	}

	/**
	 * A page address through esc_url_raw() with the given protocols, or '' when it is not
	 * one of them or has no host.
	 *
	 * Browsers leave a few characters unencoded in a query string, such as the braces of
	 * an ad link whose macro was never filled in ("tt_adid={{ad.id}}"). esc_url_raw()
	 * would delete them, which turns that broken id into one that looks real, so they
	 * are percent-encoded first. The tracker decodes query values, so it reads the same
	 * value either way.
	 *
	 * @param string $url       Address.
	 * @param array  $protocols Allowed protocols.
	 * @return string
	 */
	private static function clean_url( $url, $protocols ) {
		if ( '' === $url ) {
			return '';
		}
		$url    = strtr(
			$url,
			array(
				'{'  => '%7B',
				'}'  => '%7D',
				'^'  => '%5E',
				'`'  => '%60',
				'\\' => '%5C',
			)
		);
		$url    = esc_url_raw( $url, $protocols );
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		if ( '' === $url || ! in_array( $scheme, $protocols, true ) || ! wp_parse_url( $url, PHP_URL_HOST ) ) {
			return '';
		}
		return $url;
	}

	/**
	 * Advertising cookie ids (`_fbp`, `_ga` ...): names of letters, digits and
	 * underscores; values limited to letters, digits and . _ - + / = % : | ~ (what these
	 * ids are made of). Encoded as an object, also when empty.
	 *
	 * @param mixed $value Value.
	 * @return stdClass
	 */
	private static function clean_cookies( $value ) {
		$cookies = new stdClass();
		if ( ! $value instanceof stdClass ) {
			return $cookies;
		}
		foreach ( get_object_vars( $value ) as $name => $cookie ) {
			$name = (string) $name;
			if ( ! is_string( $cookie ) || ! preg_match( '/^[A-Za-z0-9_]{1,64}$/', $name ) ) {
				continue;
			}
			$cookie = preg_replace( '/[^A-Za-z0-9._\-+\/=%:|~]/', '', $cookie );
			if ( '' !== $cookie && strlen( $cookie ) <= 1000 ) {
				$cookies->$name = $cookie;
			}
		}
		return $cookies;
	}

	/**
	 * The event's properties, which the SDK sends as a JSON string: decoded, every key and
	 * value sanitized (see clean_value()), and encoded again. '{}' when it is not JSON.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private static function clean_payload( $value ) {
		if ( ! is_string( $value ) || '' === $value ) {
			return '{}';
		}
		$decoded = json_decode( $value, false, self::MAX_DEPTH );
		if ( ! $decoded instanceof stdClass && ! is_array( $decoded ) ) {
			return '{}';
		}
		$encoded = wp_json_encode( self::clean_value( $decoded, 0 ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		return is_string( $encoded ) ? $encoded : '{}';
	}

	/**
	 * One value inside the payload: addresses through clean_url(), other strings through
	 * sanitize_text_field(), numbers / booleans / null kept, lists and objects cleaned
	 * the same way, keys limited to letters, digits, '_', '-' and '.'.
	 *
	 * @param mixed $value Value.
	 * @param int   $depth Nesting depth.
	 * @return mixed
	 */
	private static function clean_value( $value, $depth ) {
		if ( is_string( $value ) ) {
			if ( preg_match( '#^https?://#i', $value ) ) {
				return self::clean_url( $value, array( 'http', 'https' ) );
			}
			return sanitize_text_field( $value );
		}
		if ( is_int( $value ) || is_float( $value ) || is_bool( $value ) || null === $value ) {
			return $value;
		}
		if ( $depth >= self::MAX_DEPTH ) {
			return null;
		}
		if ( is_array( $value ) ) {
			$list = array();
			foreach ( $value as $item ) {
				$list[] = self::clean_value( $item, $depth + 1 );
			}
			return $list;
		}
		if ( $value instanceof stdClass ) {
			$object = new stdClass();
			foreach ( get_object_vars( $value ) as $key => $item ) {
				$key = preg_replace( '/[^A-Za-z0-9_.\-]/', '', (string) $key );
				if ( '' !== $key ) {
					$object->$key = self::clean_value( $item, $depth + 1 );
				}
			}
			return $object;
		}
		return null;
	}

	/**
	 * Send a JSON answer and stop. wp_send_json() sets the Content-Type, encodes the
	 * data with wp_json_encode() and ends the request.
	 *
	 * @param array $data   Response data.
	 * @param int   $status HTTP status code.
	 * @return void
	 */
	private static function respond( $data, $status = 200 ) {
		wp_send_json( $data, $status );
	}

	/**
	 * The visitor's IP. Behind a CDN or load balancer REMOTE_ADDR is that hop, so the
	 * usual forwarding headers come first, public addresses only (a private one is an
	 * internal hop).
	 *
	 * @return string
	 */
	public static function client_ip() {
		/**
		 * Filters whether forwarding headers are trusted for the visitor IP. Turn off on
		 * servers that face visitors directly (then those headers are client-controlled).
		 *
		 * @param bool $trust Trust forwarding headers.
		 */
		$trust   = (bool) apply_filters( 'truetracked_trust_proxy_headers', true );
		$sources = $trust ? array( 'HTTP_CF_CONNECTING_IP', 'HTTP_TRUE_CLIENT_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR' ) : array();

		foreach ( $sources as $key ) {
			if ( empty( $_SERVER[ $key ] ) ) {
				continue;
			}
			$chain = explode( ',', sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) ) );
			foreach ( $chain as $candidate ) {
				$ip = filter_var( trim( $candidate ), FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
				if ( $ip ) {
					return (string) $ip;
				}
			}
		}

		$remote = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$ip     = filter_var( $remote, FILTER_VALIDATE_IP );
		return $ip ? (string) $ip : '';
	}
}
