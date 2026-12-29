<?php

namespace ModaInteract\WooCommerce\Checkout;

defined( 'ABSPATH' ) || exit;

/**
 * Checkout-origin server observation. Neither a phone lookup nor a checkbox
 * rendered in a browser is consent. Hooks only run after Woo security checks;
 * this class independently validates their nonce/session and observes a change.
 */
final class CheckoutConsentCapture {
	private const SESSION_FIELD = 'moda_interact_checkout_consent_observation_v2';
	private const PREFILL_FIELD = 'moda_interact_checkout_consent_prefill';
	private const PREFILL_PREFIX = 'moda-prefill-';
	private const MAX_STORE_CHOICE_RECEIPTS = 32;

	private readonly CheckoutConsentProof $proof;
	private readonly CheckoutConsentStatusReader $status;
	/** Request-local, fixed-code diagnostic. Never contains shopper data. */
	private string $lastFailureReason = 'capture_not_invoked';

	public function failureReason(): string {
		return $this->lastFailureReason;
	}

	private function rejected( string $reason ): bool {
		$this->lastFailureReason = $reason;
		return false;
	}

	private function accepted(): bool {
		$this->lastFailureReason = '';
		return true;
	}

	/**
	 * Only an explicit, validated Store API choice carries this request ID.
	 * Remember a bounded history per Moda checkout so transport retries do not
	 * create another grant, including when an old GRANT is replayed after REVOKE.
	 * NEVER evict an ID while the checkout is active: reject new actions at the
	 * cap instead, so a previously seen ID cannot become a new GRANT.
	 * Never store or expose the ID in hosted consent evidence or browser status.
	 */
	private function rememberStoreChoice( array &$state, ?string $request_id, bool $checked ): void {
		if ( null === $request_id ) return;
		$receipts = is_array( $state['storeChoiceReceipts'] ?? null )
			? $state['storeChoiceReceipts'] : array();
		$digest = hash( 'sha256', $request_id );
		unset( $receipts[ $digest ] );
		$receipts[ $digest ] = $checked ? 'GRANT' : 'REVOKE';
		$state['storeChoiceReceipts'] = $receipts;
	}

	/** Only the same acknowledged action in the same state is idempotent. */
	private function replayedStoreChoice( array $state, ?string $request_id, bool $checked ): ?bool {
		if ( null === $request_id ) return null;
		$receipts = $state['storeChoiceReceipts'] ?? null;
		$digest = hash( 'sha256', $request_id );
		if ( ! is_array( $receipts ) || ! isset( $receipts[ $digest ] ) ) return null;
		if ( $receipts[ $digest ] !== ( $checked ? 'GRANT' : 'REVOKE' ) ) {
			return $this->rejected( 'capture_observe_store_choice_id_conflict' );
		}
		if ( is_array( $state['pending'] ?? null ) || (bool) $state['checked'] !== $checked ) {
			return $this->rejected( 'capture_observe_store_choice_stale_replay' );
		}
		return $this->accepted();
	}

	/**
	 * An uncheck may cancel an unacknowledged GRANT without establishing that
	 * the hosted write failed. A replay of that same uncheck must not become a
	 * new REVOKE after another, independently verified GRANT succeeds.
	 */
	private function rememberUnverifiedWithdrawal( array &$state, ?string $request_id ): void {
		if ( null === $request_id ) return;
		$receipts = is_array( $state['storeChoiceReceipts'] ?? null )
			? $state['storeChoiceReceipts'] : array();
		$receipts[ hash( 'sha256', $request_id ) ] = 'UNVERIFIED_REVOKE';
		$state['storeChoiceReceipts'] = $receipts;
	}

	public function __construct(
		private readonly CheckoutConsentPublisher $publisher,
		private readonly ?CheckoutConsentEligibility $eligibility = null,
		?CheckoutConsentProof $proof = null,
		?CheckoutConsentStatusReader $status = null
	) {
		$this->proof = $proof ?? new CheckoutConsentProof();
		$this->status = $status ?? new CheckoutConsentStatusReader();
	}

