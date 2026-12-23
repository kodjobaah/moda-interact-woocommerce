<?php

namespace ModaInteract\WooCommerce\Checkout;

defined( 'ABSPATH' ) || exit;

/** Contact prefill is bound to the original checkout, Woo session and shopper. */
final class CheckoutResumeContact {
	public const SESSION_FIELD = 'moda_interact_checkout_resume_contact_v1';
	private const BILLING_FIELDS = array(
		'firstName' => 'billing_first_name',
		'lastName' => 'billing_last_name',
		'email' => 'billing_email',
		'phone' => 'billing_phone',
	);

	public static function remember( object $session, mixed $customer, string $checkout_key, array $contact ): void {
		$binding = self::binding( $session, $customer );
		if ( null === $binding ) return;
		// Some Woo updates contain only part of the billing form.
		$contact = self::validatedContact( $contact ) + self::savedContact( $session, $binding, $checkout_key );
		$session->set( self::SESSION_FIELD, $contact ? $binding + array(
			'checkoutKey' => $checkout_key,
			'contact' => $contact,
		) : null );
		if ( isset( $contact['email'] ) && ! CheckoutResumeController::hasRestoredCheckout() ) {
			self::rememberEmailSession( $session, $checkout_key, $binding );
		}
	}

	/** Pass the key observed before binding the recovery to the browser. */
	public static function missingFields( object $session, mixed $customer, mixed $existing_key, string $restored_key, ?string $recovery_id = null ): array {
		$lookup = array(
			'current_session' => array( 'status' => 'checkout_key_does_not_match' ),
			'original_session' => array( 'status' => 'no_separate_session_lookup' ),
			'billing_fields_available_to_prefill' => array(),
		);
		$binding = self::binding( $session, $customer );
		if ( null === $binding || ! CheckoutKey::valid( $restored_key ) ) {
			$lookup['current_session']['status'] = 'checkout_or_shopper_binding_unavailable';
			CheckoutDiagnosticLogger::recordContactLookup( $recovery_id, $lookup );
			return array();
		}
		$contact = array();
		if ( $existing_key === $restored_key ) {
			$lookup['current_session']['status'] = 'matched_checkout';
			$lookup['original_session']['status'] = 'current_session_matched_checkout';
			$contact = self::savedContact( $session, $binding, $restored_key ) +
				self::nativeContact( $session->get( 'customer' ), $customer, $binding['userId'], $lookup['current_session'] );
			if ( isset( $contact['email'] ) && ! CheckoutResumeController::hasRestoredCheckout() ) {
				self::rememberEmailSession( $session, $restored_key, $binding );
			}
		}
		if ( $session instanceof CheckoutRecoverySessionHandler ) {
			$contact += self::originalSessionContact( $session, $customer, $restored_key, $binding['userId'], $recovery_id, $lookup['original_session'] );
		}
		$missing = array();
		foreach ( $contact as $key => $value ) {
			$getter = 'get_' . self::BILLING_FIELDS[ $key ];
			if ( is_callable( array( $customer, $getter ) ) && '' === $customer->$getter() ) $missing[ $key ] = $value;
		}
		$lookup['billing_fields_available_to_prefill'] = array_values( array_intersect_key( self::BILLING_FIELDS, $missing ) );
		CheckoutDiagnosticLogger::recordContactLookup( $recovery_id, $lookup );
		return $missing;
	}

