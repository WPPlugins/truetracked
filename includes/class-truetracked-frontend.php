<?php
/**
 * Storefront: loads the TrueTracked SDK and fires the page's first events.
 *
 * @package TrueTracked
 */

defined( 'ABSPATH' ) || exit;

/**
 * Prints, as early as possible in <head>:
 * 1. the queue stub (window.truetracked) + window.__tt page data,
 * 2. the `tt_ref` visitor cookie, sent as `external_id` on every event: the bridge the
 *    order webhook uses to find this visitor,
 * 3. the SDK tag, and the inline first events (page / product / category / search).
 *
 * Only PAGE data goes into the HTML. Page caches serve one copy to many visitors, so
 * cart contents and the logged-in customer never do (they come from
 * TrueTracked_Cart's no-cache endpoint instead).
 */
class TrueTracked_Frontend {

	const REF_COOKIE = 'tt_ref';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'wp_head', array( __CLASS__, 'print_head' ), 1 );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_set_ref_cookie' ) );
	}

	/**
	 * Whether this request should be tracked.
	 *
	 * @return bool
	 */
	public static function should_track() {
		static $result = null;
		if ( null !== $result ) {
			return $result;
		}
		$result = false;
		if ( ! TrueTracked_Settings::is_connected() ) {
			return $result;
		}
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || is_feed() || is_robots() || is_trackback() ) {
			return $result;
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return $result;
		}
		// Theme customizer and post previews are the site owner editing, not visitors.
		if ( is_preview() || is_customize_preview() ) {
			return $result;
		}
		if ( is_user_logged_in() && ! self::should_track_user( wp_get_current_user() ) ) {
			return $result;
		}
		/**
		 * Filters whether TrueTracked tracks the current request.
		 *
		 * @param bool $track Whether to track.
		 */
		$result = (bool) apply_filters( 'truetracked_should_track', true );
		return $result;
	}

	/**
	 * Whether a logged-in user is tracked (not in an excluded role, such as your own team).
	 *
	 * @param WP_User $user User.
	 * @return bool
	 */
	public static function should_track_user( $user ) {
		$excluded = (array) TrueTracked_Settings::get( 'excluded_roles' );
		return ! array_intersect( (array) $user->roles, $excluded );
	}

	/**
	 * Same-origin proxy path for blocked events (empty when unavailable). The SDK
	 * retries a failed POST to `{path}/event` on the store's own domain.
	 *
	 * @return string e.g. "/ttk4p9xq2m"
	 */
	public static function fallback_path() {
		if ( '' === (string) get_option( 'permalink_structure' ) ) {
			return ''; // Plain permalinks: no rewrite rule, so no proxy path.
		}
		$base = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		$path = untrailingslashit( $base ) . '/' . TrueTracked_Settings::proxy_slug();
		// Must match the tracker's check (lowercase slug segments only).
		return preg_match( '#^(/[a-z0-9-]{1,40}){1,5}$#', $path ) ? $path : '';
	}

	/**
	 * Refresh the ref cookie from PHP on pages caches never store (cart, checkout,
	 * account). A cookie set by the server is not cut to 7 days by Safari the way a
	 * cookie set by JavaScript is.
	 *
	 * @return void
	 */
	public static function maybe_set_ref_cookie() {
		if ( headers_sent() || ! self::should_track() || ! function_exists( 'is_cart' ) ) {
			return;
		}
		if ( ! ( is_cart() || is_checkout() || is_account_page() ) ) {
			return;
		}
		$ref = self::current_ref();
		if ( '' === $ref ) {
			$ref = wp_generate_uuid4();
		}
		setcookie(
			self::REF_COOKIE,
			$ref,
			array(
				'expires'  => time() + YEAR_IN_SECONDS,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'secure'   => is_ssl(),
				'httponly' => false, // The storefront script reads it.
				'samesite' => 'Lax',
			)
		);
		$_COOKIE[ self::REF_COOKIE ] = $ref;
	}

	/**
	 * The visitor's ref cookie, validated.
	 *
	 * @return string
	 */
	public static function current_ref() {
		$ref = isset( $_COOKIE[ self::REF_COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ self::REF_COOKIE ] ) ) : '';
		return preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $ref ) ? $ref : '';
	}

	/**
	 * Attributes that keep optimisers (WP Rocket, LiteSpeed, Autoptimize, Cloudflare
	 * Rocket Loader) from delaying or bundling our tags.
	 *
	 * @return array
	 */
	public static function no_optimize_attributes() {
		return array(
			'data-cfasync'            => 'false',
			'data-no-optimize'        => '1',
			'data-no-defer'           => '1',
			'data-no-minify'          => '1',
			'data-pagespeed-no-defer' => '',
		);
	}

	/**
	 * Whether this page is WooCommerce's answer to the product page's add-to-cart form.
	 * Without AJAX on product pages (the default), the form posts to the product URL and
	 * the same page comes back: the shopper never left it, so it is not a new page view or
	 * product view. Only POSTs count: a `?add-to-cart=`
	 * link can be a real landing from an email or ad, with UTMs. Page caches never store a
	 * POST response, so reading the request here is cache safe.
	 *
	 * @return bool
	 */
	public static function is_add_to_cart_response() {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- only checks that WooCommerce's own form was posted; nothing is processed.
		return 'POST' === $method && isset( $_POST['add-to-cart'] );
	}

	/**
	 * Data about the current page for the inline events.
	 *
	 * @return array
	 */
	private static function page_data() {
		$data = array(
			'platform' => TrueTracked_Plugin::woo_active() ? 'woocommerce' : 'wordpress',
			'page'     => 'other',
		);
		if ( self::is_add_to_cart_response() ) {
			$data['atc'] = true; // The head script skips the page / product view (see above).
		}

		if ( ! TrueTracked_Plugin::woo_active() ) {
			if ( is_search() ) {
				$data['page']        = 'search';
				$data['search_term'] = get_search_query( false );
			}
			return $data;
		}

		$data['currency'] = get_woocommerce_currency();

		if ( is_product() ) {
			$product = wc_get_product( get_queried_object_id() );
			if ( $product ) {
				$data['page']    = 'product';
				$data['product'] = TrueTracked_Products::view_item( $product );
			}
		} elseif ( is_product_category() || is_product_tag() ) {
			$term                     = get_queried_object();
			$data['page']             = 'collection';
			$data['collection_id']    = $term ? (string) $term->term_id : '';
			$data['collection_title'] = $term ? $term->name : '';
		} elseif ( is_shop() && ! is_search() ) {
			$data['page']             = 'collection';
			$data['collection_id']    = 'shop';
			$data['collection_title'] = get_the_title( wc_get_page_id( 'shop' ) );
		} elseif ( is_search() ) {
			$data['page']        = 'search';
			$data['search_term'] = get_search_query( false );
		} elseif ( is_order_received_page() ) {
			$data['page'] = 'thankyou';
		} elseif ( is_checkout() ) {
			$data['page'] = 'checkout';
		} elseif ( is_cart() ) {
			$data['page'] = 'cart';
		}

		return $data;
	}

	/**
	 * The head block.
	 *
	 * @return void
	 */
	public static function print_head() {
		if ( ! self::should_track() ) {
			return;
		}

		$tracker   = TrueTracked_Settings::tracker_url();
		$workspace = (string) TrueTracked_Settings::get( 'workspace_id' );
		$fallback  = self::fallback_path();
		$sdk_url   = $tracker . '/tt.js?w=' . rawurlencode( $workspace ) . ( '' !== $fallback ? '&fb=' . rawurlencode( $fallback ) : '' );

		printf( "<link rel=\"preconnect\" href=\"%s\" crossorigin>\n", esc_url( $tracker ) );

		$config = array(
			'w'      => $workspace,
			'cookie' => self::REF_COOKIE,
			'page'   => self::page_data(),
			// Login / sign-up identity (TrueTracked_Identity): flag cookie, where to ask, nonce.
			'ident'  => TrueTracked_Identity::COOKIE,
			'ajax'   => admin_url( 'admin-ajax.php' ),
			'inonce' => is_user_logged_in() ? wp_create_nonce( TrueTracked_Identity::ACTION ) : '',
			'cpath'  => COOKIEPATH ? COOKIEPATH : '/',
		);

		// Readable source of the inline events. Kept small; everything else is in the SDK.
		$js = 'window.truetracked=window.truetracked||function(){(window.truetracked.q=window.truetracked.q||[]).push(arguments)};'
			. 'window.truetracked._w=' . wp_json_encode( $workspace ) . ';'
			. 'window.__tt=' . wp_json_encode( $config ) . ';'
			. '(function(){try{'
			. 'var c=window.__tt,tt=window.truetracked,n=c.cookie;'
			// Visitor ref cookie: kept for a year, refreshed on every page.
			. 'var m=document.cookie.match(new RegExp("(?:^|; )"+n+"=([^;]*)")),r=m?decodeURIComponent(m[1]):"";'
			. 'if(!/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/.test(r)){'
			. 'r=(window.crypto&&crypto.randomUUID)?crypto.randomUUID():"xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx".replace(/[xy]/g,function(x){var v=Math.random()*16|0;return(x==="x"?v:(v&3|8)).toString(16)});}'
			. 'document.cookie=n+"="+r+"; max-age=31536000; path=/; SameSite=Lax"+(location.protocol==="https:"?"; Secure":"");'
			. 'c.ref=r;'
			. 'var p=c.page,base={external_id:r};if(p.currency)base.currency=p.currency;'
			// p.atc: the page came back from the add-to-cart form, not a new view.
			. 'if(!p.atc){'
			. 'tt("track","page_viewed",base);'
			. 'if(p.page==="product"&&p.product){var it=p.product;tt("track","product_viewed",{items:[it],value:it.price,currency:p.currency,external_id:r});}'
			. 'if(p.page==="collection"){tt("track","collection_viewed",{collection_id:p.collection_id,collection_title:p.collection_title,currency:p.currency,external_id:r});}'
			. 'if(p.page==="search"&&p.search_term){tt("track","search_submitted",{search_term:p.search_term,currency:p.currency,external_id:r});}'
			. '}'
			// After login / sign-up: fetch the email once and send email_captured. Calls
			// window.truetracked at send time, because the SDK has replaced the stub by then.
			. 'var im=document.cookie.match(new RegExp("(?:^|; )"+c.ident+"=([^;]*)"));'
			. 'if(im&&c.inonce){document.cookie=c.ident+"=; max-age=0; path="+c.cpath;'
			. 'fetch(c.ajax+"?action=truetracked_whoami&_wpnonce="+encodeURIComponent(c.inonce),{credentials:"same-origin",cache:"no-store"}).then(function(x){return x.json();}).then(function(d){'
			. 'if(d&&d.email){window.truetracked("track","email_captured",{email:d.email,source:im[1]==="register"?"register":"login",customer_id:d.customer_id,external_id:r});}}).catch(function(){});}'
			. '}catch(e){}})();';

		wp_print_inline_script_tag( $js, array_merge( array( 'id' => 'truetracked-init' ), self::no_optimize_attributes() ) );
		wp_print_script_tag(
			array_merge(
				array(
					'id'    => 'truetracked-sdk',
					'src'   => $sdk_url,
					'async' => true,
				),
				self::no_optimize_attributes()
			)
		);
	}
}
