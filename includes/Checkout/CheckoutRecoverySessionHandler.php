<?php

namespace ModaInteract\WooCommerce\Checkout;

defined( 'ABSPATH' ) || exit;

/** Woo's normal session storage without migrating the recovery cart into an account cart. */
final class CheckoutRecoverySessionHandler extends \WC_Session_Handler {
	public function init() {
		$scope = CheckoutRecoverySession::selection();
		if ( null === $scope ) return;
		$this->_customer_id = $scope['id'];
		$this->_session_expiration = time() + CheckoutRecoverySession::LIFETIME;
		$this->_has_cookie = true;
		$this->_data = $this->get_session_data();
		// The standard init would migrate guest IDs to the logged-in user's row.
		add_action( 'shutdown', array( $this, 'save_data' ), 20 );
		add_action( 'wp_logout', array( $this, 'destroy_session' ) );
		add_filter( 'nonce_user_logged_out', array( $this, 'maybe_update_nonce_user_logged_out' ), 10, 2 );
		add_filter( 'woocommerce_persistent_cart_enabled', '__return_false' );
	}

	public function has_session() {
		return $this->_has_cookie;
	}

	public function set_customer_session_cookie( $set ) {
		// CheckoutRecoverySession activates its own cookie after a successful restore.
	}

	public function forget_session() {
		CheckoutRecoverySession::forget( $this->get_customer_id() );
		$this->_data = array();
		$this->_dirty = false;
		$this->_has_cookie = false;
	}
}