	private static function originalSessionContact( CheckoutRecoverySessionHandler $session, object $customer, string $checkout_key, int $shopper_id, ?string $recovery_id, array &$lookup ): array {
		try {
			// WooCommerce validates the original cookie's signature. Its expiry
			// and owner still need checking because the recovery cart is active.
			$cookie = $session->get_session_cookie();
			if ( ! is_array( $cookie ) || ! is_string( $cookie[0] ?? null ) ||
				! is_numeric( $cookie[1] ?? null ) ) {
				$lookup['status'] = 'original_cookie_missing_or_invalid';
				return array();
			}
			if ( (int) $cookie[1] <= time() ) {
				$lookup['status'] = 'original_cookie_expired';
				return array();
			}
			$original_id = $cookie[0];
			$owns_session = 0 === $shopper_id ? str_starts_with( $original_id, 't_' ) : (string) $shopper_id === $original_id;
			if ( ! $owns_session ) {
				$lookup['status'] = 'original_cookie_shopper_mismatch';
				return array();
			}
			if ( $original_id === $session->get_customer_id() ) {
				$lookup['status'] = 'original_cookie_points_to_current_session';
				return array();
			}
			$original = $session->get_session( $original_id, null );
			if ( ! is_array( $original ) ) {
				$lookup['status'] = 'original_session_not_found';
				return array();
			}
			if ( $checkout_key !== maybe_unserialize( $original[ CheckoutKey::SESSION_FIELD ] ?? null ) ) {
				$lookup['status'] = 'original_session_checkout_mismatch';
				return array();
			}
			$lookup['status'] = 'matched_checkout';
			$contact = self::nativeContact( maybe_unserialize( $original['customer'] ?? null ), $customer, $shopper_id, $lookup );
			$completed = maybe_unserialize( $original[ CheckoutResumeController::COMPLETED_SESSION_FIELD ] ?? null );
			// The separate native session may already have restored this exact recovery.
			$restored_same_recovery = null !== $recovery_id && ( $completed['recoveryId'] ?? null ) === $recovery_id;
			if ( isset( $contact['email'] ) && ( ( $completed['checkoutKey'] ?? null ) !== $checkout_key || $restored_same_recovery ) ) {
				self::rememberEmailSession( $session, $checkout_key, array( 'sessionId' => $original_id, 'userId' => $shopper_id ) );
			}
			return $contact;
		} catch ( \Throwable $error ) {
			$lookup['status'] = 'original_session_lookup_failed';
			CheckoutDiagnosticLogger::record( 'checkout_restore', 'original_billing_session_unavailable' );
			return array();
		}
	}

	private static function nativeContact( mixed $saved, object $customer, int $shopper_id, array &$lookup ): array {
		$lookup['saved_billing_fields'] = array();
		if ( ! is_array( $saved ) ) {
			$lookup['billing_record_status'] = 'missing';
			return array();
		}
		$contact = array();
		foreach ( self::BILLING_FIELDS as $key => $field ) {
			// WooCommerce stores billing fields without the billing_ prefix.
			$contact[ $key ] = $saved[ substr( $field, 8 ) ] ?? null;
			if ( is_string( $contact[ $key ] ) && '' !== trim( $contact[ $key ] ) ) {
				$lookup['saved_billing_fields'][] = $field;
			}
		}
		if ( ( $saved['id'] ?? null ) !== (string) $shopper_id ||
			! is_callable( array( $customer, 'get_date_modified' ) ) ||
			( $saved['date_modified'] ?? null ) !== (string) $customer->get_date_modified( 'edit' ) ) {
			$lookup['billing_record_status'] = 'shopper_or_profile_version_mismatch';
			return array();
		}
		$lookup['billing_record_status'] = 'matched_shopper';
		return self::validatedContact( $contact );
	}

	private static function savedContact( object $session, array $binding, string $checkout_key ): array {
		return self::readBoundContact( $session->get( self::SESSION_FIELD ), $binding, $checkout_key );
	}

	private static function readBoundContact( mixed $saved, array $binding, string $checkout_key ): array {
		// Records written before the account binding was added belong to guests.
		if ( ! is_array( $saved ) || ( $saved['sessionId'] ?? null ) !== $binding['sessionId'] ||
			( $saved['userId'] ?? 0 ) !== $binding['userId'] ||
			( $saved['checkoutKey'] ?? null ) !== $checkout_key || ! is_array( $saved['contact'] ?? null ) ) return array();
		return self::validatedContact( $saved['contact'] );
	}

