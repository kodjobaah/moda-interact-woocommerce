<?php

namespace ModaInteract\WooCommerce\Checkout;

defined( 'ABSPATH' ) || exit;

/** Consent controls and the independent, historical recovery opt-in record. */
final class CheckoutConsentPresentation {
	private const CHOICE_SCOPE_SESSION_FIELD = 'moda_interact_consent_choice_scope';
	private $eligible;
	private ?bool $eligibilityForRequest = null;

	public function __construct( ?callable $eligible = null ) {
		$this->eligible = $eligible ?? static fn(): bool => ( new CheckoutConsentEligibility() )->eligibleForPresentation();
	}

	private function isCheckoutEnabled(): bool {
		if ( ( function_exists( 'is_admin' ) && is_admin() ) ||
			! function_exists( 'is_checkout' ) || ! is_checkout() ||
			( function_exists( 'is_order_received_page' ) && is_order_received_page() ) ||
			( function_exists( 'is_checkout_pay_page' ) && is_checkout_pay_page() ) ) return false;
		if ( null === $this->eligibilityForRequest ) {
			// Local installation-only check; do not await the hosted API on a page load.
			// Fail closed on unexpected local errors without breaking checkout.
			try {
				$this->eligibilityForRequest = (bool) ( $this->eligible )();
			} catch ( \Throwable $error ) {
				CheckoutConsentDiagnostics::warn( 'consent_presentation_eligibility_failed', $error );
				$this->eligibilityForRequest = false;
			}
		}
		return $this->eligibilityForRequest;
	}

