<?php

namespace ModaInteract\WooCommerce\Checkout;

use Automattic\WooCommerce\Utilities\OrderUtil;

defined( 'ABSPATH' ) || exit;

/** A cart/session identity, not a WordPress user or Woo customer identifier. */
final class CheckoutKey {
	public const SESSION_FIELD = 'moda_interact_checkout_key';
	public const ORDER_META = '_moda_checkout_key';
	/** A key minted solely for consent is not evidence that recovery checkout activity started. */
	public const CONSENT_ONLY_SESSION_FIELD = 'moda_interact_consent_only_checkout_key';

	/** Read an existing checkout identity without creating a session value. */
	public static function existing(): ?string {
		$woo = function_exists( 'WC' ) ? WC() : null;
		$session = $woo->session ?? null;
		if ( ! $session || ! method_exists( $session, 'get' ) ) return null;
		$key = $session->get( self::SESSION_FIELD );
		return self::valid( $key ) ? $key : null;
	}

	/** Write path only. A consent-created key cannot independently start recovery. */
	public static function current( bool $consent_only = false ): ?string {
		$key = self::existing();
		if ( null !== $key ) return $key;
		$session = WC()->session ?? null;
		if ( ! $session ) return null;
		$key = 'woo-' . bin2hex( random_bytes( 16 ) );
		$session->set( self::SESSION_FIELD, $key );
		if ( $consent_only ) $session->set( self::CONSENT_ONLY_SESSION_FIELD, $key );
		return $key;
	}

	/** Cart totals, cart reads and consent callbacks cannot promote a consent-only key. */
	public static function isConsentOnly(): bool {
		$key = self::existing();
		$session = function_exists( 'WC' ) ? ( WC()->session ?? null ) : null;
		return null !== $key && $session && $session->get( self::CONSENT_ONLY_SESSION_FIELD ) === $key;
	}

	/** Only a successfully queued, explicit checkout observation promotes this key. */
	public static function checkoutObserved(): void {
		$session = function_exists( 'WC' ) ? ( WC()->session ?? null ) : null;
		if ( $session ) $session->set( self::CONSENT_ONLY_SESSION_FIELD, null );
	}

	public static function attachToOrder( mixed $order ): void {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) || ! method_exists( $order, 'update_meta_data' ) ) return;
		// HPOS-compatible: the order object owns persistence; never call post-meta APIs.
		if ( self::valid( $order->get_meta( self::ORDER_META, true ) ) ) return;
		$key = self::current();
		if ( null !== $key ) $order->update_meta_data( self::ORDER_META, $key );
	}

	/** A Woo order draft does not end the checkout. Any placed order does. */
	public static function hasPlacedOrder( string $checkout_key ): bool {
		$statuses = array_values( array_diff( array_keys( wc_get_order_statuses() ), array( 'wc-checkout-draft' ) ) );
		$args = array( 'type' => 'shop_order', 'status' => $statuses, 'limit' => 1, 'return' => 'ids' );
		$match = array( 'key' => self::ORDER_META, 'value' => $checkout_key );
		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			return array() !== wc_get_orders( $args + array( 'meta_query' => array( $match ) ) );
		}
		// The legacy Woo datastore maps custom order query arguments into WP_Query.
		$add_match = static function ( array $query, array $vars ) use ( $match, $checkout_key ): array {
			if ( ( $vars['moda_interact_restore_checkout_key'] ?? null ) === $checkout_key ) $query['meta_query'][] = $match;
			return $query;
		};
		add_filter( 'woocommerce_order_data_store_cpt_get_orders_query', $add_match, 10, 2 );
		try {
			return array() !== wc_get_orders( $args + array( 'moda_interact_restore_checkout_key' => $checkout_key ) );
		} finally {
			remove_filter( 'woocommerce_order_data_store_cpt_get_orders_query', $add_match, 10 );
		}
	}

	public static function valid( mixed $key ): bool {
		return is_string( $key ) && strlen( $key ) <= 128 && 1 === preg_match( '/^[A-Za-z0-9][A-Za-z0-9._:~-]*$/D', $key );
	}
}