	public function register(): void {
		$this->publisher->register();
		// Runs before capture's priority 10. Capture remains independent and
		// never infers consent from the checkout activity payload.
		add_action( 'woocommerce_checkout_update_order_review', array( $this, 'classicReview' ), 5, 1 );
		// Native Woo field PUTs, cart updates and order processing cannot create
		// WhatsApp consent. Only explicit cart/extensions choice/withdraw do.
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'endCheckout' ), 20, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'endCheckout' ), 20, 1 );
		add_action( 'wp_logout', array( $this, 'invalidatePendingSession' ) );
		add_action( 'wp_login', array( $this, 'invalidatePendingSession' ) );
	}

	public function classicReview( mixed $posted ): void {
		try {
			$this->classicReviewSafe( $posted );
		} catch ( \Throwable $error ) {
			CheckoutConsentDiagnostics::warn( 'classic_review_failed', $error );
		}
	}

	private function classicReviewSafe( mixed $posted ): void {
		// Woo's update_order_review action fires after check_ajax_referer; reject
		// direct hook calls and forged requests instead of trusting an assertion.
		$nonce = sanitize_text_field( wp_unslash( $_POST['security'] ?? '' ) );
		if ( ! is_string( $nonce ) || ! function_exists( 'wp_verify_nonce' ) ||
			! wp_verify_nonce( $nonce, 'update-order-review' ) ) return;
		if ( ! is_string( $posted ) || strlen( $posted ) > 8192 ) return;
		parse_str( $posted, $fields );
		if ( ! is_array( $fields ) || ! isset( $fields['billing_phone'] ) ||
			! is_string( $fields['billing_phone'] ) ) return;
		$selection = array_key_exists( CheckoutConsentCheckbox::CLASSIC_FIELD, $fields );
		// A routine Woo form refresh only renders the shopper's choice. The
		// separate action marker represents a deliberate checkout choice.
		$grant = $selection && ( $fields['moda_interact_whatsapp_recovery_checked_action'] ?? null ) === '1';
		if ( ! $grant ) {
			// A missing/unselected checkbox, forged legacy uncheck marker or
			// ordinary Woo refresh is never a withdrawal command. Only the
			// separately confirmed checkout-consent/withdraw route may REVOKE.
			if ( ! $selection && $this->awaitingNeutralClassicSelection() ) {
				$this->observe( 'CLASSIC', false, $fields['billing_phone'],
					CheckoutConsentPhone::verifiedCountry( $fields['billing_country'] ?? null ), true );
			}
			return;
		}
		$selection_id = $fields['moda_interact_whatsapp_recovery_selection'] ?? null;
		if ( is_string( $selection_id ) && str_contains( $selection_id, '~' ) ) {
			[ $scope, $selection_id ] = explode( '~', $selection_id, 2 );
			if ( ! CheckoutConsentPresentation::acceptsChoiceScope( $scope ) ) return;
		}
		$this->observe( 'CLASSIC', true, $fields['billing_phone'],
			CheckoutConsentPhone::verifiedCountry( $fields['billing_country'] ?? null ), true,
			selection_id: $selection_id );

	}

	/** A logout/login must not leave a pending consent job attributed to the old identity. */
	public function invalidatePendingSession(): void {
		$session = function_exists( 'WC' ) ? ( WC()->session ?? null ) : null;
		if ( ! $session ) return;
		$state = $session->get( self::SESSION_FIELD );
		if ( is_array( $state ) && is_array( $state['pending'] ?? null ) ) {
			$this->publisher->cancelPending( $state['pending'] );
		}
		$session->set( self::SESSION_FIELD, null );
		$session->set( self::PREFILL_FIELD, null );
		$this->proof->clearSession();
	}

	/** Read only Moda's pending neutral flag. No WC global initialisation. */
	private function awaitingNeutralClassicSelection(): bool {
		$session = function_exists( 'WC' ) ? ( WC()->session ?? null ) : null;
		if ( ! $session ) return false;
		$state = $session->get( self::SESSION_FIELD );
		return is_array( $state ) && ! empty( $state['awaitingNeutralSelection'] );
	}

	private function currentPrincipal(): ?string {
		$session = WC()->session ?? null;
		if ( ! $session || ! method_exists( $session, 'get_customer_id' ) ) return null;
		$id = (string) $session->get_customer_id();
		return '' === $id ? null : hash( 'sha256', $id . '|' .
			( function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0 ) );
	}

	/** Session observation, transition deduplication and monotonic event identity. */
	public function observe( string $mode, bool $checked, mixed $phone, ?string $country,
		bool $verified, bool $explicit_uncheck = false, ?string $store_choice_id = null,
		mixed $selection_id = null, bool $scoped_choice = false ): bool {
		$this->lastFailureReason = 'capture_observe_unclassified';
		if ( ! $verified ) return $this->rejected( 'capture_observe_unverified_context' );
		if ( null !== $selection_id && ( ! $checked || ! is_string( $selection_id ) ||
			! preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/D', $selection_id ) ) ) {
			return $this->rejected( 'capture_observe_selection_invalid' );
		}
		if ( ! $scoped_choice && null !== $selection_id && str_starts_with( $selection_id, self::PREFILL_PREFIX ) ) {
			return $this->rejected( 'capture_checkout_prefill_unverified' );
		}
		if ( ! in_array( $mode, array( 'CLASSIC', 'BLOCKS' ), true ) ) {
			return $this->rejected( 'capture_observe_invalid_mode' );
		}
		$woo = function_exists( 'WC' ) ? WC() : null;
		$session = $woo->session ?? null;
		$cart = $woo->cart ?? null;
		if ( ! $session ) return $this->rejected( 'capture_observe_session_unavailable' );
		if ( ! is_object( $cart ) || ! method_exists( $cart, 'get_cart' ) ) {
			return $this->rejected( 'capture_observe_cart_unavailable' );
		}
		// Consult Woo's cart only once; additional reads could invoke merchant filters.
		$items = $cart->get_cart();
		if ( ! is_array( $items ) ) return $this->rejected( 'capture_observe_cart_invalid' );
		if ( count( $items ) === 0 ) return $this->rejected( 'capture_observe_cart_empty' );
		$key = CheckoutKey::current( true );
		if ( null === $key ) return $this->rejected( 'capture_observe_checkout_key_unavailable' );
		if ( ! is_string( $phone ) ) return $this->rejected( 'capture_observe_phone_missing' );
		$canonical = CheckoutConsentPhone::normalizeBillingPhone( $phone, $country );
		if ( null === $canonical ) return $this->rejected( 'capture_observe_phone_invalid' );
		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$session_id = method_exists( $session, 'get_customer_id' ) ? (string) $session->get_customer_id() : '';
		if ( '' === $session_id ) return $this->rejected( 'capture_observe_session_identity_unavailable' );
		$state = $session->get( self::SESSION_FIELD );
		$prior_identity = is_array( $state ) && isset( $state['principal'] ) && isset( $state['checkoutKey'] );
		$principal = hash( 'sha256', $session_id . '|' . $user_id );
		if ( ! is_array( $state ) || ( $state['checkoutKey'] ?? null ) !== $key ||
			( $state['principal'] ?? null ) !== $principal ) {
			if ( is_array( $state['pending'] ?? null ) ) $this->publisher->cancelPending( $state['pending'] );
			// A changed login/guest session must not inherit another user's checkbox.
			$this->proof->clearSession();
			$requires_neutral = $prior_identity && ( ! $scoped_choice || $state['principal'] !== $principal );
			$state = array( 'checkoutKey' => $key, 'principal' => $principal,
				'canonicalPhone' => $canonical, 'checked' => false,
				'awaitingNeutralSelection' => $requires_neutral,
				'observedAt' => null, 'pending' => null );
			// A checked choice in a replacement checkout must belong to the same
			// shopper and carry the verified scope for the new checkout.
			if ( $checked && $requires_neutral ) {
				$this->rememberStoreChoice( $state, $store_choice_id, true );
				$session->set( self::SESSION_FIELD, $state );
				return $this->rejected( 'capture_observe_context_change_requires_neutral' );
			}
			$session->set( self::SESSION_FIELD, $state );
		}
		$replayed = $this->replayedStoreChoice( $state, $store_choice_id, $checked );
		if ( null !== $replayed ) {
			return $state['canonicalPhone'] === $canonical ? $replayed
				: $this->rejected( 'capture_observe_store_choice_stale_replay' );
		}
		if ( null !== $store_choice_id ) {
			$receipts = $state['storeChoiceReceipts'] ?? array();
			// Keep room for the live choice and a withdrawal. A replay of a
			// rejected check must never become a new grant after the reset.
			if ( $checked && is_array( $receipts ) &&
				count( $receipts ) >= self::MAX_STORE_CHOICE_RECEIPTS - 2 ) {
				return $this->rejected( 'capture_observe_store_choice_history_full' );
			}
		}
		$selection = $state['selection'] ?? null;
		$same_selection = null !== $selection_id &&
			is_array( $selection ) && ( $selection['id'] ?? null ) === $selection_id;
		if ( $checked && $same_selection && ! $state['checked'] ) {
			return $this->rejected( 'capture_observe_selection_withdrawn' );
		}
		$continuing = $checked && $same_selection;
		$phone_changed = $state['canonicalPhone'] !== $canonical;
		if ( $phone_changed && ! $continuing && ! $scoped_choice ) {
			if ( is_array( $state['pending'] ?? null ) ) {
				$this->publisher->cancelPending( $state['pending'] );
				$this->rememberStoreChoice( $state, $state['pendingStoreChoiceId'] ?? null,
					'GRANT' === ( $state['pending']['decision'] ?? null ) );
			}
			// No matching checkout selection can authorise this phone.
			$state['canonicalPhone'] = $canonical;
			$state['checked'] = false;
			$state['awaitingNeutralSelection'] = true;
			$this->proof->clearCurrent();
			$state['pending'] = null;
			unset( $state['pendingStoreChoiceId'] );
			$this->rememberStoreChoice( $state, $store_choice_id, $checked );
			$session->set( self::SESSION_FIELD, $state );
			return $this->rejected( 'capture_observe_phone_change_requires_neutral' );
		}
		if ( ! empty( $state['awaitingNeutralSelection'] ) && ! $scoped_choice ) {
			// A stale checked/withdraw value from another tab is not a fresh
			// decision for a changed account or billing number.
			if ( $checked ) {
				$this->rememberStoreChoice( $state, $store_choice_id, true );
				$session->set( self::SESSION_FIELD, $state );
				return $this->rejected( 'capture_observe_neutral_selection_required' );
			}
			$state['awaitingNeutralSelection'] = false;
			$session->set( self::SESSION_FIELD, $state );
			return $this->rejected( 'capture_observe_neutral_selection_observed' );
		}
		if ( ! $checked ) {
			// Unchecked is the *initial/default* state on a new checkout. Classic
			// also omits unchecked fields on routine refreshes. Neither is REVOKE.
			if ( ! $explicit_uncheck ) return $this->rejected( 'capture_observe_unchecked_without_action' );
			// An unacknowledged REVOKE is retried with its original identity;
			// never issue multiple revocations for one checkbox transition.
			$pending = $state['pending'] ?? null;
			if ( is_array( $pending ) && 'REVOKE' === ( $pending['decision'] ?? null ) ) {
				if ( $this->publisher->publish( $pending, false ) ) {
					$this->proof->clearCurrent();
					$this->rememberStoreChoice( $state, $state['pendingStoreChoiceId'] ?? null, false );
					$this->rememberStoreChoice( $state, $store_choice_id, false );
					$state['pending'] = null;
					unset( $state['pendingStoreChoiceId'] );
					$session->set( self::SESSION_FIELD, $state );
					return $this->accepted();
				}
				return $this->rejected( 'capture_observe_revoke_retry_unacknowledged' );
			}
			// Only a previously observed CHECKED state in this exact checkout,
			// session and phone authorises an uncheck-triggered withdrawal.
			if ( empty( $state['checked'] ) ) {
				return $this->rejected( 'capture_observe_uncheck_without_prior_grant' );
			}
			$observed_at = $this->timestamp( $state['observedAt'] ?? null );
			if ( null === $observed_at ) {
				return $this->rejected( 'capture_observe_revoke_timestamp_unavailable' );
			}
			$event = array(
				'schemaVersion' => 'woo.whatsapp-consent.v2',
				'eventId' => 'woo-consent-' . bin2hex( random_bytes( 16 ) ),
				'decision' => 'REVOKE',
				'canonicalPhone' => $canonical,
				'occurredAt' => $observed_at,
				'disclosure' => null,
			);
			// A GRANT may have committed even if its HTTP ACK was lost. Cancel
			// deferred GRANT retries; an explicit REVOKE must be sent to Moda.
			if ( is_array( $pending ) ) {
				$this->publisher->cancelPending( $pending );
				$this->rememberStoreChoice( $state, $state['pendingStoreChoiceId'] ?? null,
					'GRANT' === ( $pending['decision'] ?? null ) );
			}
			$state['checked'] = false;
			$state['observedAt'] = $observed_at;
			$state['pending'] = $event;
			$state['pendingStoreChoiceId'] = $store_choice_id;
			$session->set( self::SESSION_FIELD, $state );
			if ( ! $this->publisher->publish( $event ) ) {
				return $this->rejected( 'capture_observe_revoke_publish_unacknowledged' );
			}
			$this->proof->clearCurrent();
			$this->rememberStoreChoice( $state, $store_choice_id, false );
			$state['pending'] = null;
			unset( $state['pendingStoreChoiceId'] );
			$session->set( self::SESSION_FIELD, $state );
			return $this->accepted();
		}
		if ( $state['checked'] && ! $phone_changed ) {
			// Lost-ACK replay: retry the SAME event body and ID.
			if ( is_array( $state['pending'] ?? null ) ) {
				if ( $this->publisher->publish( $state['pending'], false ) ) {
					$this->proof->rememberGrant( $state['pending'] );
					if ( is_array( $state['selection'] ?? null ) ) {
						$state['selection']['confirmedEventId'] = $state['pending']['eventId'];
					}
					$this->rememberStoreChoice( $state, $state['pendingStoreChoiceId'] ?? null, true );
					$this->rememberStoreChoice( $state, $store_choice_id, true );
					$state['pending'] = null;
					unset( $state['pendingStoreChoiceId'] );
					$session->set( self::SESSION_FIELD, $state );
					return $this->accepted();
				}
				return $this->rejected( 'capture_observe_grant_retry_unacknowledged' );
			}
			// The existing GRANT was acknowledged, but the CURRENT unchecked
			// Blocks control has received a *new*, explicit Store API choice.
			// Only this action may create fresh evidence. Classic/draft refreshes
			// remain deduplicated and status reads never reset session state.
			if ( $continuing ) {
				$this->rememberStoreChoice( $state, $store_choice_id, true );
				$session->set( self::SESSION_FIELD, $state );
				return $this->accepted();
			}
			if ( 'BLOCKS' !== $mode || null === $store_choice_id ) {
				return $this->rejected( 'capture_observe_grant_already_checked' );
			}
		}
		// Recheck installation/site locally; the authenticated hosted writer validates
		// the actual v2 consent write. Recovery entitlement is not a capture gate.
		if ( ! ( $this->eligibility ?? new CheckoutConsentEligibility() )->eligible() ) {
			return $this->rejected( 'capture_observe_installation_ineligible' );
		}
		// An edited recipient uses the original selection time so the edit
		// cannot supersede a newer withdrawal for that recipient.
		$observed_at = $continuing ? $selection['observedAt'] : $this->timestamp( $state['observedAt'] ?? null );
		if ( null === $observed_at ) {
			return $this->rejected( 'capture_observe_grant_timestamp_unavailable' );
		}
		if ( $continuing ) {
			$disclosure = $selection['disclosure'];
		} else {
			$ui = CheckoutConsentCheckbox::disclosure();
			$disclosure = array( 'version' => $ui['version'], 'locale' => $ui['locale'], 'text' => $ui['text'] );
		}
		// Returning to a previously used number replays its original event
		// rather than creating another decision at the same selection time.
		$recipient_events = $continuing ? ( $selection['recipientEvents'] ?? array() ) : array();
		$confirmed_event_id = $continuing ? ( $selection['confirmedEventId'] ?? null ) : null;
		$recipient = 'phone:' . $canonical;
		if ( ! isset( $recipient_events[ $recipient ] ) &&
			count( $recipient_events ) >= self::MAX_STORE_CHOICE_RECEIPTS ) {
			return $this->rejected( 'capture_observe_store_choice_history_full' );
		}
		$prior_event = $recipient_events[ $recipient ] ?? null;
		$prior_event_id = is_array( $prior_event ) ? $prior_event['eventId'] : $prior_event;
		$event = array(
			'schemaVersion' => 'woo.whatsapp-consent.v2',
			'eventId' => $prior_event_id ?? ( 'woo-consent-' . bin2hex( random_bytes( 16 ) ) ),
			'decision' => 'GRANT',
			'canonicalPhone' => $canonical,
			'occurredAt' => $observed_at,
			'disclosure' => $disclosure,
		);
		if ( is_array( $prior_event ) && isset( $prior_event['continuedFromEventId'] ) ) {
			// A replay must reproduce the exact original payload.
			$event['continuedFromEventId'] = $prior_event['continuedFromEventId'];
		} elseif ( $continuing && null === $prior_event ) {
			$previous = $recipient_events[ 'phone:' . $state['canonicalPhone'] ] ?? null;
			$previous_id = $confirmed_event_id ?? ( is_array( $previous ) ? $previous['eventId'] : $previous );
			if ( ! CheckoutKey::valid( $previous_id ) ) {
				return $this->rejected( 'capture_observe_continuation_unavailable' );
			}
			$event['continuedFromEventId'] = $previous_id;
		}
		if ( is_array( $state['pending'] ?? null ) ) {
			$this->publisher->cancelPending( $state['pending'] );
			$this->rememberStoreChoice( $state, $state['pendingStoreChoiceId'] ?? null,
				'GRANT' === ( $state['pending']['decision'] ?? null ) );
		}
		if ( $phone_changed ) {
			$this->proof->clearCurrent();
			$state['canonicalPhone'] = $canonical;
		}
		$recipient_events[ $recipient ] = isset( $event['continuedFromEventId'] )
			? array( 'eventId' => $event['eventId'], 'continuedFromEventId' => $event['continuedFromEventId'] )
			: $event['eventId'];
		$state['checked'] = $checked;
		$state['awaitingNeutralSelection'] = false;
		$state['observedAt'] = $observed_at;
		$state['selection'] = null === $selection_id ? null
			: array( 'id' => $selection_id, 'observedAt' => $observed_at, 'disclosure' => $disclosure,
				'recipientEvents' => $recipient_events, 'confirmedEventId' => $confirmed_event_id );
		$state['pending'] = $event;
		$state['pendingStoreChoiceId'] = $store_choice_id;
		$session->set( self::SESSION_FIELD, $state );
		if ( $this->publisher->publish( $event, checkout_replay: null !== $prior_event ) ) {
			$this->proof->rememberGrant( $event );
			if ( null !== $state['selection'] ) {
				$state['selection']['confirmedEventId'] = $event['eventId'];
			}
			$this->rememberStoreChoice( $state, $store_choice_id, true );
			$state['pending'] = null;
			unset( $state['pendingStoreChoiceId'] );
			$session->set( self::SESSION_FIELD, $state );
			return $this->accepted();
		}
		return $this->rejected( 'capture_observe_grant_publish_unacknowledged' );
	}

	/** The Store API has already matched the checkout, shopper and saved phone. */
	public function syncValidatedChoice( string $phone, ?string $country, string $canonical,
		string $request_id, bool $checked, bool $explicit_uncheck, ?string $selection_id ): bool {
		$key = CheckoutKey::current( true );
		$occurred_at = $this->timestamp( null );
		if ( null === $key || null === $occurred_at ) {
			return $this->rejected( 'capture_observe_checkout_key_unavailable' );
		}
		$checkout_choice = $this->publisher->publishCheckoutChoice( array(
			'schemaVersion' => 'woo.checkout-consent.v1', 'checkoutKey' => $key,
			'requestId' => $request_id, 'canonicalPhone' => $canonical,
			'checked' => $checked, 'explicitUncheck' => $explicit_uncheck, 'occurredAt' => $occurred_at,
		) );
		if ( 'stale' === $checkout_choice ) return $this->rejected( 'capture_checkout_choice_stale' );
		$session = WC()->session;
		if ( $explicit_uncheck || ( null !== $selection_id && ! str_starts_with( $selection_id, self::PREFILL_PREFIX ) ) ) {
			$session->set( self::PREFILL_FIELD, null );
		}
		if ( null !== $selection_id && str_starts_with( $selection_id, self::PREFILL_PREFIX ) ) {
			$grant_required = $this->prefillGrantRequired( $selection_id, $key, $canonical );
			if ( null === $grant_required ) return $this->rejected( 'capture_checkout_prefill_unverified' );
			if ( ! $grant_required ) $selection_id = null;
		}
		// A granted or withdrawn phone decision uses the existing durable writer.
		// Always process an explicit withdrawal, even if the checkout update failed.
		if ( $explicit_uncheck && ! $this->withdrawExplicit( 'BLOCKS', $phone, $country, true, $request_id ) ) {
			return false;
		}
		if ( $checked && null !== $selection_id && ! $this->observe( 'BLOCKS', true, $phone, $country,
			true, false, $request_id, $selection_id, scoped_choice: true ) ) {
			return false;
		}
		return 'recorded' === $checkout_choice ? $this->accepted() : $this->rejected( 'capture_checkout_choice_unacknowledged' );
	}

	/** Create a checkout-local selection from a live, shopper-bound GRANT. */
	public function prefillSelection( string $canonical ): array {
		$local = $this->proof->inspectForCurrentShopper( $canonical );
		if ( null === $local['proof'] ) return array( 'confirmed' => false, 'reason' => $local['reason'] );
		$verification = $this->status->inspect( $local['proof'] );
		if ( ! $verification['confirmed'] ) return $verification;
		$principal = $this->currentPrincipal();
		$key = CheckoutKey::current( true );
		if ( null === $principal || null === $key ) {
			return array( 'confirmed' => false, 'reason' => 'capture_observe_checkout_key_unavailable' );
		}
		$scope = array( 'checkoutKey' => $key, 'principal' => $principal );
		$session = WC()->session;
		$saved = $session->get( self::PREFILL_FIELD );
		$id = ( $saved['scope'] ?? null ) === $scope && ( $saved['proof'] ?? null ) === $local['proof'] &&
			is_string( $saved['id'] ?? null )
			? $saved['id'] : self::PREFILL_PREFIX . bin2hex( random_bytes( 16 ) );
		$session->set( self::PREFILL_FIELD, array( 'scope' => $scope, 'proof' => $local['proof'], 'id' => $id ) );
		return $verification + array( 'activeSelectionId' => $id );
	}

	/** Validate a prefill before the first edit. A recognised selection uses the normal grant retry path. */
	private function prefillGrantRequired( string $selection_id, string $key, string $canonical ): ?bool {
		$principal = $this->currentPrincipal();
		if ( null === $principal ) return null;
		$session = WC()->session;
		$state = $session->get( self::SESSION_FIELD );
		if ( ( $state['checkoutKey'] ?? null ) === $key && ( $state['principal'] ?? null ) === $principal &&
			( $state['selection']['id'] ?? null ) === $selection_id ) {
			return ! empty( $state['checked'] ) ? true : null;
		}
		$saved = $session->get( self::PREFILL_FIELD );
		if ( ( $saved['id'] ?? null ) !== $selection_id ||
			( $saved['scope'] ?? null ) !== array( 'checkoutKey' => $key, 'principal' => $principal ) ) return null;
		$phone = $saved['proof']['canonicalPhone'] ?? null;
		if ( ! is_string( $phone ) ) return null;
		$current = $this->proof->forCurrentShopper( $phone );
		return null !== $current && $current === $saved['proof'] && $this->status->confirmed( $current ) ? $phone !== $canonical : null;
	}


	/**
	 * Dedicated, confirmed withdrawal command. The caller must separately verify
	 * a real checkout-bound WordPress nonce or Store API Cart-Token, then supply
	 * the Woo-observed billing contact (not a phone-only status query).
	 * Same-checkout observed GRANTs are directly reversible without API-006;
	 * returning-checkout proof-only withdrawal still requires API-006 to avoid
	 * acting on stale customer/recipient evidence.
	 */
	public function withdrawExplicit( string $mode, mixed $phone, ?string $country, bool $verified, ?string $store_choice_id = null ): bool {
		$this->lastFailureReason = 'capture_withdraw_unclassified';
		if ( ! $verified ) return $this->rejected( 'capture_withdraw_unverified_context' );
		if ( ! in_array( $mode, array( 'CLASSIC', 'BLOCKS' ), true ) ) {
			return $this->rejected( 'capture_withdraw_invalid_mode' );
		}
		if ( ! is_string( $phone ) ) return $this->rejected( 'capture_withdraw_phone_missing' );
		$canonical = CheckoutConsentPhone::normalizeBillingPhone( $phone, $country );
		if ( null === $canonical ) return $this->rejected( 'capture_withdraw_phone_invalid' );
		$session = function_exists( 'WC' ) ? ( WC()->session ?? null ) : null;
		$key = CheckoutKey::current( true );
		$principal = $this->currentPrincipal();
		// A customer's withdrawal must remain possible even if this merchant
		// later hides the consent checkbox. This is not a new GRANT.
		if ( ! $session ) return $this->rejected( 'capture_withdraw_session_unavailable' );
		if ( null === $key ) return $this->rejected( 'capture_withdraw_checkout_key_unavailable' );
		if ( null === $principal ) return $this->rejected( 'capture_withdraw_principal_unavailable' );
		$state = $session->get( self::SESSION_FIELD );
		// A read proof persists across registered-customer checkouts. A prior
		// checkbox observation in THIS checkout is not a prerequisite for a
		// deliberate, proof-backed withdrawal in a later checkout.
		if ( is_array( $state ) && (
			( $state['checkoutKey'] ?? null ) !== $key ||
			( $state['principal'] ?? null ) !== $principal ||
			( $state['canonicalPhone'] ?? null ) !== $canonical
		) ) {
			// Old, completed checkout observation may outlive the page. Do not
			// borrow its checkbox state, but do not reject a NEW explicit
			// withdrawal where this shopper has a valid API-006 proof either.
			// Pending events are never silently discarded across contexts.
			if ( is_array( $state['pending'] ?? null ) ) {
				return $this->rejected( 'capture_withdraw_context_mismatch' );
			}
			$state = null;
		}
		// This very checkout already observed an explicit GRANT by the same
		// principal for the same recipient. Its explicit uncheck is a NEW,
		// authenticated decision, not a status query. Reuse the existing
		// observation/retry path rather than requiring a second round-trip to
		// API-006 before the v2 REVOKE can be sent. The original GRANT may have
		// committed even if its acknowledgement was lost; its pending retry must
		// be cancelled and the newer withdrawal published with its own event ID.
		// A returning shopper with only saved proof cannot use this shortcut.
		if ( is_array( $state ) && true === ( $state['checked'] ?? null ) &&
			empty( $state['awaitingNeutralSelection'] ) ) {
			return $this->observe( $mode, false, $phone, $country, true, true, $store_choice_id );
		}
		if ( ! is_array( $state ) ) {
			$state = array( 'checkoutKey' => $key, 'principal' => $principal,
				'canonicalPhone' => $canonical, 'checked' => false,
				'observedAt' => null, 'pending' => null );
		}
		// A retry of an acknowledged Store API withdrawal is idempotent, but
		// replaying it after a newer GRANT must not revoke that newer decision.
		$replayed = $this->replayedStoreChoice( $state, $store_choice_id, false );
		if ( null !== $replayed ) return $replayed;
		// A deliberate uncheck can clear the same checkout's neutral-selection
		// requirement. A hosted withdrawal still needs matching consent evidence.
		$neutral_observed = ! empty( $state['awaitingNeutralSelection'] );
		if ( $neutral_observed ) {
			$state['awaitingNeutralSelection'] = false;
			$session->set( self::SESSION_FIELD, $state );
		}
		$pending = $state['pending'] ?? null;
		if ( is_array( $pending ) && 'GRANT' === ( $pending['decision'] ?? null ) ) {
			// The shopper has explicitly unchecked after a GRANT with no durable
			// ACK. Its retry lease MUST NOT survive this newer intent. The old
			// HTTP request might still have committed at Moda, so cancelling its
			// retry is not evidence of REVOKED consent.
			$this->publisher->cancelPending( $pending );
			$this->rememberStoreChoice( $state, $state['pendingStoreChoiceId'] ?? null, true );
			$state['pending'] = null;
			$state['checked'] = false;
			unset( $state['pendingStoreChoiceId'] );
			$session->set( self::SESSION_FIELD, $state );
			CheckoutConsentDiagnostics::warn( 'unacknowledged_grant_retry_cancelled' );
			// Continue only if a separately held, shopper-bound proof exists.
			// Without it, API-006 cannot verify the current state and REVOKE
			// must fail closed rather than invent a successful withdrawal.
			if ( null === $this->proof->forCurrentShopper( $canonical ) ) {
				$this->rememberUnverifiedWithdrawal( $state, $store_choice_id );
				$session->set( self::SESSION_FIELD, $state );
				return $this->rejected( 'capture_withdraw_grant_cancelled_unconfirmed' );
			}
			$pending = null;
		}
		// If an earlier withdrawal's ACK was lost, retry the identical event.
		if ( is_array( $pending ) && 'REVOKE' === ( $pending['decision'] ?? null ) ) {
			$event = $pending;
		} else {
			$proof = $this->proof->forCurrentShopper( $canonical );
			if ( null === $proof && $neutral_observed ) {
				$this->rememberUnverifiedWithdrawal( $state, $store_choice_id );
				$session->set( self::SESSION_FIELD, $state );
				return $this->rejected( 'capture_observe_neutral_selection_observed' );
			}
			if ( null === $proof ) return $this->rejected( 'capture_withdraw_proof_unavailable' );
			if ( ! $this->status->confirmed( $proof ) ) {
				return $this->rejected( 'capture_withdraw_status_unconfirmed' );
			}
			// Observe the deliberate withdrawal NOW, rather than replaying the old
			// GRANT's timestamp (the hosted API rejects stale decisions).
			$observed = $this->timestamp( $state['observedAt'] ?? null );
			if ( null === $observed ) {
				return $this->rejected( 'capture_withdraw_timestamp_unavailable' );
			}
			$event = array(
				'schemaVersion' => 'woo.whatsapp-consent.v2',
				'eventId' => 'woo-consent-' . bin2hex( random_bytes( 16 ) ),
				'decision' => 'REVOKE',
				'canonicalPhone' => $canonical,
				'occurredAt' => $observed,
				'disclosure' => null,
			);
			if ( is_array( $pending ) ) $this->publisher->cancelPending( $pending );
			$state['pending'] = $event;
			$state['pendingStoreChoiceId'] = $store_choice_id;
			$state['observedAt'] = $observed;
			$session->set( self::SESSION_FIELD, $state );
		}
		if ( ! $this->publisher->publish( $event ) ) {
			return $this->rejected( 'capture_withdraw_publish_unacknowledged' );
		}
		$this->proof->clearCurrent();
		$state['checked'] = false;
		$this->rememberStoreChoice( $state, $state['pendingStoreChoiceId'] ?? $store_choice_id, false );
		$this->rememberStoreChoice( $state, $store_choice_id, false );
		$state['pending'] = null;
		unset( $state['pendingStoreChoiceId'] );
		$session->set( self::SESSION_FIELD, $state );
		return $this->accepted();
	}

	/**
	 * Does this authenticated, currently established checkout have an
	 * acknowledged (or pending) local GRANT to reverse? Read-only: do not
	 * initialise WC, create a checkout key or clear a saved guest proof.
	 * Returning customers without a same-checkout observation are handled by
	 * withdrawExplicit(), which rechecks the saved proof against API-006.
	 */
	public function hasSameCheckoutGrant( mixed $phone, ?string $country, ?string $request_id = null ): bool {
		$canonical = CheckoutConsentPhone::normalizeBillingPhone( $phone, $country );
		$session = function_exists( 'WC' ) ? ( WC()->session ?? null ) : null;
		if ( null === $canonical || ! $session ) return false;
		$key = CheckoutKey::existing();
		$principal = $this->currentPrincipal();
		if ( null === $key || null === $principal ) return false;
		$state = $session->get( self::SESSION_FIELD );
		if ( ! is_array( $state ) || ( $state['checkoutKey'] ?? null ) !== $key ||
			( $state['principal'] ?? null ) !== $principal ||
			( $state['canonicalPhone'] ?? null ) !== $canonical ||
			! empty( $state['awaitingNeutralSelection'] ) ) return false;
		$receipts = $state['storeChoiceReceipts'] ?? null;
		$has_receipt = null !== $request_id && is_array( $receipts ) &&
			isset( $receipts[ hash( 'sha256', $request_id ) ] );
		return ! empty( $state['checked'] ) || $has_receipt;
	}

	/** No proof and no live API-006 confirmation means a neutral checkout UI. */
	public function hasConfirmedPermission( mixed $phone, ?string $country ): bool {
		return $this->permissionStatus( $phone, $country )['confirmed'];
	}

	/** Never return local grant capabilities, phone, or provider STOP details. */
	public function permissionStatus( mixed $phone, ?string $country, bool $include_checkout_selection = false ): array {
		if ( ! is_string( $phone ) ) return array( 'confirmed' => false,
			'reason' => 'consent_status_phone_missing' );
		$canonical = CheckoutConsentPhone::normalizeBillingPhone( $phone, $country );
		if ( null === $canonical ) return array( 'confirmed' => false,
			'reason' => 'consent_status_phone_invalid' );
		$local = $this->proof->inspectForCurrentShopper( $canonical );
		if ( null === $local['proof'] ) return array( 'confirmed' => false,
			'reason' => $local['reason'] );
		$verification = $this->status->inspect( $local['proof'] );
		if ( $include_checkout_selection && $verification['confirmed'] &&
			$this->hasSameCheckoutGrant( $phone, $country ) ) {
			$state = WC()->session->get( self::SESSION_FIELD );
			$selection = $state['selection'] ?? null;
			$id = $selection['id'] ?? null;
			// Resume only the shopper's acknowledged checkbox choice in this checkout.
			if ( empty( $state['pending'] ) && is_string( $id ) &&
				preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/D', $id ) &&
				( $selection['confirmedEventId'] ?? null ) === $local['proof']['grantEventId'] ) {
				$verification['activeSelectionId'] = $id;
			}
		}
		return $verification;
	}

	private function timestamp( mixed $previous ): ?string {
		for ( $i = 0; $i < 4; $i++ ) {
			$now = gmdate( 'Y-m-d\TH:i:s', time() ) . sprintf( '.%03dZ', ( (int) floor( microtime( true ) * 1000 ) ) % 1000 );
			if ( ! is_string( $previous ) || strcmp( $now, $previous ) > 0 ) return $now;
			usleep( 3000 );
		}
		return null;
	}

	public function endCheckout(): void {
		$session = function_exists( 'WC' ) ? ( WC()->session ?? null ) : null;
		if ( $session ) {
			$pending = $session->get( self::SESSION_FIELD )['pending'] ?? null;
			if ( is_array( $pending ) && isset( $pending['continuedFromEventId'] ) ) {
				$this->publisher->cancelPending( $pending );
			}
			$session->set( self::SESSION_FIELD, null );
			$session->set( self::PREFILL_FIELD, null );
				// A guest proof cannot survive checkout/cart completion.
			$this->proof->clearSession();
		}
	}
}