	public function register(): void {
		// WooCommerce itself renders the native Additional Checkout Field.
		// No parsed-block injection, custom checkout block or second React root.
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ), 15 );
		add_action( 'woocommerce_before_checkout_form', array( $this, 'renderClassicOptInRecord' ), 8, 0 );
		add_filter( 'render_block_woocommerce/checkout', array( $this, 'prependBlocksOptInRecord' ) );
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'endChoiceScope' ), 20, 0 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'endChoiceScope' ), 20, 0 );
	}

	public function renderClassicOptInRecord(): void {
		if ( function_exists( 'has_block' ) && has_block( 'woocommerce/checkout' ) ) return;
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The record contains fixed markup and escaped translated text.
		echo $this->optInRecord();
	}

	public function prependBlocksOptInRecord( string $content ): string {
		return $this->optInRecord() . $content;
	}

	private function optInRecord(): string {
		if ( ! $this->isCheckoutEnabled() || ! CheckoutResumeController::hasRecordedRecoveryOptIn() ) return '';
		return '<p><span aria-hidden="true">☑</span> ' .
			esc_html__( 'WhatsApp opt-in was recorded when the recovery message was sent.', 'modainteract' ) . '</p>';
	}

	public function enqueue(): void {
		if ( ! $this->isCheckoutEnabled() ) return;
		$blocks = function_exists( 'has_block' ) && has_block( 'woocommerce/checkout' );
		// Classic uses Woo-native AJAX so its existing, cookie-bound WC session
		// is present. No standalone REST-session bootstrapping is necessary.
		$scope = null;
		try {
			$scope = $this->choiceScope();
		} catch ( \Throwable $error ) {
			CheckoutConsentDiagnostics::warn( 'consent_choice_scope_unavailable', $error );
		}
		$config = array_merge( $this->labels(), array(
			'statusEndpoint' => class_exists( '\WC_AJAX' ) ? \WC_AJAX::get_endpoint( 'moda_interact_checkout_consent_status' ) : '',
			'withdrawEndpoint' => class_exists( '\WC_AJAX' ) ? \WC_AJAX::get_endpoint( 'moda_interact_checkout_consent_withdraw' ) : '',
			'nonce' => function_exists( 'wp_create_nonce' ) ? wp_create_nonce( 'wp_rest' ) : '',
			'storeNonce' => function_exists( 'wp_create_nonce' ) ? wp_create_nonce( 'wc_store_api' ) : '',
			'optIn' => CheckoutConsentCheckbox::disclosure()['text'],
			'choiceScope' => $scope,
			'checkoutChoiceVersion' => $blocks ? 'woo.checkout-consent.v1' : null,
		) );
		$handle = $blocks ? 'moda-woo-consent-blocks-status' : 'moda-woo-consent-classic';
		$choice_handle = 'moda-woo-consent-choice';
		wp_enqueue_script( $choice_handle,
			plugins_url( 'assets/js/checkout-consent-choice.js', MODA_INTERACT_MAIN_PLUGIN_FILE ),
			array(), '1.0.1', true );
		wp_enqueue_script( $handle,
			plugins_url( $blocks ? 'assets/js/checkout-consent-blocks-status.js' : 'assets/js/checkout-consent-classic.js', MODA_INTERACT_MAIN_PLUGIN_FILE ),
			$blocks ? array( $choice_handle, 'wp-data', 'wc-blocks-checkout' ) : array( $choice_handle, 'jquery' ),
			$blocks ? '1.0.13' : '1.0.4', true );
		if ( function_exists( 'wp_add_inline_script' ) ) {
			wp_add_inline_script( $handle,
				'window.modaWooCheckoutConsentConfig = ' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ';', 'before' );
		}
	}

	/** A presentation scope is stable through cart edits and carries no grant authority. */
	private function choiceScope(): ?string {
		$session = self::session();
		$owner = self::choiceOwner( $session );
		if ( null === $owner ) return null;
		$checkout_key = CheckoutKey::existing();
		$saved = $session->get( self::CHOICE_SCOPE_SESSION_FIELD );
		$scope = $saved['scope'] ?? null;
		if ( ! self::matchesChoiceScope( $scope, $saved, $owner, $checkout_key ) ) {
			$scope = bin2hex( random_bytes( 16 ) );
		}
		$current = array( 'owner' => $owner, 'checkoutKey' => $checkout_key, 'scope' => $scope );
		if ( $saved !== $current ) $session->set( self::CHOICE_SCOPE_SESSION_FIELD, $current );
		return $scope;
	}

	public function endChoiceScope(): void {
		self::session()?->set( self::CHOICE_SCOPE_SESSION_FIELD, null );
	}

	/** Fence writes from a page left open after the checkout or shopper changed. */
	public static function acceptsChoiceScope( mixed $scope ): bool {
		$session = self::session();
		$owner = self::choiceOwner( $session );
		return null !== $owner && self::matchesChoiceScope( $scope,
			$session->get( self::CHOICE_SCOPE_SESSION_FIELD ), $owner, CheckoutKey::existing() );
	}

	private static function matchesChoiceScope( mixed $scope, mixed $saved, string $owner, ?string $checkout_key ): bool {
		return is_string( $scope ) && 1 === preg_match( '/^[a-f0-9]{32}$/D', $scope ) &&
			( $saved['scope'] ?? null ) === $scope && ( $saved['owner'] ?? null ) === $owner &&
			( null === ( $saved['checkoutKey'] ?? null ) || $saved['checkoutKey'] === $checkout_key );
	}

	private static function choiceOwner( ?object $session ): ?string {
		if ( ! $session || ! method_exists( $session, 'get_customer_id' ) ) return null;
		$customer = (string) $session->get_customer_id();
		return '' === $customer ? null : hash( 'sha256', $customer . '|' . get_current_user_id() );
	}

	private static function session(): ?object {
		$woo = function_exists( 'WC' ) ? WC() : null;
		$session = $woo->session ?? null;
		return is_object( $session ) && method_exists( $session, 'get' ) && method_exists( $session, 'set' )
			? $session : null;
	}

	/** Consent copy always follows the store Site Language, not a staff locale. */
	private function labels(): array {
		$locale = get_option( 'WPLANG', '' );
		$locale = is_string( $locale ) && preg_match( '/^[a-z]{2,3}(?:_[A-Za-z]{2,4})?$/D', $locale )
			? $locale : 'en_US';
		$switched = function_exists( 'switch_to_locale' ) && $locale !== get_locale()
			? switch_to_locale( $locale ) : false;
		try {
			return array(
				'granted' => __( 'WhatsApp permission already granted', 'modainteract' ),
				'recordedUnverified' => __( 'Your WhatsApp opt-in was recorded, but current permission could not be verified.', 'modainteract' ),
				'checkStatus' => __( 'Check status', 'modainteract' ),
				'withdraw' => __( 'Withdraw WhatsApp permission', 'modainteract' ),
				'confirm' => __( 'Withdraw your WhatsApp permission?', 'modainteract' ),
				'waitForPhone' => __( 'Enter a billing phone number to save WhatsApp permission.', 'modainteract' ),
				'changeFailed' => __( 'Could not update WhatsApp permission. Please try again.', 'modainteract' ),
			);
		} finally {
			if ( $switched ) restore_previous_locale();
		}
	}
}
