<?php

namespace ModaInteract\WooCommerce\Checkout;

defined( 'ABSPATH' ) || exit;

/** Contact prefill is bound to the original checkout, Woo session and shopper. */
final class CheckoutResumeContact {
	public const SESSION_FIELD = 'moda_interact_checkout_resume_contact_v1';
	private const BILLING_FIELDS = array( 'email' => 'billing_email', 'phone' => 'billing_phone' );

	public static function remember( object $session, mixed $customer, string $checkout_key, array $contact ): void {
		$binding = self::binding( $session, $customer );
		if ( null === $binding ) return;
		$contact = self::validatedContact( $contact );
		$session->set( self::SESSION_FIELD, $contact ? $binding + array(
			'checkoutKey' => $checkout_key,
			'contact' => $contact,
		) : null );
	}

	/** Pass the key observed before binding the recovery to the browser. */
	public static function missingFields( object $session, mixed $customer, mixed $existing_key, string $restored_key ): array {
		if ( ! CheckoutKey::valid( $existing_key ) || $existing_key !== $restored_key ) return array();
		$binding = self::binding( $session, $customer );
		if ( null === $binding ) return array();
		$saved = $session->get( self::SESSION_FIELD );
		// Records written before the account binding was added belong to guests.
		if ( ! is_array( $saved ) || ( $saved['sessionId'] ?? null ) !== $binding['sessionId'] ||
			( $saved['userId'] ?? 0 ) !== $binding['userId'] ||
			( $saved['checkoutKey'] ?? null ) !== $restored_key || ! is_array( $saved['contact'] ?? null ) ) return array();
		$missing = array();
		foreach ( self::validatedContact( $saved['contact'] ) as $key => $value ) {
			$getter = 'get_' . self::BILLING_FIELDS[ $key ];
			if ( is_callable( array( $customer, $getter ) ) && '' === $customer->$getter() ) $missing[ $key ] = $value;
		}
		return $missing;
	}

	public static function apply( mixed $customer, array $contact ): void {
		if ( ! $contact || null === self::shopperId( $customer ) || ! is_callable( array( $customer, 'save' ) ) ) return;
		$changed = false;
		foreach ( self::validatedContact( $contact ) as $key => $value ) {
			$getter = 'get_' . self::BILLING_FIELDS[ $key ];
			$setter = 'set_' . self::BILLING_FIELDS[ $key ];
			if ( is_callable( array( $customer, $getter ) ) && is_callable( array( $customer, $setter ) ) && '' === $customer->$getter() ) {
				$customer->$setter( $value );
				$changed = true;
			}
		}
		if ( $changed ) $customer->save();
	}

	private static function shopperId( mixed $customer ): ?int {
		if ( ! is_object( $customer ) || ! is_callable( array( $customer, 'get_id' ) ) ) return null;
		$user_id = function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0;
		return $user_id === $customer->get_id() ? $user_id : null;
	}

	private static function binding( object $session, mixed $customer ): ?array {
		$user_id = self::shopperId( $customer );
		if ( null === $user_id || ! is_callable( array( $session, 'get_customer_id' ) ) ) return null;
		$id = $session->get_customer_id();
		if ( ! is_string( $id ) && ! is_int( $id ) ) return null;
		$session_id = (string) $id;
		return '' !== $session_id ? array( 'sessionId' => $session_id, 'userId' => $user_id ) : null;
	}

	private static function validatedContact( array $contact ): array {
		$valid = array();
		$email = $contact['email'] ?? null;
		if ( is_string( $email ) && strlen( $email ) <= 254 && filter_var( $email, FILTER_VALIDATE_EMAIL ) ) $valid['email'] = $email;
		$phone = $contact['phone'] ?? null;
		if ( is_string( $phone ) && 1 === preg_match( '/^\+?[0-9 ()-]{5,32}$/D', $phone ) &&
			strlen( preg_replace( '/[^0-9]/', '', $phone ) ) >= 5 ) $valid['phone'] = $phone;
		return $valid;
	}
}
