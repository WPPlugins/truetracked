/**
 * TrueTracked: WooCommerce cart events.
 *
 * product_added_to_cart / product_removed_from_cart come from a cart DIFF: whenever
 * WooCommerce's `woocommerce_cart_hash` cookie differs from the last cart we saw, read
 * the cart once (?wc-ajax=truetracked_cart) and compare quantities per variant. This
 * covers every way a cart changes (classic AJAX buttons, Cart / Checkout blocks, mini
 * cart, page-reload adds, ?add-to-cart= links) without per-theme hooks.
 *
 * The last cart is kept in localStorage, so all tabs share it. With no saved copy and a
 * non-empty cart (first visit with this script, cleared storage), the cart becomes the
 * baseline without events, since we cannot know what changed.
 *
 * cart_viewed fires on the cart page, checkout_started on the checkout page (once per
 * cart, so a reload does not repeat it).
 *
 * A cart that becomes empty because an order was placed is NOT a removal: on the thank-you
 * page, or within 3 hours of checkout_started, an emptied cart just resets the baseline.
 *
 * Config: window.__ttWc = { cartUrl, currency, isCart, isCheckout, isOrderReceived }
 */
( function () {
	'use strict';

	var cfg = window.__ttWc;
	if ( ! cfg || ! cfg.cartUrl ) return;

	var STORE_KEY = 'tt_wc_cart';
	var CHECKOUT_KEY = 'tt_wc_checkout_started';
	var ORDER_WINDOW_MS = 3 * 60 * 60 * 1000;
	var checkTimer = null;
	var inFlight = false;

	function cookie( name ) {
		var m = document.cookie.match( new RegExp( '(?:^|; )' + name + '=([^;]*)' ) );
		return m ? decodeURIComponent( m[ 1 ] ) : '';
	}

	function load( key ) {
		try {
			return JSON.parse( localStorage.getItem( key ) || 'null' );
		} catch ( e ) {
			return null;
		}
	}

	function save( key, value ) {
		try {
			localStorage.setItem( key, JSON.stringify( value ) );
		} catch ( e ) {}
	}

	function ref() {
		return ( window.__tt && window.__tt.ref ) || '';
	}

	function track( name, props ) {
		if ( typeof window.truetracked !== 'function' ) return;
		props.external_id = ref();
		props.currency = props.currency || cfg.currency;
		window.truetracked( 'track', name, props );
	}

	function byVariant( items ) {
		var map = {};
		for ( var i = 0; i < ( items || [] ).length; i++ ) {
			var it = items[ i ];
			var key = it.item_variant || it.item_id;
			if ( map[ key ] ) {
				map[ key ].quantity += it.quantity;
			} else {
				map[ key ] = {
					item_id: it.item_id,
					item_variant: it.item_variant,
					item_sku: it.item_sku,
					item_name: it.item_name,
					item_category: it.item_category,
					item_brand: it.item_brand,
					price: it.price,
					quantity: it.quantity
				};
			}
		}
		return map;
	}

	function withQuantity( item, quantity ) {
		var copy = {};
		for ( var k in item ) copy[ k ] = item[ k ];
		copy.quantity = quantity;
		return copy;
	}

	/** Emit add / remove events for the difference between two carts. */
	function diff( before, after ) {
		var prev = byVariant( before.items );
		var next = byVariant( after.items );
		var added = [];
		var removed = [];
		var key;
		for ( key in next ) {
			var was = prev[ key ] ? prev[ key ].quantity : 0;
			if ( next[ key ].quantity > was ) added.push( withQuantity( next[ key ], next[ key ].quantity - was ) );
		}
		for ( key in prev ) {
			var now = next[ key ] ? next[ key ].quantity : 0;
			if ( now < prev[ key ].quantity ) removed.push( withQuantity( prev[ key ], prev[ key ].quantity - now ) );
		}
		// One event per product, like a click on one button.
		added.forEach( function ( it ) {
			track( 'product_added_to_cart', {
				items: [ it ],
				value: it.price * it.quantity,
				cart_quantity: count( after.items ),
				cart_total: after.value
			} );
		} );
		removed.forEach( function ( it ) {
			track( 'product_removed_from_cart', {
				items: [ it ],
				value: it.price * it.quantity,
				cart_quantity: count( after.items ),
				cart_total: after.value
			} );
		} );
	}

	function count( items ) {
		var n = 0;
		for ( var i = 0; i < ( items || [] ).length; i++ ) n += items[ i ].quantity;
		return n;
	}

	/** The cart was emptied by placing an order, not by the shopper removing items. */
	function emptiedByOrder( after ) {
		if ( ( after.items || [] ).length ) return false;
		if ( cfg.isOrderReceived ) return true;
		var last = load( CHECKOUT_KEY );
		return !! ( last && Date.now() - last.at < ORDER_WINDOW_MS );
	}

	function fetchCart() {
		return fetch( cfg.cartUrl, { credentials: 'same-origin', cache: 'no-store' } ).then( function ( r ) {
			if ( ! r.ok ) throw new Error( 'cart ' + r.status );
			return r.json();
		} );
	}

	/**
	 * Compare the cookie with the saved cart; read the cart only when they differ (or
	 * when the page needs the items anyway).
	 */
	function check( needItems ) {
		if ( inFlight ) return Promise.resolve( null );
		var saved = load( STORE_KEY );
		var hash = cookie( 'woocommerce_cart_hash' );

		if ( ! needItems && saved && saved.hash === hash ) return Promise.resolve( saved );
		if ( ! needItems && ! saved && ! hash ) {
			save( STORE_KEY, { hash: '', items: [], value: 0 } );
			return Promise.resolve( null );
		}

		inFlight = true;
		return fetchCart()
			.then( function ( cart ) {
				var current = { hash: cart.hash || hash, items: cart.items || [], value: cart.value || 0 };
				if ( saved && emptiedByOrder( current ) ) {
					// Next checkout of this browser starts a fresh checkout_started.
					try {
						localStorage.removeItem( CHECKOUT_KEY );
					} catch ( e ) {}
				} else if ( saved ) {
					diff( saved, current );
				}
				save( STORE_KEY, current );
				return current;
			} )
			.catch( function () {
				return null;
			} )
			.then( function ( result ) {
				inFlight = false;
				return result;
			} );
	}

	/**
	 * Re-check shortly after anything that may have changed the cart. `force` reads the
	 * cart even if the cookie looks unchanged: a Store API (blocks) request can change the
	 * cart before WooCommerce rewrites the cookie.
	 */
	var forceNext = false;
	function scheduleCheck( delay, force ) {
		forceNext = forceNext || !! force;
		clearTimeout( checkTimer );
		checkTimer = setTimeout( function () {
			var f = forceNext;
			forceNext = false;
			check( f );
		}, delay || 400 );
	}

	function isCartRequest( url ) {
		url = String( url || '' );
		if ( url.indexOf( 'truetracked_cart' ) !== -1 || url.indexOf( 'get_refreshed_fragments' ) !== -1 ) return false;
		// Store API cart writes; classic add / remove / update endpoints.
		return /wc\/store\/v1\/(cart|batch)/.test( url ) || /wc-ajax=(add_to_cart|remove_from_cart)/.test( url ) || url.indexOf( 'add-to-cart' ) !== -1;
	}

	// Watch WooCommerce's own requests (classic wc-ajax and the Store API used by blocks).
	if ( window.fetch ) {
		var origFetch = window.fetch;
		window.fetch = function ( input ) {
			var url = typeof input === 'string' ? input : ( input && input.url ) || '';
			var p = origFetch.apply( this, arguments );
			if ( isCartRequest( url ) ) {
				p.then( function () {
					scheduleCheck( 300, true );
				}, function () {} );
			}
			return p;
		};
	}
	if ( window.XMLHttpRequest ) {
		var origOpen = XMLHttpRequest.prototype.open;
		XMLHttpRequest.prototype.open = function ( method, url ) {
			if ( isCartRequest( url ) ) {
				this.addEventListener( 'loadend', function () {
					scheduleCheck( 300, true );
				} );
			}
			return origOpen.apply( this, arguments );
		};
	}
	// Classic theme events (jQuery), when present.
	if ( window.jQuery ) {
		window.jQuery( document.body ).on( 'added_to_cart removed_from_cart updated_cart_totals', function () {
			scheduleCheck( 200, true );
		} );
		window.jQuery( document.body ).on( 'wc_fragments_refreshed', function () {
			scheduleCheck( 200 );
		} );
	}
	// A tab coming back may show a cart changed elsewhere.
	document.addEventListener( 'visibilitychange', function () {
		if ( document.visibilityState === 'visible' ) scheduleCheck( 200 );
	} );

	function onPageLoad() {
		if ( cfg.isCart || cfg.isCheckout ) {
			check( true ).then( function ( cart ) {
				if ( ! cart ) return;
				if ( cfg.isCart ) {
					track( 'cart_viewed', {
						items: cart.items,
						value: cart.value,
						cart_quantity: count( cart.items ),
						cart_total: cart.value
					} );
				}
				if ( cfg.isCheckout && cart.items.length ) {
					var last = load( CHECKOUT_KEY );
					if ( ! last || last.hash !== cart.hash || Date.now() - last.at > 30 * 60 * 1000 ) {
						save( CHECKOUT_KEY, { hash: cart.hash, at: Date.now() } );
						track( 'checkout_started', {
							items: cart.items,
							value: cart.value,
							cart_quantity: count( cart.items ),
							cart_total: cart.value
						} );
					}
				}
			} );
		} else {
			check( false );
		}
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', onPageLoad );
	} else {
		onPageLoad();
	}
}() );