	/** Keep a reference to the verified Woo session for as long as its cookie is valid. */
	private static function rememberEmailSession( object $session, string $checkout_key, array $binding ): void {
		if ( ! $session instanceof \WC_Session_Handler || ! CheckoutKey::valid( $checkout_key ) ) return;
		try {
			$cookie = $session->get_session_cookie();
			if ( ! is_array( $cookie ) || ( $cookie[0] ?? null ) !== $binding['sessionId'] || ! is_numeric( $cookie[1] ?? null ) ) return;
			$expires = (int) $cookie[1];
			$ttl = $expires - time();
			if ( $ttl <= 0 ) return;
			$ref = self::emailSessionReference( $checkout_key );
			$previous = get_transient( $ref );
			if ( is_array( $previous ) && ( $previous['expiresAt'] ?? 0 ) > time() &&
				( ( $previous['sessionId'] ?? null ) !== $binding['sessionId'] || $previous['expiresAt'] >= $expires ) ) return;
			set_transient( $ref, $binding + array( 'expiresAt' => $expires ), $ttl );
		} catch ( \Throwable $error ) {
			// A local lookup index is optional for both checkout capture and restore.
		}
	}

	/** Server-side lookup for a checkout key from the authenticated merchant summary. */
	public static function readEmailForCheckout( string $checkout_key ): ?string {
		if ( ! CheckoutKey::valid( $checkout_key ) || ! class_exists( '\WC_Session_Handler' ) ) return null;
		try {
			$binding = get_transient( self::emailSessionReference( $checkout_key ) );
			if ( ! is_array( $binding ) || ! CheckoutKey::valid( $binding['sessionId'] ?? null ) ||
				! is_int( $binding['userId'] ?? null ) || ! is_int( $binding['expiresAt'] ?? null ) || $binding['expiresAt'] <= time() ) return null;
			$guest = 0 === $binding['userId'];
			if ( $guest ? ! str_starts_with( $binding['sessionId'], 't_' ) : (string) $binding['userId'] !== $binding['sessionId'] ) return null;
			$session = ( new \WC_Session_Handler() )->get_session( $binding['sessionId'], null );
			if ( ! is_array( $session ) || maybe_unserialize( $session[ CheckoutKey::SESSION_FIELD ] ?? null ) !== $checkout_key ) return null;
			$saved = self::readBoundContact( maybe_unserialize( $session[ self::SESSION_FIELD ] ?? null ), $binding, $checkout_key );
			if ( isset( $saved['email'] ) ) return $saved['email'];
			$billing = maybe_unserialize( $session['customer'] ?? null );
			if ( ! is_array( $billing ) || ( $billing['id'] ?? null ) !== (string) $binding['userId'] ) return null;
			return self::validatedContact( array( 'email' => $billing['email'] ?? null ) )['email'] ?? null;
		} catch ( \Throwable $error ) {
			return null;
		}
	}

	private static function emailSessionReference( string $checkout_key ): string {
		return 'moda_woo_checkout_email_session_' . hash( 'sha256', $checkout_key );
	}

	public static function needsBillingPhone( mixed $customer ): bool {
		return null !== self::shopperId( $customer ) &&
			is_callable( array( $customer, 'get_billing_phone' ) ) &&
			is_callable( array( $customer, 'set_billing_phone' ) ) &&
			is_callable( array( $customer, 'save' ) ) &&
			'' === $customer->get_billing_phone();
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
		foreach ( array( 'firstName', 'lastName' ) as $key ) {
			$value = $contact[ $key ] ?? null;
			if ( is_string( $value ) && '' !== $value && wp_strip_all_tags( $value ) === trim( $value ) &&
				preg_match( '/^\P{C}{1,100}$/uD', $value ) ) $valid[ $key ] = $value;
		}
		$email = $contact['email'] ?? null;
		if ( is_string( $email ) && strlen( $email ) <= 254 && filter_var( $email, FILTER_VALIDATE_EMAIL ) ) $valid['email'] = $email;
		$phone = $contact['phone'] ?? null;
		if ( is_string( $phone ) && 1 === preg_match( '/^\+?[0-9 ()-]{5,32}$/D', $phone ) &&
			strlen( preg_replace( '/[^0-9]/', '', $phone ) ) >= 5 ) $valid['phone'] = $phone;
		return $valid;
	}
}
