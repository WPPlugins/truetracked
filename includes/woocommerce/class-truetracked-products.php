<?php
/**
 * Product data: event items, and the catalog push to TrueTracked.
 *
 * @package TrueTracked
 */

defined( 'ABSPATH' ) || exit;

/**
 * Ids used everywhere (events, order line items, product rows), so reports and COGS join:
 * - item_id / product_id   = the parent product id
 * - item_variant / variant_id = the variation id, or the product id for a simple product
 *
 * Catalog push to TrueTracked: every product after Connect, in pages, then each product
 * again when it is saved or trashed.
 */
class TrueTracked_Products {

	const HOOK_PAGE    = 'truetracked_sync_products_page';
	const HOOK_PRODUCT = 'truetracked_sync_product';

	/** Products per page; variable products expand to one row per variation. */
	const PAGE_SIZE = 50;

	/** The app accepts at most 500 rows per request. */
	const MAX_ROWS = 500;

	/** Wait after a save, so bulk edits and the variation saves that follow collapse into one push. */
	const SAVE_DELAY = 60;

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'truetracked_connected', array( __CLASS__, 'start_full_sync' ) );
		add_action( self::HOOK_PAGE, array( __CLASS__, 'sync_page' ), 10, 2 );
		add_action( self::HOOK_PRODUCT, array( __CLASS__, 'sync_product' ), 10, 1 );
		add_action( 'woocommerce_new_product', array( __CLASS__, 'queue_product' ) );
		add_action( 'woocommerce_update_product', array( __CLASS__, 'queue_product' ) );
		add_action( 'woocommerce_update_product_variation', array( __CLASS__, 'queue_variation' ) );
		add_action( 'trashed_post', array( __CLASS__, 'queue_post' ) );
		add_action( 'untrashed_post', array( __CLASS__, 'queue_post' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'register_rest' ) );
	}

	/**
	 * POST /wp-json/truetracked/v1/sync-products: the TrueTracked dashboard's "Sync Now"
	 * (Settings > Cost settings > Products) asks the site to send its whole catalog again.
	 * Only TrueTracked can call it: the request is signed with the site secret, exactly like
	 * the plugin's own calls (X-TT-Timestamp, X-TT-Signature = HMAC of "{timestamp}.{body}").
	 *
	 * @return void
	 */
	public static function register_rest() {
		register_rest_route(
			'truetracked/v1',
			'/sync-products',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rest_sync' ),
				'permission_callback' => array( __CLASS__, 'rest_signed' ),
			)
		);
	}

	/**
	 * Accept only requests signed with this site's secret, at most 5 minutes old.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool
	 */
	public static function rest_signed( $request ) {
		$secret    = TrueTracked_Settings::secret();
		$timestamp = (string) $request->get_header( 'x_tt_timestamp' );
		$signature = (string) $request->get_header( 'x_tt_signature' );
		if ( '' === $secret || ! ctype_digit( $timestamp ) || abs( time() - (int) $timestamp ) > 300 ) {
			return false;
		}
		$expected = hash_hmac( 'sha256', $timestamp . '.' . $request->get_body(), $secret );
		return hash_equals( $expected, $signature );
	}

	/**
	 * Queue the full catalog push.
	 *
	 * @return WP_REST_Response
	 */
	public static function rest_sync() {
		self::start_full_sync();
		return new WP_REST_Response( array( 'queued' => true ), 202 );
	}

	/**
	 * Plain text for names coming from WordPress (no tags, entities decoded).
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function clean( $text ) {
		return trim( html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES, 'UTF-8' ) );
	}

	/**
	 * Term names of a product, comma separated.
	 *
	 * @param int    $product_id Product id.
	 * @param string $taxonomy   Taxonomy.
	 * @return string
	 */
	private static function term_names( $product_id, $taxonomy ) {
		if ( ! taxonomy_exists( $taxonomy ) ) {
			return '';
		}
		$terms = get_the_terms( $product_id, $taxonomy );
		if ( ! is_array( $terms ) ) {
			return '';
		}
		return implode( ', ', array_map( array( __CLASS__, 'clean' ), wp_list_pluck( $terms, 'name' ) ) );
	}

	/**
	 * First category name (the "product type" the reports group by).
	 *
	 * @param int $product_id Product id.
	 * @return string
	 */
	public static function first_category( $product_id ) {
		$names = self::term_names( $product_id, 'product_cat' );
		$parts = explode( ',', $names );
		return trim( $parts[0] );
	}

	/**
	 * Brand from WooCommerce's own brands taxonomy (9.6+), if present.
	 *
	 * @param int $product_id Product id.
	 * @return string
	 */
	public static function brand( $product_id ) {
		$names = self::term_names( $product_id, 'product_brand' );
		$parts = explode( ',', $names );
		return trim( $parts[0] );
	}

	/**
	 * The item for product_viewed on a product page. Variable products report the default
	 * variation, else the first visible one.
	 *
	 * @param WC_Product $product Product.
	 * @return array
	 */
	public static function view_item( $product ) {
		$variant = $product;
		if ( $product->is_type( 'variable' ) ) {
			$default = array();
			foreach ( (array) $product->get_default_attributes() as $name => $value ) {
				$default[ 'attribute_' . $name ] = $value;
			}
			$variation_id = 0;
			if ( $default && class_exists( 'WC_Data_Store' ) ) {
				$store        = WC_Data_Store::load( 'product' );
				$variation_id = (int) $store->find_matching_product_variation( $product, $default );
			}
			if ( ! $variation_id ) {
				$children     = $product->get_visible_children();
				$variation_id = $children ? (int) $children[0] : 0;
			}
			$found = $variation_id ? wc_get_product( $variation_id ) : null;
			if ( $found ) {
				$variant = $found;
			}
		}

		$product_id = $product->get_id();
		return array(
			'item_id'       => (string) $product_id,
			'item_variant'  => (string) $variant->get_id(),
			'item_sku'      => (string) $variant->get_sku(),
			'item_name'     => self::clean( $product->get_name() ),
			'item_category' => self::first_category( $product_id ),
			'item_brand'    => self::brand( $product_id ),
			'price'         => (float) wc_get_price_to_display( $variant ),
			'quantity'      => 1,
		);
	}

	/**
	 * Cost of one unit: WooCommerce's own Cost of Goods (when the feature is on), else the
	 * common cost plugins' meta. Null when the store has no cost for it.
	 *
	 * @param WC_Product $item Product or variation.
	 * @return float|null
	 */
	public static function unit_cost( $item ) {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' )
			&& \Automattic\WooCommerce\Utilities\FeaturesUtil::feature_is_enabled( 'cost_of_goods_sold' )
			&& method_exists( $item, 'get_cogs_total_value' ) ) {
			$value = (float) $item->get_cogs_total_value();
			if ( $value > 0 ) {
				return $value;
			}
		}
		// SkyVerge "Cost of Goods", WPFactory "Cost of Goods for WooCommerce".
		foreach ( array( '_wc_cog_cost', '_alg_wc_cog_cost' ) as $key ) {
			$meta = $item->get_meta( $key, true );
			if ( '' !== $meta && is_numeric( $meta ) ) {
				return (float) $meta;
			}
		}
		return null;
	}

	/**
	 * One catalog row.
	 *
	 * @param WC_Product      $product   Parent (or simple) product.
	 * @param WC_Product|null $variation Variation, or null for a simple product.
	 * @return array
	 */
	private static function row( $product, $variation = null ) {
		$item       = $variation ? $variation : $product;
		$product_id = $product->get_id();
		$image_id   = $item->get_image_id() ? $item->get_image_id() : $product->get_image_id();
		$image_url  = $image_id ? wp_get_attachment_image_url( $image_id, 'woocommerce_single' ) : '';
		$created    = $product->get_date_created();
		$cost       = self::unit_cost( $item );

		return array(
			'product_id'         => (string) $product_id,
			'variant_id'         => (string) $item->get_id(),
			'sku'                => (string) $item->get_sku(),
			'product_title'      => self::clean( $product->get_name() ),
			'variant_title'      => $variation ? self::clean( wc_get_formatted_variation( $variation, true, false, false ) ) : '',
			'product_type'       => self::first_category( $product_id ),
			'vendor'             => self::brand( $product_id ),
			'collections'        => self::term_names( $product_id, 'product_cat' ),
			'tags'               => self::term_names( $product_id, 'product_tag' ),
			'price'              => (float) $item->get_price(),
			'compare_at_price'   => $item->is_on_sale() ? (float) $item->get_regular_price() : 0.0,
			'cost'               => $cost,
			'weight'             => (float) $item->get_weight(),
			'weight_unit'        => (string) get_option( 'woocommerce_weight_unit', 'kg' ),
			'requires_shipping'  => ! $item->is_virtual(),
			'inventory_quantity' => (int) $item->get_stock_quantity(),
			'status'             => (string) $product->get_status(),
			'image_url'          => $image_url ? (string) $image_url : '',
			'product_url'        => (string) get_permalink( $product_id ),
			'created_at'         => $created ? $created->date( 'c' ) : '',
		);
	}

	/**
	 * All rows for one product (one per variation for variable products).
	 *
	 * @param WC_Product $product Product.
	 * @return array[]
	 */
	public static function rows_for( $product ) {
		if ( $product->is_type( 'grouped' ) ) {
			return array(); // A grouped product is a container; its children are pushed on their own.
		}
		if ( $product->is_type( 'variable' ) ) {
			$rows = array();
			foreach ( $product->get_children() as $child_id ) {
				$variation = wc_get_product( $child_id );
				if ( $variation ) {
					$rows[] = self::row( $product, $variation );
				}
			}
			return $rows;
		}
		return array( self::row( $product ) );
	}

	/**
	 * Push rows in chunks the app accepts.
	 *
	 * @param array[] $rows Rows.
	 * @return string '' on success, else the error.
	 */
	private static function push( array $rows ) {
		foreach ( array_chunk( $rows, self::MAX_ROWS ) as $chunk ) {
			$result = TrueTracked_Api::signed_post( TrueTracked_Api::app_endpoint( 'products' ), array( 'rows' => $chunk ), 30 );
			if ( '' !== $result['error'] ) {
				return $result['error'];
			}
		}
		return '';
	}

	/**
	 * Right after Connect: page 1 of the full catalog.
	 *
	 * @return void
	 */
	public static function start_full_sync() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK_PAGE, array(), TrueTracked_Plugin::AS_GROUP );
		}
		TrueTracked_Settings::update( array( 'products_error' => '' ) );
		as_enqueue_async_action( self::HOOK_PAGE, array( 1, 0 ), TrueTracked_Plugin::AS_GROUP );
	}

	/**
	 * One page of the full catalog, then queue the next.
	 *
	 * @param int $page    Page number, from 1.
	 * @param int $attempt Retry count for this page.
	 * @return void
	 */
	public static function sync_page( $page, $attempt = 0 ) {
		if ( ! TrueTracked_Settings::is_connected() ) {
			return;
		}
		$page     = max( 1, (int) $page );
		$products = wc_get_products(
			array(
				'limit'   => self::PAGE_SIZE,
				'page'    => $page,
				'status'  => array( 'publish', 'private', 'draft', 'pending' ),
				'orderby' => 'ID',
				'order'   => 'ASC',
			)
		);

		$rows = array();
		foreach ( $products as $product ) {
			$rows = array_merge( $rows, self::rows_for( $product ) );
		}

		if ( $rows ) {
			$error = self::push( $rows );
			if ( '' !== $error ) {
				if ( $attempt < 3 ) {
					as_schedule_single_action( time() + 60 * ( $attempt + 1 ), self::HOOK_PAGE, array( $page, $attempt + 1 ), TrueTracked_Plugin::AS_GROUP );
				} else {
					TrueTracked_Settings::update( array( 'products_error' => $error ) );
					TrueTracked_Orders::log( 'error', sprintf( 'Product sync stopped at page %d: %s', $page, $error ) );
				}
				return;
			}
		}

		if ( count( $products ) === self::PAGE_SIZE ) {
			as_enqueue_async_action( self::HOOK_PAGE, array( $page + 1, 0 ), TrueTracked_Plugin::AS_GROUP );
		} else {
			TrueTracked_Settings::update(
				array(
					'products_synced_at' => time(),
					'products_error'     => '',
				)
			);
		}
	}

	/**
	 * A product changed: push it a minute later (once, however many saves happen).
	 *
	 * @param int $product_id Product id.
	 * @return void
	 */
	public static function queue_product( $product_id ) {
		$product_id = (int) $product_id;
		if ( ! $product_id || ! TrueTracked_Settings::is_connected() ) {
			return;
		}
		if ( false === as_has_scheduled_action( self::HOOK_PRODUCT, array( $product_id ), TrueTracked_Plugin::AS_GROUP ) ) {
			as_schedule_single_action( time() + self::SAVE_DELAY, self::HOOK_PRODUCT, array( $product_id ), TrueTracked_Plugin::AS_GROUP );
		}
	}

	/**
	 * A variation changed: push its parent.
	 *
	 * @param int $variation_id Variation id.
	 * @return void
	 */
	public static function queue_variation( $variation_id ) {
		$parent = wp_get_post_parent_id( (int) $variation_id );
		if ( $parent ) {
			self::queue_product( $parent );
		}
	}

	/**
	 * Trash / restore of a product post.
	 *
	 * @param int $post_id Post id.
	 * @return void
	 */
	public static function queue_post( $post_id ) {
		if ( 'product' === get_post_type( $post_id ) ) {
			self::queue_product( $post_id );
		}
	}

	/**
	 * Push one product (all its variations).
	 *
	 * @param int $product_id Product id.
	 * @return void
	 */
	public static function sync_product( $product_id ) {
		if ( ! TrueTracked_Settings::is_connected() ) {
			return;
		}
		$product = wc_get_product( (int) $product_id );
		if ( ! $product || $product->is_type( 'variation' ) ) {
			return;
		}
		$rows = self::rows_for( $product );
		if ( $rows ) {
			$error = self::push( $rows );
			if ( '' !== $error ) {
				TrueTracked_Orders::log( 'warning', sprintf( 'Product %d not sent: %s', $product_id, $error ) );
			}
		}
	}
}
