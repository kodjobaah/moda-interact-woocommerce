<?php

namespace ModaInteract\WooCommerce\Api;

defined( 'ABSPATH' ) || exit;

use ModaInteract\WooCommerce\Connection\InstallationStore;
use ModaInteract\WooCommerce\Security\Base64Url;
use ModaInteract\WooCommerce\ShopBrand\SnapshotBuilder;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- These exceptions carry an internal reason and typed HTTP metadata. REST controllers map the reason to bounded responses.
final class ModaApiClient {
	private const CONNECT_TIMEOUT_SECONDS = 30;
	/** Billing snapshots can require several bounded database reads. */
	private const BILLING_READ_TIMEOUT_SECONDS = 15;
	/** Billing commands can wait for multiple sequential provider requests. */
	private const BILLING_COMMAND_TIMEOUT_SECONDS = 30;
	/** Publication may take longer than a read; only category POST receives this budget. */
	private const CATEGORY_SELECTION_TIMEOUT_SECONDS = 30;
	private const DEFAULT_TIMEOUT_SECONDS = 5;
	/** Leave room for the promotion snapshot and selection transaction budgets. */
	private const PROMOTIONS_READ_TIMEOUT_SECONDS = 10;
	private const PROMOTION_SELECTION_TIMEOUT_SECONDS = 15;
	/** An admin feature update includes both pre-write and post-write snapshots. */
	private const FEATURE_PREFERENCES_WRITE_TIMEOUT_SECONDS = 15;
	/** Merchant Knowledge commands include a post-commit source projection. */
	private const KNOWLEDGE_TIMEOUT_SECONDS = 20;

	private $transport;

	public function __construct(
		private readonly ModaApiConfiguration $configuration,
		?callable $transport = null
	) {
		$this->transport = $transport ?? static fn( string $url, array $args ) => wp_remote_request( $url, $args );
	}

	public function connect( string $site_url, string $attempt_id, string $bootstrap_secret ): array {
		$body = wp_json_encode(
			array(
				'siteUrl'        => $site_url,
				'attemptId'      => $attempt_id,
				'bootstrapSecret'=> $bootstrap_secret,
			)
		);
		if ( ! is_string( $body ) || strlen( $body ) > 8192 ) {
			throw new ModaApiClientException( 'remote_unavailable' );
		}

		$response = $this->request(
			'/v1/woocommerce/installations/connect',
			'POST',
			array( 'Content-Type' => 'application/json' ),
			$body,
			self::CONNECT_TIMEOUT_SECONDS
		);
		$status   = wp_remote_retrieve_response_code( $response );
		$payload  = $this->jsonBody( $response );
		$expected_status = array( 201 => 'CREATED', 200 => 'RECONNECTED' );
		if ( ! isset( $expected_status[ $status ] ) || ! self::hasExactKeys( $payload, array( 'installationId', 'shopId', 'canonicalSiteUrl', 'credential', 'credentialVersion', 'connection' ) ) ) {
			throw new ModaApiClientException( 400 <= $status && $status < 500 ? 'remote_rejected' : 'remote_unavailable', $status );
		}
		if (
			! is_string( $payload['installationId'] ) || '' === $payload['installationId'] ||
			! is_string( $payload['shopId'] ) || '' === $payload['shopId'] ||
			$payload['canonicalSiteUrl'] !== $site_url ||
			! is_string( $payload['credential'] ) || null === Base64Url::decode( $payload['credential'], 32 ) ||
			! is_int( $payload['credentialVersion'] ) || $payload['credentialVersion'] < 1 ||
			$payload['connection'] !== $expected_status[ $status ]
		) {
			throw new ModaApiClientException( 'remote_unavailable', $status );
		}
		return $payload;
	}

	/** Existing checkout entrypoint retained for API-008 consumers. */
	public function publishCheckoutActivity( array $connection, array $event ): void {
		if ( ( $event['eventType'] ?? null ) !== 'CHECKOUT_UPDATED' ) throw new ModaApiClientException( 'invalid_request' );
		$this->publishActivity( $connection, $event );
	}

	/** Capture-only checkout and order events share the authenticated activity endpoint. */
	public function publishActivity( array $connection, array $event ): void {
		$type = $event['eventType'] ?? null;
		if ( ! InstallationStore::isValidRecord( $connection ) ||
			! in_array( $event['schemaVersion'] ?? null, array( 'woo.activity.v1', 'woo.activity.v2' ), true ) ||
			( $event['schemaVersion'] === 'woo.activity.v2' && 'CHECKOUT_UPDATED' !== $type ) ||
			! in_array( $type, array( 'CHECKOUT_UPDATED', 'ORDER_PLACED', 'ORDER_PAID', 'ORDER_CANCELLED' ), true ) ||
			isset( $event['shopId'] ) ||
			( 'CHECKOUT_UPDATED' === $type ? ! isset( $event['checkout'] ) || isset( $event['order'] ) :
				! isset( $event['order'] ) || isset( $event['checkout'] ) ) ) throw new ModaApiClientException( 'invalid_request' );
		$body = wp_json_encode( $event );
		if ( ! is_string( $body ) || strlen( $body ) > 65536 ) throw new ModaApiClientException( 'invalid_request' );
		$response = $this->request( '/v1/woocommerce/activity', 'POST', array_merge(
			self::installationHeaders( $connection ), array( 'Content-Type' => 'application/json' )
		), $body, self::DEFAULT_TIMEOUT_SECONDS, 4096 );
		$status = wp_remote_retrieve_response_code( $response );
		if ( 202 !== $status ) {
			throw new ModaApiClientException( $status >= 400 && $status < 500 ? 'remote_rejected' : 'remote_unavailable', $status );
		}
		$payload = $this->jsonBody( $response, 4096 );
		if ( ! self::hasExactKeys( $payload, array( 'status' ) ) || 'accepted' !== $payload['status'] ) {
			throw new ModaApiClientException( 'remote_response_invalid', $status );
		}
	}

	/** Resolve a customer-confirmed Woo recovery link using installation auth only. */
	public function resolveWooRecoveryLink( array $connection, string $recovery_id, string $token ): array {
		if ( ! InstallationStore::isValidRecord( $connection ) ||
			! preg_match( '/^[A-Za-z0-9][A-Za-z0-9._:~-]{0,127}$/D', $recovery_id ) ||
			! preg_match( '/^[A-Za-z0-9_-]{43}$/D', $token ) ) {
			throw new ModaApiClientException( 'invalid_request' );
		}
		$body = wp_json_encode( array(
			'schemaVersion' => 'woo.restore.resolve.v1',
			'recoveryId' => $recovery_id,
			'token' => $token,
		) );
		if ( ! is_string( $body ) || strlen( $body ) > 4096 ) throw new ModaApiClientException( 'invalid_request' );
		$response = $this->request( '/v1/woocommerce/recovery-restore/resolve', 'POST', array_merge(
			self::installationHeaders( $connection ), array( 'Content-Type' => 'application/json', 'X-Moda-Allow-Resumed-Restore' => '1' )
		), $body, self::DEFAULT_TIMEOUT_SECONDS, 16385 );
		$status = wp_remote_retrieve_response_code( $response );
		if ( 401 === $status ) throw new ModaApiClientException( 'unauthorized', $status );
		if ( 404 === $status ) throw new ModaApiClientException( 'not_found', $status, 'restore_unavailable' );
		if ( 400 === $status || 413 === $status ) throw new ModaApiClientException( 'invalid_request', $status );
		if ( 503 === $status ) throw new ModaApiClientException( 'remote_unavailable', $status );
		if ( 200 !== $status ) throw new ModaApiClientException( 'remote_unavailable', $status );
		$content_type = (string) wp_remote_retrieve_header( $response, 'content-type' );
		$response_body = wp_remote_retrieve_body( $response );
		if ( ! preg_match( '#^application/json(?:\s*;|$)#i', trim( $content_type ) ) ||
			! is_string( $response_body ) || strlen( $response_body ) > 16384 ) {
			throw new ModaApiClientException( 'remote_response_invalid', $status );
		}
		$decoded = json_decode( $response_body );
		if ( ! WooRestoreResolveResponseValidator::isValid( $decoded, $recovery_id ) ) {
			throw new ModaApiClientException( 'remote_response_invalid', $status );
		}
		$restore = WooRestoreResolveResponseValidator::toArray( $decoded );
		$sent = wp_remote_retrieve_header( $response, 'x-moda-recovery-message-sent' );
		if ( '1' === $sent || '0' === $sent ) $restore['initialMessageSent'] = '1' === $sent;
		if ( '1' === wp_remote_retrieve_header( $response, 'x-moda-recovery-already-resumed' ) ) $restore['checkoutAlreadyResumed'] = true;
		return $restore;
	}

	/** Fetch the exact recovery's billing phone after its cart is restored. */
	public function readWooRecoveryBillingPhone( array $connection, string $recovery_id, string $token, string $checkout_key ): ?string {
		if ( ! InstallationStore::isValidRecord( $connection ) ||
			! preg_match( '/^[A-Za-z0-9_-]{1,128}$/D', $recovery_id ) ||
			! preg_match( '/^[A-Za-z0-9_-]{43}$/D', $token ) ||
			! preg_match( '/^[A-Za-z0-9][A-Za-z0-9._:~-]{0,127}$/D', $checkout_key ) ) {
			throw new ModaApiClientException( 'invalid_request' );
		}
		$body = wp_json_encode( array(
			'schemaVersion' => 'woo.restore.billing-phone.v1',
			'recoveryId' => $recovery_id,
			'token' => $token,
			'checkoutKey' => $checkout_key,
		) );
		if ( ! is_string( $body ) ) throw new ModaApiClientException( 'invalid_request' );
		$response = $this->request( '/v1/woocommerce/recovery-restore/billing-phone', 'POST', array_merge(
			self::installationHeaders( $connection ), array( 'Content-Type' => 'application/json' )
		), $body, self::DEFAULT_TIMEOUT_SECONDS, 1025 );
		$status = wp_remote_retrieve_response_code( $response );
		if ( 404 === $status ) return null;
		if ( 200 !== $status ) throw new ModaApiClientException( 'remote_unavailable', $status );
		$payload = $this->jsonBody( $response, 1024 );
		if ( ! self::hasExactKeys( $payload, array( 'schemaVersion', 'billingPhone' ) ) ||
			'woo.restore.billing-phone.v1' !== $payload['schemaVersion'] ||
			! is_string( $payload['billingPhone'] ) ||
			! preg_match( '/^\+[1-9][0-9]{6,14}$/D', $payload['billingPhone'] ) ) {
			throw new ModaApiClientException( 'remote_response_invalid', $status );
		}
		return $payload['billingPhone'];
	}


	/** API-001 synchronous consent command; only a committed PostgreSQL ACK is success. */
	public function publishWooConsent( array $connection, array $event ): array {
		if ( ! InstallationStore::isValidRecord( $connection ) ||
			( $event['schemaVersion'] ?? null ) !== 'woo.whatsapp-consent.v2' ||
			! in_array( $event['decision'] ?? null, array( 'GRANT', 'REVOKE' ), true ) ||
			isset( $event['shopId'] ) || isset( $event['customerId'] ) || isset( $event['credential'] ) ) {
			throw new ModaApiClientException( 'invalid_request' );
		}
		$body = wp_json_encode( $event );
		if ( ! is_string( $body ) || strlen( $body ) > 8192 ) throw new ModaApiClientException( 'invalid_request' );
		$response = $this->request( '/v1/woocommerce/whatsapp-consent', 'POST', array_merge(
			self::installationHeaders( $connection ), array( 'Content-Type' => 'application/json; charset=utf-8' )
		), $body, self::DEFAULT_TIMEOUT_SECONDS, 8192 );
		$status = wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status ) throw new ModaApiClientException(
			$status >= 400 && $status < 500 ? 'remote_rejected' : 'remote_unavailable', $status );
		$result = $this->jsonBody( $response, 8192 );
		if ( ! self::hasExactKeys( $result, array( 'schemaVersion', 'status', 'decision', 'consentRevision', 'decisionSequence' ) ) ||
			$result['schemaVersion'] !== 'woo.whatsapp-consent.v2' ||
			! in_array( $result['status'], array( 'recorded', 'duplicate' ), true ) ||
			$result['decision'] !== $event['decision'] ||
			! is_string( $result['consentRevision'] ) ||
			! preg_match( '/^(0|[1-9][0-9]*)$/D', $result['consentRevision'] ) ||
			! is_string( $result['decisionSequence'] ) ||
			! preg_match( '/^(0|[1-9][0-9]*)$/D', $result['decisionSequence'] ) ) {
			throw new ModaApiClientException( 'remote_response_invalid', 200 );
		}
		return $result;
	}

	/** The checkbox value scoped to one WooCommerce checkout. */
	public function publishWooCheckoutConsent( array $connection, array $choice ): void {
		if ( ! InstallationStore::isValidRecord( $connection ) ) {
			throw new ModaApiClientException( 'invalid_request' );
		}
		$body = wp_json_encode( $choice );
		if ( ! is_string( $body ) || strlen( $body ) > 8192 ) throw new ModaApiClientException( 'invalid_request' );
		$response = $this->request( '/v1/woocommerce/whatsapp-consent', 'POST', array_merge(
			self::installationHeaders( $connection ), array( 'Content-Type' => 'application/json; charset=utf-8' )
		), $body, self::DEFAULT_TIMEOUT_SECONDS, 8192 );
		$status = wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status ) throw new ModaApiClientException( 'remote_unavailable', $status );
		$result = $this->jsonBody( $response, 8192 );
		if ( ! self::hasExactKeys( $result, array( 'schemaVersion', 'status' ) ) ||
			'woo.checkout-consent.v1' !== $result['schemaVersion'] || 'recorded' !== $result['status'] ) {
			throw new ModaApiClientException( 'remote_response_invalid', $status );
		}
	}

	/** API-006: proof-backed current consent read. Never return shopper PII. */
	public function wooConsentStatus( array $connection, array $proof ): string {
		if ( ! InstallationStore::isValidRecord( $connection ) ||
			array_keys( $proof ) !== array( 'grantEventId', 'canonicalPhone' ) ||
			! is_string( $proof['grantEventId'] ) ||
			1 !== preg_match( '/^[A-Za-z0-9][A-Za-z0-9._:~-]{0,127}$/D', $proof['grantEventId'] ) ||
			! is_string( $proof['canonicalPhone'] ) ||
			1 !== preg_match( '/^[1-9][0-9]{1,14}$/D', $proof['canonicalPhone'] ) ) {
			throw new ModaApiClientException( 'invalid_request' );
		}
		$body = wp_json_encode( array(
			'schemaVersion' => 'woo.whatsapp-consent-status.v1',
			'canonicalPhone' => $proof['canonicalPhone'],
			'grantEventId' => $proof['grantEventId'],
		) );
		if ( ! is_string( $body ) || strlen( $body ) > 512 ) throw new ModaApiClientException( 'invalid_request' );
		// Keep the checkout responsive. Request body (never URL) holds the proof.
		$response = $this->request( '/v1/woocommerce/whatsapp-consent/status', 'POST', array_merge(
			self::installationHeaders( $connection ),
			array( 'Content-Type' => 'application/json', 'Cache-Control' => 'no-store' )
		), $body, 3, 4096 );
		$status = wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status ) throw new ModaApiClientException(
			$status >= 400 && $status < 500 ? 'remote_rejected' : 'remote_unavailable', $status );
		$result = $this->jsonBody( $response, 4096 );
		if ( ! self::hasExactKeys( $result, array( 'schemaVersion', 'state' ) ) ||
			'woo.whatsapp-consent-status.v1' !== $result['schemaVersion'] ||
			! in_array( $result['state'], array( 'CONFIRMED_GRANTED', 'UNVERIFIED' ), true ) ) {
			throw new ModaApiClientException( 'remote_response_invalid', $status );
		}
		return $result['state'];
	}

	/** ARCH-049: publish a complete Site Identity snapshot with installation-only auth. */
	public function publishShopBrand( array $connection, array $event ): array {
		if ( ! InstallationStore::isValidRecord( $connection ) || ! SnapshotBuilder::valid( $event ) ) {
			throw new ModaApiClientException( 'invalid_request' );
		}
		$body = wp_json_encode( $event );
		if ( ! is_string( $body ) || strlen( $body ) > 16384 ) {
			throw new ModaApiClientException( 'invalid_request' );
		}
		$response = $this->request( '/v1/woocommerce/shop-brand', 'POST', array_merge(
			self::installationHeaders( $connection ), array( 'Content-Type' => 'application/json' )
		), $body, self::DEFAULT_TIMEOUT_SECONDS, 4096 );
		$status = wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status ) {
			throw new ModaApiClientException(
				$status >= 400 && $status < 500 ? 'remote_rejected' : 'remote_unavailable', $status
			);
		}
		try {
			$result = $this->jsonBody( $response, 4096 );
		} catch ( ModaApiClientException $error ) {
			throw new ModaApiClientException( 'remote_response_invalid', $status );
		}
		if ( ! self::hasExactKeys( $result, array( 'status' ) ) ||
			! in_array( $result['status'], array( 'updated', 'unchanged' ), true ) ) {
			throw new ModaApiClientException( 'remote_response_invalid', $status );
		}
		return $result;
	}

	public function probe( array $connection ): array {
		if ( ! InstallationStore::isValidRecord( $connection ) ) {
			throw new ModaApiClientException( 'local_state_invalid' );
		}
		$response = $this->request(
			'/v1/woocommerce/installation',
			'GET',
			array(
				'X-Moda-Installation-Id' => $connection['installationId'],
				'Authorization'         => 'Bearer ' . $connection['credential'],
			)
		);
		$status = wp_remote_retrieve_response_code( $response );
		if ( 401 === $status ) {
			throw new ModaApiClientException( 'unauthorized', $status );
		}
		$payload = $this->jsonBody( $response );
		if ( 200 !== $status || ! self::hasExactKeys( $payload, array( 'installationId', 'shopId', 'canonicalSiteUrl', 'credentialVersion' ) ) ) {
			throw new ModaApiClientException( 'remote_unavailable', $status );
		}
		if (
			$payload['installationId'] !== $connection['installationId'] ||
			$payload['shopId'] !== $connection['shopId'] ||
			$payload['canonicalSiteUrl'] !== $connection['canonicalSiteUrl'] ||
			$payload['credentialVersion'] !== $connection['credentialVersion']
		) {
			throw new ModaApiClientException( 'remote_unavailable', $status );
		}
		return $payload;
	}

	public function merchantBootstrap( array $connection ): array {
		if ( ! InstallationStore::isValidRecord( $connection ) ) {
			throw new ModaApiClientException( 'local_state_invalid' );
		}

		$response = $this->request(
			'/v1/merchant/bootstrap',
			'GET',
			array(
				'X-Moda-Installation-Id' => $connection['installationId'],
				'Authorization'         => 'Bearer ' . $connection['credential'],
			)
		);
		$status = wp_remote_retrieve_response_code( $response );
		if ( 401 === $status ) {
			throw new ModaApiClientException( 'unauthorized', $status );
		}
		if ( 200 !== $status ) {
			throw new ModaApiClientException( 'remote_unavailable', $status );
		}

		try {
			$payload = $this->jsonBody( $response );
		} catch ( ModaApiClientException $error ) {
			throw new ModaApiClientException( 'remote_response_invalid', $status );
		}

		if ( ! self::isMerchantBootstrap( $payload ) || $payload['shop']['id'] !== $connection['shopId'] ) {
			throw new ModaApiClientException( 'remote_response_invalid', $status );
		}

		return $payload;
	}

	/** Effective recovery policy projection for the current authenticated installation. */
	public function merchantRecoverySummary( array $connection ): array {
		if ( ! InstallationStore::isValidRecord( $connection ) ) {
			throw new ModaApiClientException( 'local_state_invalid' );
		}
		$response = $this->request(
			'/v1/merchant/recovery-summary',
			'GET',
			self::installationHeaders( $connection )
		);
		$status = wp_remote_retrieve_response_code( $response );
		if ( 401 === $status ) {
			throw new ModaApiClientException( 'unauthorized', $status );
		}
		if ( 409 === $status ) {
			throw new ModaApiClientException( 'tenant_conflict', $status );
		}
		if ( 200 !== $status ) {
			throw new ModaApiClientException( 'remote_unavailable', $status );
		}
		try {
			$payload = $this->jsonBody( $response );
		} catch ( ModaApiClientException $error ) {
			throw new ModaApiClientException( 'remote_response_invalid', $status );
		}
		if ( ! RecoverySummaryResponseValidator::isValid( $payload ) ) {
			throw new ModaApiClientException( 'remote_response_invalid', $status );
		}
		return $payload;
	}

	/** Read or update the existing merchant recovery policy through API-002. */
	public function merchantRecoveryPolicy( array $connection, ?array $update = null ): array {
		if ( ! InstallationStore::isValidRecord( $connection ) ) {
			throw new ModaApiClientException( 'local_state_invalid' );
		}
		if ( null !== $update && ! RecoveryPolicyResponseValidator::isUpdate( $update ) ) {
			throw new ModaApiClientException( 'invalid_request' );
		}
		$body = null === $update ? null : wp_json_encode( $update );
		if ( null !== $update && ( ! is_string( $body ) || strlen( $body ) > 2048 ) ) {
			throw new ModaApiClientException( 'invalid_request' );
		}
		$headers = self::installationHeaders( $connection );
		if ( null !== $body ) $headers['Content-Type'] = 'application/json';
		$response = $this->request(
			'/v1/merchant/recovery-policy', null === $body ? 'GET' : 'PUT', $headers,
			$body, self::DEFAULT_TIMEOUT_SECONDS
		);
		$status = wp_remote_retrieve_response_code( $response );
		if ( 401 === $status ) throw new ModaApiClientException( 'unauthorized', $status );
		if ( 400 === $status || 413 === $status ) throw new ModaApiClientException( 'invalid_request', $status );
		if ( 409 === $status ) {
			try {
				$error = self::decodeErrorBody( $response )['error'] ?? null;
			} catch ( ModaApiClientException $exception ) {
				$error = null;
			}
			if ( 'recovery_policy_conflict' === $error ) throw new ModaApiClientException( 'policy_conflict', $status );
			if ( 'recovery_offer_unsupported' === $error ) throw new ModaApiClientException( 'offer_unsupported', $status );
			throw new ModaApiClientException( 'tenant_conflict', $status );
		}
		if ( 200 !== $status ) throw new ModaApiClientException( 'remote_unavailable', $status );
		try {
			$payload = $this->jsonBody( $response );
		} catch ( ModaApiClientException $exception ) {
			throw new ModaApiClientException( 'remote_response_invalid', $status );
		}
		if ( ! RecoveryPolicyResponseValidator::isValid( $payload ) ) {
			throw new ModaApiClientException( 'remote_response_invalid', $status );
		}
		return $payload;
	}

	/** Read or update the strict Shared v1 AI response delay setting. */
	public function merchantAiResponseDelay( array $connection, ?array $update = null ): array {
		if ( ! InstallationStore::isValidRecord( $connection ) ) {
			throw new ModaApiClientException( 'local_state_invalid' );
		}
		if ( null !== $update && ! AiResponseDelayResponseValidator::isUpdate( $update ) ) {
			throw new ModaApiClientException( 'invalid_request' );
		}
		$body = null === $update ? null : wp_json_encode( $update );
		if ( null !== $update && ( ! is_string( $body ) || strlen( $body ) > 2048 ) ) {
			throw new ModaApiClientException( 'invalid_request' );
		}
		$headers = self::installationHeaders( $connection );
		if ( null !== $body ) $headers['Content-Type'] = 'application/json';
		$response = $this->request(
			'/v1/merchant/ai-response-delay', null === $body ? 'GET' : 'PUT', $headers,
			$body, self::DEFAULT_TIMEOUT_SECONDS, 4097
		);
		$status = wp_remote_retrieve_response_code( $response );
		if ( 401 === $status || 403 === $status ) throw new ModaApiClientException( 'unauthorized', $status );
		if ( 400 === $status || 413 === $status ) throw new ModaApiClientException( 'invalid_request', $status );
		if ( 409 === $status ) {
			try {
				$error = self::decodeErrorBody( $response )['error'] ?? null;
			} catch ( ModaApiClientException $exception ) {
				$error = null;
			}
			if ( 'ai_response_delay_conflict' === $error ) {
				throw new ModaApiClientException( 'ai_response_delay_conflict', $status );
			}
			throw new ModaApiClientException( 'tenant_conflict', $status );
		}
		if ( 200 !== $status ) throw new ModaApiClientException( 'remote_unavailable', $status );
		try {
			$payload = $this->jsonBody( $response, 4096 );
		} catch ( ModaApiClientException $error ) {
			throw new ModaApiClientException( 'remote_response_invalid', $status );
		}
		if ( ! AiResponseDelayResponseValidator::isValid( $payload ) ) {
			throw new ModaApiClientException( 'remote_response_invalid', $status );
		}
		return $payload;
	}

	/** Read-only, server-paginated recoveries for the authenticated Woo installation. */
	public function merchantRecoveries( array $connection, array $filters ): array {
		if ( ! InstallationStore::isValidRecord( $connection ) ) {
			throw new ModaApiClientException( 'local_state_invalid' );
		}
		$path = '/v1/merchant/recoveries?' . http_build_query( $filters, '', '&', PHP_QUERY_RFC3986 );
		$headers = self::installationHeaders( $connection );
		$headers['X-Moda-Recovery-Capacity'] = '1';
		$headers['X-Moda-Recovery-Cancellation-Reason'] = '1';
		$headers['X-Moda-Recovery-Checkout-Cycles'] = '1';
		if ( 'pending' === ( $filters['delivery'] ?? null ) ) {
			$headers['X-Moda-Pending-Initial-Delivery'] = '1';
		}
		$response = $this->request( $path, 'GET', $headers, null, self::DEFAULT_TIMEOUT_SECONDS, 131073 );
		$status = wp_remote_retrieve_response_code( $response );
		if ( 401 === $status ) throw new ModaApiClientException( 'unauthorized', $status );
		if ( 400 === $status ) throw new ModaApiClientException( 'invalid_request', $status );
		if ( 409 === $status ) throw new ModaApiClientException( 'tenant_conflict', $status );
		if ( 200 !== $status ) throw new ModaApiClientException( 'remote_unavailable', $status );
		try {
			$payload = $this->jsonBody( $response, 131072 );
		} catch ( ModaApiClientException $error ) {
			throw new ModaApiClientException( 'remote_response_invalid', $status );
		}
		if ( ! RecoveryListResponseValidator::isValid( $payload ) ||
			( isset( $filters['pageSize'] ) && $payload['pageSize'] !== (int) $filters['pageSize'] ) ||
			( isset( $filters['page'] ) && $payload['page'] > (int) $filters['page'] ) ||
			( isset( $filters['from'] ) && $payload['from'] !== $filters['from'] ) ||
			( isset( $filters['to'] ) && $payload['to'] !== $filters['to'] ) ||
			( isset( $filters['q'] ) && $payload['q'] !== trim( $filters['q'] ) ) ||
			( $payload['delivery'] ?? null ) !== ( $filters['delivery'] ?? null ) ||
			( isset( $filters['status'] ) && $payload['status'] !== $filters['status'] ) ) {
			throw new ModaApiClientException( 'remote_response_invalid', $status );
		}
		return $payload;
	}


	/** Read or update the installation-scoped manual approval queue. */
	public function merchantRecoveryApprovals( array $connection, string $method, array $input ): array {
		if ( ! InstallationStore::isValidRecord( $connection ) ) throw new ModaApiClientException( 'local_state_invalid' );
		$path = '/v1/merchant/recoveries/manual-approval';
		$headers = self::installationHeaders( $connection );
		$body = null;
		if ( 'GET' === $method ) {
			$path .= '?page=' . (int) $input['page'];
			$headers['X-Moda-Recovery-Approval-Customer'] = '1';
			$headers['X-Moda-Recovery-Approval-Phone'] = '1';
			$headers['X-Moda-Recovery-Checkout-Cycles'] = '1';
		} else {
			$body = wp_json_encode( $input );
			if ( ! is_string( $body ) ) throw new ModaApiClientException( 'invalid_request' );
			$headers['Content-Type'] = 'application/json';
		}
		$response = $this->request( $path, $method, $headers, $body, self::DEFAULT_TIMEOUT_SECONDS, 1048577 );
		$status = wp_remote_retrieve_response_code( $response );
		if ( 401 === $status ) throw new ModaApiClientException( 'unauthorized', $status );
		if ( 409 === $status ) throw new ModaApiClientException( 'recovery_unavailable', $status );
		if ( ( 'POST' === $method ? 202 : 200 ) !== $status ) throw new ModaApiClientException( 'remote_unavailable', $status );
		$data = $this->jsonBody( $response, 1048576 );
		if ( 'GET' === $method ) {
			if ( ! self::hasExactKeys( $data, array( 'enabled', 'page', 'hasNext', 'items' ) ) ||
				! is_bool( $data['enabled'] ) || $data['page'] !== (int) $input['page'] ||
				! is_bool( $data['hasNext'] ) || ! is_array( $data['items'] ) || ! array_is_list( $data['items'] ) ||
				count( $data['items'] ) > 25 ) throw new ModaApiClientException( 'remote_response_invalid', $status );
			foreach ( $data['items'] as $item ) {
				$item_keys = array( 'id', 'detectedAt', 'amount', 'currency', 'titles' );
				if ( is_array( $item ) && array_key_exists( 'cycle', $item ) ) {
					if ( ! is_int( $item['cycle'] ) || $item['cycle'] < 1 || $item['cycle'] > 2147483647 ) {
						throw new ModaApiClientException( 'remote_response_invalid', $status );
					}
					$item_keys[] = 'cycle';
				}
				if ( is_array( $item ) && array_key_exists( 'customer', $item ) ) {
					$item_keys[] = 'customer';
				}
				$customer = $item['customer'] ?? null;
				$customer_keys = array( 'displayName', 'email' );
				if ( is_array( $customer ) && array_key_exists( 'phone', $customer ) ) {
					$customer_keys[] = 'phone';
				}
				if ( ! is_array( $item ) || ! self::hasExactKeys( $item, $item_keys ) ||
					( null !== $customer && ( ! is_array( $customer ) ||
						! self::hasExactKeys( $customer, $customer_keys ) ||
						( null !== $customer['displayName'] && ! self::isBoundedString( $customer['displayName'], 160 ) ) ||
						( null !== $customer['email'] && ! self::isBoundedString( $customer['email'], 320 ) ) ||
						( isset( $customer['phone'] ) && ! self::isBoundedString( $customer['phone'], 64 ) ) ) ) ||
					! is_string( $item['id'] ) || ! preg_match( '/^[A-Za-z0-9_-]{1,128}$/D', $item['id'] ) ||
					! self::isDateTime( $item['detectedAt'] ) ||
					( null !== $item['amount'] && ( ! is_string( $item['amount'] ) || ! preg_match( '/^-?\d{1,40}(?:\.\d{1,30})?$/D', $item['amount'] ) ) ) ||
					( null !== $item['currency'] && ( ! is_string( $item['currency'] ) || ! preg_match( '/^[A-Z]{3}$/D', $item['currency'] ) ) ) ||
					! is_array( $item['titles'] ) || ! array_is_list( $item['titles'] ) || count( $item['titles'] ) > 100 ||
					array_filter( $item['titles'], static fn( $title ) => ! self::isBoundedString( $title, 175 ) ) ) {
					throw new ModaApiClientException( 'remote_response_invalid', $status );
				}
			}
		} elseif ( 'PUT' === $method ? $data !== array( 'updated' => true ) :
			( ! self::hasExactKeys( $data, array( 'approved' ) ) || ! is_int( $data['approved'] ) ||
				$data['approved'] < 1 || $data['approved'] > count( $input['recoveryIds'] ) ) ) {
			throw new ModaApiClientException( 'remote_response_invalid', $status );
		}
		return $data;
	}

	/** Merchant detail reads: summary, bounded cursor page or delivery history. */
	public function merchantRecoveryDetail( array $connection, string $id, string $section = 'summary', array $query = array() ): array {
		if ( ! InstallationStore::isValidRecord( $connection ) ) throw new ModaApiClientException( 'local_state_invalid' );
		if ( ! preg_match( '/^[A-Za-z0-9_-]{1,191}$/D', $id ) ||
			! in_array( $section, array( 'summary', 'messages', 'related', 'cycles', 'delivery' ), true ) ||
			( 'delivery' === $section && $query ) ) {
			throw new ModaApiClientException( 'invalid_request' );
		}
		$path = '/v1/merchant/recoveries/' . rawurlencode( $id );
		if ( 'summary' !== $section ) $path .= '/' . $section;
		if ( $query ) $path .= '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
		// 50 bounded Unicode messages can exceed 2 MiB; the JSON body is still capped at 8 MiB.
		$limit = match ( $section ) {
			'messages' => 8388608,
			'delivery' => 131072,
			'related' => 16384,
			'cycles' => 131072,
			default => 8192,
		};
		$headers = self::installationHeaders( $connection );
		if ( 'summary' === $section ) {
			$headers['X-Moda-Recovery-Cancellation-Reason'] = '1';
			$headers['X-Moda-Recovery-Customer-Phone'] = '1';
			$headers['X-Moda-Recovery-Native-Email'] = '1';
			$headers['X-Moda-Merchant-Reply-Limit'] = '1';
		}
		if ( 'messages' === $section ) {
			$headers['X-Moda-Recovery-Template-Preview'] = '1';
			$headers['X-Moda-Recovery-Message-Media'] = '1';
		}
		$response = $this->request( $path, 'GET', $headers, null, self::DEFAULT_TIMEOUT_SECONDS, $limit + 1 );
		$status = wp_remote_retrieve_response_code( $response );
		if ( 401 === $status ) throw new ModaApiClientException( 'unauthorized', $status );
		if ( 404 === $status ) throw new ModaApiClientException( 'not_found', $status );
		if ( 400 === $status ) throw new ModaApiClientException( 'invalid_request', $status );
		if ( 409 === $status ) throw new ModaApiClientException( 'tenant_conflict', $status );
		if ( 200 !== $status ) throw new ModaApiClientException( 'remote_unavailable', $status );
		try {
			$payload = $this->jsonBody( $response, $limit );
		} catch ( ModaApiClientException $error ) {
			throw new ModaApiClientException( 'remote_response_invalid', $status );
		}
		if ( ( 'summary' === $section && ( ! RecoveryDetailResponseValidator::isSummary( $payload ) || $payload['id'] !== $id ) ) ||
			( 'delivery' === $section && ! RecoveryDeliveryResponseValidator::isValid( $payload, $id ) ) ||
			( in_array( $section, array( 'messages', 'related', 'cycles' ), true ) && ! RecoveryDetailResponseValidator::isPage( $payload, $section ) ) ) {
			throw new ModaApiClientException( 'remote_response_invalid', $status );
		}
		return $payload;
	}



	/** Woo-only ARCH-040 conversation operations; transport uses the connected installation. */
	public function merchantConversationCommand( array $connection, string $conversation_id, string $operation,
		?array $payload = null, ?string $command_id = null ): array {
		if ( ! InstallationStore::isValidRecord( $connection ) || ! ConversationCommandContracts::identifier( $conversation_id ) ||
			! in_array( $operation, array( 'control', 'messages', 'status', 'templates', 'translation', 'translation-context' ), true ) ||
			( in_array( $operation, array( 'status', 'templates', 'translation-context' ), true ) ? ( null !== $payload ||
				( 'status' === $operation ? ! ConversationCommandContracts::identifier( $command_id ) : null !== $command_id ) ) :
				( null !== $command_id || ! ConversationCommandContracts::request( $payload, $operation ) ) ) ) {
			throw new ModaApiClientException( 'invalid_request' );
		}
		$path = '/v1/merchant/conversations/' . rawurlencode( $conversation_id ) . '/' .
			( 'status' === $operation ? 'send-commands/' . rawurlencode( $command_id ) :
				( 'templates' === $operation ? 'follow-up-templates' : $operation ) );
		$body = null === $payload ? null : wp_json_encode( $payload );
		if ( null !== $payload && ( ! is_string( $body ) || strlen( $body ) > ( 'translation' === $operation ? 24576 : 6144 ) ) ) throw new ModaApiClientException( 'invalid_request' );
		$headers = self::installationHeaders( $connection );
		if ( null !== $body ) $headers['Content-Type'] = 'application/json';
		$response = $this->request( $path, null === $body ? 'GET' : 'POST', $headers, $body,
			self::DEFAULT_TIMEOUT_SECONDS, 16385 );
		$status = wp_remote_retrieve_response_code( $response );
		if ( ! in_array( $status, 'messages' === $operation ? array( 200, 202 ) : array( 200 ), true ) ) {
			$allowed = array( 'invalid_request', 'request_too_large', 'not_found', 'human_messaging_suspended',
				'idempotency_conflict', 'stale_control_revision', 'conversation_control_conflict',
				'not_human_controlled', 'follow_up_unavailable', 'template_not_allowed', 'service_window_closed',
				'recipient_unavailable', 'send_entitlement_unavailable', 'human_content_invalid',
				'conversation_control_integrity_invalid' );
			$remote = null;
			try { $remote = self::decodeErrorBody( $response )['error'] ?? null; }
			catch ( ModaApiClientException $ignored ) { /* No untrusted remote detail is exposed. */ }
			if ( 401 === $status ) throw new ModaApiClientException( 'unauthorized', 401 );
			if ( ! is_string( $remote ) || ! in_array( $remote, $allowed, true ) || ! in_array( $status, array( 400, 403, 404, 409, 413 ), true ) ) {
				throw new ModaApiClientException( 'remote_unavailable', 503 );
			}
			throw new ModaApiClientException( $remote, $status );
		}
		try { $data = $this->jsonBody( $response, 16384 ); }
		catch ( ModaApiClientException $error ) { throw new ModaApiClientException( 'remote_response_invalid', 502 ); }
		if ( ! ConversationCommandContracts::response( $data, $operation, $conversation_id ) ||
			( 'status' === $operation && $data['commandId'] !== $command_id ) ) {
			throw new ModaApiClientException( 'remote_response_invalid', 502 );
		}
		return array( 'status' => $status, 'data' => $data );
	}

	/** API-021 promotions. Paths, filters and body are constructed server-side only. */
	public function merchantPromotions( array $connection, int $offer_page, int $history_page, ?string $locale = null ): array {
		if ( ! InstallationStore::isValidRecord( $connection ) ) throw new ModaApiClientException( 'local_state_invalid' );
		if ( $offer_page < 1 || $offer_page > 1000 || $history_page < 1 || $history_page > 1000 ||
			( null !== $locale && ! preg_match( '/^[A-Za-z]{2,8}(?:-[A-Za-z0-9]{1,8})*$/D', $locale ) ) ) {
			throw new ModaApiClientException( 'invalid_request' );
		}
		$query = array( 'offerPage' => $offer_page, 'historyPage' => $history_page );
		if ( null !== $locale ) $query['locale'] = $locale;
		$result = $this->promotionsExchange( $connection, '/v1/merchant/promotions?' .
			http_build_query( $query, '', '&', PHP_QUERY_RFC3986 ), 'GET' );
		if ( ! PromotionsResponseValidator::read( $result ) ||
			$result['offersPagination']['page'] > $offer_page || $result['history']['page'] > $history_page ) {
			throw new ModaApiClientException( 'remote_response_invalid', 200 );
		}
		return $result;
	}

	public function selectMerchantPromotion( array $connection, string $campaign_id, string $expected_revision ): array {
		if ( ! InstallationStore::isValidRecord( $connection ) ) throw new ModaApiClientException( 'local_state_invalid' );
		if ( ! preg_match( '/^[A-Za-z0-9_-]{1,128}$/D', $campaign_id ) ||
			! PromotionsResponseValidator::revision( $expected_revision ) ) throw new ModaApiClientException( 'invalid_request' );
		$result = $this->promotionsExchange( $connection, '/v1/merchant/promotions/selection', 'PUT', array(
			'campaignId' => $campaign_id, 'expectedRevision' => $expected_revision,
		) );
		if ( ! PromotionsResponseValidator::selected( $result ) || $result['selection']['campaignId'] !== $campaign_id ) {
			throw new ModaApiClientException( 'remote_response_invalid', 200 );
		}
		return $result;
	}

	private function promotionsExchange( array $connection, string $path, string $method, ?array $payload = null ): array {
		$body = null === $payload ? null : wp_json_encode( $payload );
		if ( null !== $payload && ( ! is_string( $body ) || strlen( $body ) > 4096 ) ) {
			throw new ModaApiClientException( 'invalid_request' );
		}
		$headers = self::installationHeaders( $connection );
		if ( null !== $body ) $headers['Content-Type'] = 'application/json';
		$timeout = 'PUT' === $method ? self::PROMOTION_SELECTION_TIMEOUT_SECONDS : self::PROMOTIONS_READ_TIMEOUT_SECONDS;
		$response = $this->request( $path, $method, $headers, $body, $timeout, 262145 );
		$status = wp_remote_retrieve_response_code( $response );
		if ( 401 === $status ) throw new ModaApiClientException( 'unauthorized', $status );
		if ( 400 === $status || 413 === $status ) throw new ModaApiClientException( 'invalid_request', $status );
		if ( in_array( $status, array( 403, 409, 422 ), true ) ) {
			$remote = null;
			try {
				$error = self::decodeErrorBody( $response )['error'] ?? null;
				if ( is_string( $error ) && in_array( $error, array( 'promotion_unavailable', 'promotion_revision_conflict',
					'promotion_selection_locked', 'promotion_not_eligible', 'promotion_exhausted', 'promotion_integrity_invalid' ), true ) ) {
					$remote = $error;
				}
			} catch ( ModaApiClientException $ignored ) { /* Never expose upstream error text. */ }
			throw new ModaApiClientException( 'remote_rejected', $status, $remote );
		}
		if ( 200 !== $status ) throw new ModaApiClientException( 'remote_unavailable', $status );
		try { return $this->jsonBody( $response, 262144 ); }
		catch ( ModaApiClientException $error ) { throw new ModaApiClientException( 'remote_response_invalid', $status ); }
	}
	/** API-022: authenticated, read-only and strictly filtered Woo usage-history read. */
	public function merchantUsageHistory( array $connection, array $filters ): array {
		if ( ! InstallationStore::isValidRecord( $connection ) ) throw new ModaApiClientException( 'local_state_invalid' );
		$unified = isset( $filters['chargeSource'] );
		foreach ( $filters as $key => $value ) {
			if ( ! is_string( $value ) ) throw new ModaApiClientException( 'invalid_request' );
			$valid = match ( $key ) {
				'view' => in_array( $value, $unified ? array( 'all', 'current', 'past' ) : array( 'current', 'past' ), true ),
				'chargeSource' => in_array( $value, array( 'ALL', 'LIFETIME_FREE_CREDITS', 'INCLUDED_PLAN_ALLOWANCE', 'PURCHASED_TOP_UP', 'PROMOTIONAL_CREDITS', 'UNATTRIBUTED' ), true ),
				'kind' => in_array( $value, array( 'ALL', 'RECOVERY_CONVERSATION' ), true ),
				'page' => 1 === preg_match( '/^[1-9][0-9]{0,3}$/D', $value ) && (int) $value <= 1000,
				'pageSize' => in_array( $value, array( '10', '25', '50', '100' ), true ),
				'periodId' => 1 === preg_match( '/^[A-Za-z0-9_-]{1,128}$/D', $value ),
				'periodCursor' => 1 === preg_match( '/^[A-Za-z0-9_-]{1,1024}$/D', $value ),
				default => false,
			};
			if ( ! $valid ) throw new ModaApiClientException( 'invalid_request' );
		}
		if ( $unified ) {
			$filters += array( 'view' => 'all', 'kind' => 'RECOVERY_CONVERSATION' );
			if ( 'RECOVERY_CONVERSATION' !== $filters['kind'] ||
				( 'all' === $filters['view'] && ( isset( $filters['periodId'] ) || isset( $filters['periodCursor'] ) ) ) ) {
				throw new ModaApiClientException( 'invalid_request' );
			}
			// Do not silently fall back to period-only v1/v2 totals for a unified request.
			return $this->readMerchantUsageHistory( $connection, array_merge( $filters, array( 'responseVersion' => '3' ) ) );
		}
		// Request proof-based per-event attribution without exposing version selection
		// to the WordPress browser route. Older hosted APIs reject the new parameter.
		try {
			return $this->readMerchantUsageHistory( $connection, array_merge( $filters, array( 'responseVersion' => '2' ) ) );
		} catch ( ModaApiClientException $error ) {
			if ( 'invalid_request' !== $error->getMessage() || 400 !== $error->http_status ) throw $error;
			// Version negotiation only: retry once using the unchanged, strict v1
			// projection. Invalid cursors/periods, outages and auth errors NEVER fall back.
			if ( function_exists( 'wc_get_logger' ) ) {
				try {
					wc_get_logger()->warning( 'Usage history v2 was rejected; using legacy v1 without charge attribution.', array( 'source' => 'moda-interact' ) );
				} catch ( \Throwable $logging_error ) {
					// Telemetry failure must not prevent a compatible read-only fallback.
				}
			}
			return $this->readMerchantUsageHistory( $connection, $filters );
		}
	}

	/** One bounded hosted read with strict version/selection checks. */
	private function readMerchantUsageHistory( array $connection, array $filters ): array {
		$path = '/v1/merchant/usage-history' . ( $filters ? '?' . http_build_query( $filters, '', '&', PHP_QUERY_RFC3986 ) : '' );
		$response = $this->request( $path, 'GET', self::installationHeaders( $connection ), null, self::DEFAULT_TIMEOUT_SECONDS, 262145 );
		$status = wp_remote_retrieve_response_code( $response );
		if ( 401 === $status ) throw new ModaApiClientException( 'unauthorized', $status );
		if ( 403 === $status ) throw new ModaApiClientException( 'permission_denied', $status );
		if ( in_array( $status, array( 400, 409 ), true ) ) {
			try { $error = self::decodeErrorBody( $response )['error'] ?? null; }
			catch ( ModaApiClientException $exception ) { $error = null; }
			if ( in_array( $error, array( 'invalid_cursor', 'usage_history_invalid_cursor', 'usage_history_cursor_invalid' ), true ) ) {
				throw new ModaApiClientException( 'invalid_cursor', $status );
			}
			if ( in_array( $error, array( 'invalid_period', 'usage_history_invalid_period', 'usage_history_period_invalid' ), true ) ) {
				throw new ModaApiClientException( 'invalid_period', $status );
			}
			throw new ModaApiClientException( 400 === $status ? 'invalid_request' : 'tenant_conflict', $status );
		}
		if ( 200 !== $status ) throw new ModaApiClientException( 'remote_unavailable', $status );
		try { $payload = $this->jsonBody( $response, 262144 ); }
		catch ( ModaApiClientException $exception ) { throw new ModaApiClientException( 'remote_response_invalid', $status ); }
		if ( ! UsageHistoryResponseValidator::isValid( $payload ) ||
			$payload['schemaVersion'] !== (int) ( $filters['responseVersion'] ?? '1' ) ||
			$payload['usageView'] !== ( $filters['view'] ?? 'current' ) ||
			$payload['usagePagination']['page'] !== (int) ( $filters['page'] ?? '1' ) ||
			$payload['usagePagination']['pageSize'] !== (int) ( $filters['pageSize'] ?? '10' ) ) {
			throw new ModaApiClientException( 'remote_response_invalid', $status );
		}
		if ( isset( $filters['chargeSource'] ) && 'ALL' !== $filters['chargeSource'] ) {
			foreach ( $payload['usageEvents'] as $event ) {
				if ( $event['chargedAgainst'] !== $filters['chargeSource'] )
					throw new ModaApiClientException( 'remote_response_invalid', $status );
			}
		}
		return $payload;
	}

	public function billingPresentation( array $connection ): array {
		$payload = $this->billingRequest(
			$connection,
			'/v1/billing',
			'GET',
			null,
			null,
			self::BILLING_READ_TIMEOUT_SECONDS,
			true
		);
		if ( ! BillingResponseValidator::isPresentation( $payload ) ) {
			throw new ModaApiClientException( 'remote_response_invalid', 200 );
		}
		return $payload;
	}

	public function billingPlans( array $connection, ?string $locale = null ): array {
		$path = '/v1/billing/plans';
		if ( null !== $locale && '' !== $locale ) {
			$path .= '?locale=' . rawurlencode( $locale );
		}
		$payload = $this->billingRequest( $connection, $path, 'GET' );
		if ( ! BillingResponseValidator::isPlanCatalogue( $payload ) ) {
			throw new ModaApiClientException( 'remote_response_invalid', 200 );
		}
		return $payload;
	}

	/** API-006 provider-scoped read; never submit a refund or return an unchecked provider URL. */
	public function billingPurchaseHistory( array $connection, string $filter, int $page, int $page_size ): array {
		if ( ! InstallationStore::isValidRecord( $connection ) ) throw new ModaApiClientException( 'local_state_invalid' );
		$path = '/v1/billing/recovery-credit-purchases?' . http_build_query( array(
			'filter' => $filter, 'page' => $page, 'pageSize' => $page_size,
		), '', '&', PHP_QUERY_RFC3986 );
		$response = $this->request( $path, 'GET', self::installationHeaders( $connection ), null, self::DEFAULT_TIMEOUT_SECONDS, 65537 );
		$status = wp_remote_retrieve_response_code( $response );
		if ( 401 === $status ) throw new ModaApiClientException( 'unauthorized', 401 );
		if ( 200 !== $status ) throw new ModaApiClientException( 409 === $status ? 'remote_rejected' : 'remote_unavailable', $status, self::billingErrorCode( $response ) );
		try {
			$payload = $this->jsonBody( $response, 65536 );
		} catch ( ModaApiClientException $error ) {
			throw new ModaApiClientException( 'remote_response_invalid', 200 );
		}
		if ( ! BillingPurchaseHistoryResponseValidator::history( $payload ) ||
			$payload['filter'] !== $filter || $payload['pageSize'] !== $page_size ) {
			throw new ModaApiClientException( 'remote_response_invalid', 200 );
		}
		return $payload;
	}

	public function createSubscription( array $connection, string $plan_id, string $action_id ): array {
		return $this->recurringCommand( $connection, '/v1/billing/subscription', 'POST', $plan_id, $action_id );
	}

	public function switchSubscription( array $connection, string $plan_id, string $action_id ): array {
		return $this->recurringCommand( $connection, '/v1/billing/subscription/switch', 'POST', $plan_id, $action_id );
	}

	public function cancelSubscription( array $connection, string $action_id ): array {
		$payload = $this->billingRequest( $connection, '/v1/billing/subscription', 'DELETE', null, $action_id, self::BILLING_COMMAND_TIMEOUT_SECONDS );
		if ( ! BillingResponseValidator::isCancellation( $payload ) ) {
			throw new ModaApiClientException( 'remote_response_invalid', 200 );
		}
		return array_intersect_key( $payload, array_flip( array( 'schemaVersion', 'operationId', 'state', 'confirmationUrl' ) ) );
	}
	public function purchaseRecoveryCredits( array $connection, string $usage_event_id, string $action_id ): array {
		$payload = $this->billingRequest( $connection, '/v1/billing/recovery-credit-purchases', 'POST', array( 'merchantPricingUsageEventId' => $usage_event_id ), $action_id, self::BILLING_COMMAND_TIMEOUT_SECONDS );
		if ( ! BillingResponseValidator::isRecoveryCreditPurchase( $payload ) ) {
			throw new ModaApiClientException( 'remote_response_invalid', 200 );
		}
		return array_intersect_key( $payload, array_flip( array( 'schemaVersion', 'purchaseId', 'operationId', 'state', 'confirmationUrl', 'confirmationOrigin' ) ) );
	}

	public function recoveryCreditCheckout( array $connection, string $purchase_id, bool $cancel ): array {
		$payload = $this->billingRequest(
			$connection,
			'/v1/billing/recovery-credit-purchases/checkout',
			$cancel ? 'DELETE' : 'POST',
			array( 'purchaseId' => $purchase_id ),
			null,
			self::BILLING_COMMAND_TIMEOUT_SECONDS
		);
		if ( ! BillingResponseValidator::isStripeCheckout( $payload ) || $payload['purchaseId'] !== $purchase_id ||
			( $cancel && 'OPEN' === $payload['state'] ) ) {
			throw new ModaApiClientException( 'remote_response_invalid', 200 );
		}
		return $payload;
	}

	/** WooCommerce read-only consent: the browser receives a bounded native approval URL only. */
	public function beginRestReadAuthorization( array $connection, ?string $admin_locale = null ): array {
		$payload = $this->restReadRequest( $connection, '/v1/woocommerce/read-authorizations', 'POST', 201, $admin_locale );
		if ( ! RestReadResponseValidator::start( $payload, $connection['canonicalSiteUrl'], $this->configuration->mode ) ) {
			throw new ModaApiClientException( 'remote_response_invalid', 201 );
		}
		return $payload;
	}

	public function restReadAuthorizationStatus( array $connection ): array {
		$payload = $this->restReadRequest( $connection, '/v1/woocommerce/read-authorization', 'GET', 200 );
		if ( ! RestReadResponseValidator::status( $payload ) ) {
			throw new ModaApiClientException( 'remote_response_invalid', 200 );
		}
		return $payload;
	}

	public function revokeRestReadAuthorization( array $connection ): array {
		$payload = $this->restReadRequest( $connection, '/v1/woocommerce/read-authorization', 'DELETE', 200 );
		if ( ! RestReadResponseValidator::revoked( $payload ) ) {
			throw new ModaApiClientException( 'remote_response_invalid', 200 );
		}
		return $payload;
	}

	private function restReadRequest( array $connection, string $path, string $method, int $expected_status, ?string $admin_locale = null ): array {
		if ( ! InstallationStore::isValidRecord( $connection ) ) {
			throw new ModaApiClientException( 'local_state_invalid' );
		}
		$headers = self::installationHeaders( $connection );
		if ( null !== $admin_locale ) {
			$headers['X-Moda-Admin-Locale'] = $admin_locale;
		}
		$response = $this->request( $path, $method, $headers );
		$status = wp_remote_retrieve_response_code( $response );
		if ( 401 === $status ) {
			throw new ModaApiClientException( 'unauthorized', $status );
		}
		if ( 409 === $status ) {
			throw new ModaApiClientException( 'tenant_conflict', $status );
		}
		if ( $expected_status !== $status ) {
			throw new ModaApiClientException( 'remote_unavailable', $status );
		}
		try {
			return $this->jsonBody( $response );
		} catch ( ModaApiClientException $error ) {
			throw new ModaApiClientException( 'remote_response_invalid', $status );
		}
	}

	private function recurringCommand( array $connection, string $path, string $method, string $plan_id, string $action_id ): array {
		$payload = $this->billingRequest( $connection, $path, $method, array( 'merchantPricingPlanId' => $plan_id ), $action_id, self::BILLING_COMMAND_TIMEOUT_SECONDS );
		if ( ! BillingResponseValidator::isConfirmation( $payload ) ) {
			throw new ModaApiClientException( 'remote_response_invalid', 200 );
		}
		return array_intersect_key( $payload, array_flip( array( 'schemaVersion', 'operationId', 'state', 'confirmationUrl', 'confirmationOrigin' ) ) );
	}

	private function billingRequest(
		array $connection,
		string $path,
		string $method,
		?array $payload = null,
		?string $action_id = null,
		int $timeout = self::DEFAULT_TIMEOUT_SECONDS,
		bool $include_checkout_actions = false
	): array {
		if ( ! InstallationStore::isValidRecord( $connection ) ) {
			throw new ModaApiClientException( 'local_state_invalid' );
		}
		$headers = array(
			'X-Moda-Installation-Id' => $connection['installationId'],
			'Authorization' => 'Bearer ' . $connection['credential'],
		);
		if ( $include_checkout_actions ) {
			$headers['X-Moda-Billing-Checkout-Actions'] = '1';
		}
		$body = null;
		if ( null !== $payload ) {
			$body = wp_json_encode( $payload );
			if ( ! is_string( $body ) || strlen( $body ) > 8192 ) {
				throw new ModaApiClientException( 'remote_unavailable' );
			}
			$headers['Content-Type'] = 'application/json';
		}
		if ( null !== $action_id ) {
			$headers['Idempotency-Key'] = $action_id;
		}
		$response = $this->request( $path, $method, $headers, $body, $timeout );
		$status = wp_remote_retrieve_response_code( $response );
		if ( 401 === $status ) {
			throw new ModaApiClientException( 'unauthorized', $status );
		}
		$expected = 'GET' === $method ? array( 200 ) : ( 'DELETE' === $method ? array( 200 ) : array( 200, 202 ) );
		if ( ! in_array( $status, $expected, true ) ) {
			throw new ModaApiClientException(
				400 <= $status && $status < 500 ? 'remote_rejected' : 'remote_unavailable',
				$status,
				self::billingErrorCode( $response )
			);
		}
		try {
			return $this->jsonBody( $response );
		} catch ( ModaApiClientException $error ) {
			throw new ModaApiClientException( 'remote_response_invalid', $status );
		}
	}

	/** API-004: context-only update; never modifies installation, billing or credentials. */
	public function putMerchantStoreContext( array $connection, array $snapshot ): void {
		if ( ! InstallationStore::isValidRecord( $connection ) ||
			! self::hasExactKeys( $snapshot, array( 'schemaVersion', 'storeLocale', 'languageTag', 'timeZone', 'countryCode' ) ) ||
			1 !== $snapshot['schemaVersion'] ) {
			throw new ModaApiClientException( 'local_state_invalid' );
		}
		$body = wp_json_encode( $snapshot );
		if ( ! is_string( $body ) || strlen( $body ) > 2048 ) {
			throw new ModaApiClientException( 'remote_rejected' );
		}
		$response = $this->request(
			'/v1/merchant/store-context',
			'PUT',
			array(
				'Content-Type'           => 'application/json',
				'X-Moda-Installation-Id' => $connection['installationId'],
				'Authorization'         => 'Bearer ' . $connection['credential'],
			),
			$body
		);
		$status = wp_remote_retrieve_response_code( $response );
		if ( 401 === $status ) {
			throw new ModaApiClientException( 'unauthorized', $status );
		}
		if ( 409 === $status ) {
			throw new ModaApiClientException( 'tenant_conflict', $status );
		}
		if ( 400 === $status || 413 === $status ) {
			throw new ModaApiClientException( 'remote_rejected', $status );
		}
		if ( 204 !== $status ) {
			throw new ModaApiClientException( 'remote_unavailable', $status );
		}
		if ( '' !== wp_remote_retrieve_body( $response ) ) {
			throw new ModaApiClientException( 'remote_response_invalid', $status );
		}
	}

	/** API-005: read the canonical localized catalogue for this installation only. */
	public function merchantStoreCategories( array $connection, string $locale ): array {
		if ( ! InstallationStore::isValidRecord( $connection ) ||
			! preg_match( '/^[A-Za-z]{2,8}(?:[-_][A-Za-z0-9]{2,8})*$/D', $locale ) || strlen( $locale ) > 64 ) {
			throw new ModaApiClientException( 'local_state_invalid' );
		}
		$response = $this->request(
			'/v1/merchant/store-categories?locale=' . rawurlencode( $locale ),
			'GET',
			self::installationHeaders( $connection ),
			null,
			self::DEFAULT_TIMEOUT_SECONDS,
			2097153
		);
		$status = wp_remote_retrieve_response_code( $response );
		self::assertCategoryStatus( $status );
		if ( 200 !== $status ) {
			throw new ModaApiClientException( 'remote_unavailable', $status );
		}
		try {
			$payload = $this->jsonBody( $response, 2097152 );
		} catch ( ModaApiClientException $error ) {
			throw new ModaApiClientException( 'remote_response_invalid', $status );
		}
		if ( ! StoreCategoryContracts::isRead( $payload ) ) {
			throw new ModaApiClientException( 'remote_response_invalid', $status );
		}
		return $payload;
	}

	/** API-006: explicit generation-checked publication; no implicit category defaults. */
	public function selectMerchantStoreCategory( array $connection, array $selection ): array {
		if ( ! InstallationStore::isValidRecord( $connection ) ||
			! self::hasExactKeys( $selection, array( 'schemaVersion', 'categoryId', 'selectedMappingIds', 'expectedPendingSelectionGeneration' ) ) ||
			1 !== $selection['schemaVersion'] ||
			! self::categoryId( $selection['categoryId'] ) ||
			! is_array( $selection['selectedMappingIds'] ) || ! array_is_list( $selection['selectedMappingIds'] ) ||
			count( $selection['selectedMappingIds'] ) > 50 ||
			count( $selection['selectedMappingIds'] ) !== count( array_unique( $selection['selectedMappingIds'] ) ) ||
			! is_int( $selection['expectedPendingSelectionGeneration'] ) ||
			$selection['expectedPendingSelectionGeneration'] < 0 ||
			$selection['expectedPendingSelectionGeneration'] > 9007199254740990 ) {
			throw new ModaApiClientException( 'remote_rejected' );
		}
		foreach ( $selection['selectedMappingIds'] as $id ) {
			if ( ! self::categoryId( $id ) ) {
				throw new ModaApiClientException( 'remote_rejected' );
			}
		}
		$body = wp_json_encode( $selection );
		if ( ! is_string( $body ) || strlen( $body ) > 4096 ) {
			throw new ModaApiClientException( 'remote_rejected' );
		}
		$response = $this->request(
			'/v1/merchant/store-category',
			'POST',
			array_merge( array( 'Content-Type' => 'application/json' ), self::installationHeaders( $connection ) ),
			$body,
			self::CATEGORY_SELECTION_TIMEOUT_SECONDS
		);
		$status = wp_remote_retrieve_response_code( $response );
		self::assertCategoryStatus( $status );
		if ( 422 === $status ) {
			throw new ModaApiClientException( 'category_unavailable', $status );
		}
		if ( 400 === $status || 413 === $status ) {
			throw new ModaApiClientException( 'remote_rejected', $status );
		}
		if ( 200 !== $status ) {
			throw new ModaApiClientException( 'remote_unavailable', $status );
		}
		try {
			$payload = $this->jsonBody( $response );
		} catch ( ModaApiClientException $error ) {
			throw new ModaApiClientException( 'remote_response_invalid', $status );
		}
		if ( ! StoreCategoryContracts::isSelection( $payload ) || $payload['activeCategoryId'] !== $selection['categoryId'] ||
			$payload['pendingSelectionGeneration'] <= $selection['expectedPendingSelectionGeneration'] ) {
			throw new ModaApiClientException( 'remote_response_invalid', $status );
		}
		return $payload;
	}

	/** Woo merchant discount configuration, never a provider coupon REST proxy. */
	public function merchantDiscountOffers( array $connection, ?array $update = null ): array {
		if ( ! InstallationStore::isValidRecord( $connection ) ||
			( null !== $update && ! DiscountOffersContracts::update( $update ) ) ) {
			throw new ModaApiClientException( 'invalid_request' );
		}
		$body = null === $update ? null : wp_json_encode( $update );
		if ( null !== $update && ( ! is_string( $body ) || strlen( $body ) > 8192 ) ) {
			throw new ModaApiClientException( 'invalid_request' );
		}
		$headers = self::installationHeaders( $connection );
		if ( null !== $body ) $headers['Content-Type'] = 'application/json';
		$response = $this->request( '/v1/merchant/discount-offers',
			null === $body ? 'GET' : 'PUT', $headers, $body );
		$this->checkDiscountStatus( $response );
		$payload = $this->jsonBody( $response, 8192 );
		if ( ! DiscountOffersContracts::offers( $payload ) ) throw new ModaApiClientException( 'remote_response_invalid' );
		return $payload;
	}

	public function merchantDiscountCatalogue( array $connection, array $query ): array {
		if ( ! InstallationStore::isValidRecord( $connection ) ||
			array_diff( array_keys( $query ), array( 'limit', 'cursor', 'search' ) ) ||
			! isset( $query['limit'] ) || ! is_int( $query['limit'] ) || $query['limit'] < 1 || $query['limit'] > 25 ||
			( isset( $query['cursor'] ) && ! DiscountOffersContracts::id( $query['cursor'] ) ) ||
			( isset( $query['search'] ) && ( ! is_string( $query['search'] ) || strlen( $query['search'] ) > 80 ) ) ) {
			throw new ModaApiClientException( 'invalid_request' );
		}
		$path = '/v1/merchant/discount-catalogue?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
		$response = $this->request( $path, 'GET', self::installationHeaders( $connection ), null,
			self::DEFAULT_TIMEOUT_SECONDS, 262145 );
		$this->checkDiscountStatus( $response );
		$payload = $this->jsonBody( $response, 262144 );
		if ( ! DiscountOffersContracts::catalogue( $payload ) ) throw new ModaApiClientException( 'remote_response_invalid' );
		return $payload;
	}

	private function checkDiscountStatus( mixed $response ): void {
		$status = wp_remote_retrieve_response_code( $response );
		if ( 200 === $status ) return;
		if ( 401 === $status ) throw new ModaApiClientException( 'unauthorized', $status );
		if ( 400 === $status || 413 === $status ) throw new ModaApiClientException( 'invalid_request', $status );
		if ( 422 === $status || 409 === $status || 503 === $status ) {
			try { $code = self::decodeErrorBody( $response )['error'] ?? ''; }
			catch ( ModaApiClientException $error ) { $code = ''; }
			if ( in_array( $code, array( 'catalogue_not_current', 'selected_coupon_not_found',
				'selection_required', 'selection_limit_exceeded', 'offers_conflict' ), true ) ) {
				throw new ModaApiClientException( $code, $status );
			}
		}
		throw new ModaApiClientException( 'remote_unavailable', $status );
	}

	private static function categoryId( mixed $id ): bool {
		return is_string( $id ) && strlen( $id ) <= 128 && 1 === preg_match( '/^[A-Za-z0-9_-]+$/D', $id );
	}

	/** API-005: privileged Woo merchant status; Shop is derived by the hosted installation. */
	public function merchantRecoverySelectionStatus( array $connection, string $phone ): array {
		if ( ! RecoverySelectionContracts::phone( $phone ) ) throw new ModaApiClientException( 'invalid_request', 400 );
		return $this->recoverySelectionRequest( $connection, 'GET', $phone, null );
	}

	public function merchantRecoverySelectionCommand( array $connection, array $input ): array {
		if ( ! RecoverySelectionContracts::command( $input ) ) throw new ModaApiClientException( 'invalid_request', 400 );
		return $this->recoverySelectionRequest( $connection, 'POST', null, $input );
	}

	/** The assertion header is generated here, never copied from the WordPress request. */
	private function recoverySelectionRequest( array $connection, string $method, ?string $phone, ?array $input ): array {
		if ( ! InstallationStore::isValidRecord( $connection ) ) throw new ModaApiClientException( 'local_state_invalid' );
		$path = '/v1/woocommerce/customer-recovery-selection';
		if ( null !== $phone ) $path .= '?canonicalPhone=' . rawurlencode( $phone );
		$body = null === $input ? null : wp_json_encode( $input );
		if ( null !== $input && ( ! is_string( $body ) || strlen( $body ) > 2048 ) ) {
			throw new ModaApiClientException( 'invalid_request', 400 );
		}
		$headers = array_merge( self::installationHeaders( $connection ), array(
			'X-Moda-WP-Admin-Verified' => '1', 'Cache-Control' => 'no-store',
		) );
		if ( null !== $body ) $headers['Content-Type'] = 'application/json';
		$response = $this->request( $path, $method, $headers, $body, self::DEFAULT_TIMEOUT_SECONDS, 4097 );
		$status = wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status ) {
			$errors = array( 400 => 'invalid_request', 401 => 'unauthorized',
				403 => 'admin_authorization_required', 404 => 'customer_phone_not_found',
				413 => 'request_too_large', 503 => 'selection_unavailable' );
			if ( 409 === $status ) {
				try { $code = self::decodeErrorBody( $response )['error'] ?? null; }
				catch ( ModaApiClientException $error ) { $code = null; }
				$allowed = array( 'ambiguous_customer_phone', 'stale_no_contact_revision',
					'customer_consent_required', 'customer_stop_authoritative' );
				throw new ModaApiClientException( in_array( $code, $allowed, true ) ? $code : 'selection_unavailable',
					in_array( $code, $allowed, true ) ? 409 : 503 );
			}
			throw new ModaApiClientException( $errors[ $status ] ?? 'selection_unavailable', isset( $errors[ $status ] ) ? $status : 503 );
		}
		try { $payload = $this->jsonBody( $response, 4096 ); }
		catch ( ModaApiClientException $error ) { throw new ModaApiClientException( 'remote_response_invalid', 502 ); }
		if ( ! RecoverySelectionContracts::status( $payload, 'POST' === $method ) ) {
			throw new ModaApiClientException( 'remote_response_invalid', 502 );
		}
		return $payload;
	}

	/** API-020: installation-scoped Support history and two-way commands. */
	public function merchantSupportHistory( array $connection, int $page, int $page_size, ?string $view = null ): array {
		if ( ! InstallationStore::isValidRecord( $connection ) || $page < 1 || $page > 999999 ||
			! in_array( $page_size, array( 10, 25, 50 ), true ) ||
			( null !== $view && ! SupportResponseValidator::view( $view ) ) ) {
			throw new ModaApiClientException( 'invalid_request' );
		}
		$path = '/v1/merchant/support/messages?page=' . $page . '&pageSize=' . $page_size;
		if ( null !== $view ) $path .= '&view=' . rawurlencode( $view );
		$payload = $this->supportRequest( $connection, $path, 'GET', null, array( 200 ), 262144 );
		if ( ! SupportResponseValidator::history( $payload, $page, $page_size ) ) {
			throw new ModaApiClientException( 'remote_response_invalid', 200 );
		}
		return $payload;
	}

	public function merchantSupportCompose( array $connection, array $input ): array {
		if ( ! SupportResponseValidator::composeInput( $input ) ) {
			throw new ModaApiClientException( 'invalid_request' );
		}
		$body = wp_json_encode( $input );
		if ( ! is_string( $body ) || strlen( $body ) > 32768 ) {
			throw new ModaApiClientException( 'invalid_request' );
		}
		$payload = $this->supportRequest( $connection, '/v1/merchant/support/messages', 'POST', $body, array( 200, 201 ) );
		if ( ! SupportResponseValidator::composeReceipt( $payload ) ) {
			throw new ModaApiClientException( 'remote_response_invalid' );
		}
		return $payload;
	}

	public function merchantSupportMarkRead( array $connection, string $message_id ): array {
		if ( ! SupportResponseValidator::messageId( $message_id ) ) {
			throw new ModaApiClientException( 'invalid_request' );
		}
		$payload = $this->supportRequest( $connection, '/v1/merchant/support/messages/' . rawurlencode( $message_id ) . '/read',
			'POST', null, array( 200 ) );
		if ( ! SupportResponseValidator::readReceipt( $payload, $message_id ) ) {
			throw new ModaApiClientException( 'remote_response_invalid', 200 );
		}
		return $payload;
	}

	public function merchantSupportArchiveReadUpdates( array $connection ): array {
		$payload = $this->supportRequest( $connection, '/v1/merchant/support/messages/archive-read', 'POST', null, array( 200 ) );
		if ( ! SupportResponseValidator::archiveReceipt( $payload ) ) {
			throw new ModaApiClientException( 'remote_response_invalid', 200 );
		}
		return $payload;
	}

	public function merchantSupportTranslation( array $connection, string $message_id, string $language ): array {
		if ( ! SupportResponseValidator::messageId( $message_id ) || ! SupportResponseValidator::translationLanguage( $language ) ) {
			throw new ModaApiClientException( 'invalid_request' );
		}
		$path = '/v1/merchant/support/messages/' . rawurlencode( $message_id ) . '/translation?targetLanguage=' . rawurlencode( $language );
		$payload = $this->supportRequest( $connection, $path, 'POST', null, array( 200 ), 32768, 8 );
		if ( ! SupportResponseValidator::translationReceipt( $payload, $message_id ) ) {
			throw new ModaApiClientException( 'remote_response_invalid', 200 );
		}
		return $payload;
	}

	private function supportRequest( array $connection, string $path, string $method, ?string $body, array $success, int $max_response = 8192, int $timeout = self::DEFAULT_TIMEOUT_SECONDS ): array {
		if ( ! InstallationStore::isValidRecord( $connection ) ) {
			throw new ModaApiClientException( 'local_state_invalid' );
		}
		$headers = self::installationHeaders( $connection );
		if ( null !== $body ) $headers['Content-Type'] = 'application/json';
		$response = $this->request( $path, $method, $headers, $body, $timeout, $max_response + 1 );
		$status = wp_remote_retrieve_response_code( $response );
		if ( 401 === $status ) throw new ModaApiClientException( 'unauthorized', $status );
		if ( 403 === $status ) throw new ModaApiClientException( 'support_unavailable', $status );
		if ( 404 === $status ) throw new ModaApiClientException( 'not_found', $status );
		if ( 409 === $status ) throw new ModaApiClientException( 'idempotency_conflict', $status );
		if ( 400 === $status || 413 === $status ) throw new ModaApiClientException( 'invalid_request', $status );
		if ( ! in_array( $status, $success, true ) ) throw new ModaApiClientException( 'remote_unavailable', $status );
		try { return $this->jsonBody( $response, $max_response ); }
		catch ( ModaApiClientException $error ) { throw new ModaApiClientException( 'remote_response_invalid', $status ); }
	}

	private static function installationHeaders( array $connection ): array {
		return array(
			'X-Moda-Installation-Id' => $connection['installationId'],
			'Authorization' => 'Bearer ' . $connection['credential'],
		);
	}

	private static function assertCategoryStatus( int $status ): void {
		if ( 401 === $status ) {
			throw new ModaApiClientException( 'unauthorized', $status );
		}
		if ( 409 === $status ) {
			throw new ModaApiClientException( 'tenant_conflict', $status );
		}
	}

	/** Non-secret, configured upload-intent destination for an opt-in local trace. */
	public function knowledgeUploadIntentEndpointForDiagnostics(): string {
		return $this->configuration->base_url . '/v1/merchant/merchant-knowledge/upload-intents';
	}

	/** API-014..017 hosted operations; installation auth is never supplied by browser input. */
	public function merchantKnowledgeExchange( array $connection, string $path, string $method, ?array $data = null, ?int $checkout_timeout = null ): array {
		if ( ! InstallationStore::isValidRecord( $connection ) ) throw new ModaApiClientException( 'local_state_invalid' );
		$paths = array(
			'/v1/merchant/feature-preferences' => array( 'GET', 'PUT' ),
			'/v1/merchant/merchant-knowledge' => array( 'GET' ),
			'/v1/merchant/merchant-knowledge/sources' => array( 'POST' ),
			'/v1/merchant/merchant-knowledge/order' => array( 'PUT' ),
			'/v1/merchant/merchant-knowledge/upload-intents' => array( 'POST' ),
			'/v1/merchant/merchant-knowledge/upload-finalize' => array( 'POST' ),
		);
		$valid = isset( $paths[ $path ] ) && in_array( $method, $paths[ $path ], true );
		if ( ! $valid && preg_match( '#^/v1/merchant/merchant-knowledge/sources/[A-Za-z0-9_-]{1,128}(/refresh)?$#D', $path ) ) {
			$valid = str_ends_with( $path, '/refresh' ) ? 'POST' === $method : in_array( $method, array( 'PATCH', 'DELETE' ), true );
		}
		if ( ! $valid && preg_match( '#^/v1/merchant/merchant-knowledge/uploads/[A-Za-z0-9_-]{1,128}(/reprocess)?$#D', $path ) ) {
			$valid = str_ends_with( $path, '/reprocess' ) ? 'POST' === $method : 'PATCH' === $method;
		}
		if ( ! $valid && preg_match( '#^/v1/merchant/merchant-knowledge\?afterPosition=(0|[1-9][0-9]{0,9})$#D', $path ) ) {
			$valid = 'GET' === $method && (int) substr( $path, strlen( '/v1/merchant/merchant-knowledge?afterPosition=' ) ) <= 2147483647;
		}
		if ( ! $valid || ( 'GET' === $method && null !== $data ) ||
			( 'GET' !== $method && null === $data && ! str_ends_with( $path, '/reprocess' ) ) ) {
			throw new ModaApiClientException( 'invalid_request' );
		}
		$body = null === $data ? null : wp_json_encode( $data );
		$max_request = str_contains( $path, 'upload-' ) || str_contains( $path, '/uploads/' ) ? 4096 : 65536;
		if ( null !== $data && ( ! is_string( $body ) || strlen( $body ) > $max_request ) ) throw new ModaApiClientException( 'invalid_request' );
		$headers = self::installationHeaders( $connection );
		if ( null !== $body ) $headers['Content-Type'] = 'application/json';
		$timeout = str_starts_with( $path, '/v1/merchant/merchant-knowledge' )
			? self::KNOWLEDGE_TIMEOUT_SECONDS : self::DEFAULT_TIMEOUT_SECONDS;
		if ( '/v1/merchant/feature-preferences' === $path && 'PUT' === $method ) {
			$timeout = self::FEATURE_PREFERENCES_WRITE_TIMEOUT_SECONDS;
		}
		if ( '/v1/merchant/feature-preferences' === $path && 'GET' === $method &&
			null !== $checkout_timeout ) {
			$timeout = max( 1, min( self::DEFAULT_TIMEOUT_SECONDS, $checkout_timeout ) );
		}
		$response = $this->request( $path, $method, $headers, $body, $timeout, 262145 );
		$status = wp_remote_retrieve_response_code( $response );
		if ( 401 === $status ) throw new ModaApiClientException( 'unauthorized', $status );
		if ( in_array( $status, array( 400, 403, 404, 409, 413 ), true ) ) {
			$codes = array( 'invalid_request', 'request_too_large', 'feature_preferences_conflict',
				'feature_preferences_denied', 'feature_preferences_unavailable', 'feature_preferences_integrity_invalid',
				'merchant_knowledge_integrity_invalid', 'merchant_knowledge_unavailable', 'merchant_knowledge_denied',
				'merchant_knowledge_source_not_found', 'merchant_knowledge_conflict', 'knowledge_upload_denied',
				'knowledge_upload_conflict', 'knowledge_upload_expired', 'knowledge_upload_not_found',
				'knowledge_upload_integrity_mismatch', 'knowledge_upload_unavailable' );
			try { $error = self::decodeErrorBody( $response )['error'] ?? null; }
			catch ( ModaApiClientException $exception ) { $error = null; }
			throw new ModaApiClientException( 'remote_rejected', $status,
				is_string( $error ) && in_array( $error, $codes, true ) ? $error : null );
		}
		if ( ! in_array( $status, array( 200, 201 ), true ) ) throw new ModaApiClientException( 'remote_unavailable', $status );
		try { return $this->jsonBody( $response, 262144 ); }
		catch ( ModaApiClientException $error ) { throw new ModaApiClientException( 'remote_response_invalid', $status ); }
	}

	private function request( string $path, string $method, array $headers, ?string $body = null, int $timeout = self::DEFAULT_TIMEOUT_SECONDS, int $response_limit = 8193 ): mixed {
		$url = $this->configuration->base_url . $path;
		$args = array(
			'method'              => $method,
			'timeout'             => $timeout,
			'redirection'         => 0,
			'blocking'            => true,
			'headers'             => array_merge( array( 'Accept' => 'application/json' ), $headers ),
			'cookies'             => array(),
			'sslverify'           => true,
			'reject_unsafe_urls'  => ModaApiConfiguration::MODE_PUBLIC === $this->configuration->mode,
			'limit_response_size' => $response_limit,
		);
		if ( null !== $this->configuration->ca_bundle ) {
			$args['sslcertificates'] = $this->configuration->ca_bundle;
		}
		if ( null !== $body ) {
			$args['body'] = $body;
		}
		$response = ( $this->transport )( $url, $args );
		if ( function_exists( 'is_wp_error' ) && is_wp_error( $response ) ) {
			// Retain the real WordPress transport error. The consent diagnostic sink
			// redacts and bounds these fields before writing to WooCommerce logs.
			$code = method_exists( $response, 'get_error_code' ) ? $response->get_error_code() : null;
			$message = method_exists( $response, 'get_error_message' ) ? $response->get_error_message() : null;
			throw new ModaApiClientException( 'remote_unavailable', null, null,
				is_string( $code ) ? $code : null, is_string( $message ) ? $message : null );
		}
		if ( ! is_array( $response ) ) {
			throw new ModaApiClientException( 'remote_unavailable' );
		}
		return $response;
	}

	private function jsonBody( mixed $response, int $max_bytes = 8192 ): array {
		$content_type = (string) wp_remote_retrieve_header( $response, 'content-type' );
		$body         = wp_remote_retrieve_body( $response );
		if ( ! preg_match( '#^application/json(?:\s*;|$)#i', trim( $content_type ) ) || ! is_string( $body ) || strlen( $body ) > $max_bytes ) {
			throw new ModaApiClientException( 'remote_unavailable' );
		}
		$payload = json_decode( $body, true );
		return is_array( $payload ) && ! array_is_list( $payload ) ? $payload : array();
	}

	private static function hasExactKeys( array $payload, array $expected ): bool {
		$actual = array_keys( $payload );
		sort( $actual );
		sort( $expected );
		return $actual === $expected;
	}

	private static function billingErrorCode( mixed $response ): ?string {
		try {
			$payload = self::decodeErrorBody( $response );
		} catch ( ModaApiClientException $error ) {
			return null;
		}
		$codes = array(
			'invalid_request', 'invalid_idempotency_key', 'request_too_large', 'unauthorized',
			'billing_provider_unavailable', 'billing_shop_invalid', 'billing_not_initialized',
			'billing_subscription_invalid', 'billing_plan_unavailable', 'billing_plan_materialization_invalid',
			'billing_plan_materialization_conflict', 'billing_operation_conflict', 'idempotency_conflict',
			'billing_operation_in_progress', 'billing_operation_failed', 'billing_provider_rejected',
			'billing_provider_outcome_unknown', 'free_plan_uses_cancellation', 'subscription_create_not_allowed',
			'top_up_purchase_pending', 'top_up_bundle_not_found', 'top_up_purchase_unavailable',
			'subscription_switch_not_allowed', 'billing_catalogue_mapping_invalid', 'billing_plan_unchanged',
			'no_recurring_subscription', 'billing_integrity_invalid', 'billing_catalogue_invalid',
			'billing_catalogue_translation_unavailable', 'billing_locale_invalid', 'internal_error',
		);
		return isset( $payload['error'] ) && is_string( $payload['error'] ) && in_array( $payload['error'], $codes, true )
			? $payload['error']
			: null;
	}

	private static function decodeErrorBody( mixed $response ): array {
		$content_type = (string) wp_remote_retrieve_header( $response, 'content-type' );
		$body = wp_remote_retrieve_body( $response );
		if ( ! preg_match( '#^application/json(?:\s*;|$)#i', trim( $content_type ) ) || ! is_string( $body ) || strlen( $body ) > 8192 ) {
			throw new ModaApiClientException( 'remote_unavailable' );
		}
		$payload = json_decode( $body, true );
		if ( ! is_array( $payload ) || array_is_list( $payload ) || ! isset( $payload['error'] ) ) {
			throw new ModaApiClientException( 'remote_unavailable' );
		}
		return $payload;
	}

	private static function isMerchantBootstrap( array $payload ): bool {
		if (
			! self::hasExactKeys( $payload, array( 'schemaVersion', 'shop', 'internationalContext', 'storeProfile' ) ) ||
			1 !== $payload['schemaVersion'] ||
			! is_array( $payload['shop'] ) ||
			! self::hasExactKeys( $payload['shop'], array( 'id', 'platform', 'domain', 'onboardingCompleted', 'installedAt' ) ) ||
			! self::isBoundedString( $payload['shop']['id'], 128 ) ||
			'WOOCOMMERCE' !== $payload['shop']['platform'] ||
			! self::isBoundedString( $payload['shop']['domain'], 512 ) ||
			! is_bool( $payload['shop']['onboardingCompleted'] ) ||
			! self::isDateTime( $payload['shop']['installedAt'] ) ||
			! is_array( $payload['internationalContext'] ) ||
			! self::hasExactKeys( $payload['internationalContext'], array( 'storeLocale', 'languageTag', 'timeZone', 'countryCode' ) ) ||
			! self::isNullableBoundedString( $payload['internationalContext']['storeLocale'], 128 ) ||
			! self::isNullableBoundedString( $payload['internationalContext']['languageTag'], 64 ) ||
			! self::isNullableBoundedString( $payload['internationalContext']['timeZone'], 255 ) ||
			! self::isNullableBoundedString( $payload['internationalContext']['countryCode'], 2 ) ||
			! is_array( $payload['storeProfile'] ) ||
			! self::hasExactKeys( $payload['storeProfile'], array( 'activeCategory', 'pendingCategory', 'pendingSelectionGeneration', 'pendingSelectedAt' ) ) ||
			! is_int( $payload['storeProfile']['pendingSelectionGeneration'] ) ||
			$payload['storeProfile']['pendingSelectionGeneration'] < 0 ||
			! self::isNullableDateTime( $payload['storeProfile']['pendingSelectedAt'] )
		) {
			return false;
		}

		return self::isNullableCategory( $payload['storeProfile']['activeCategory'] ) &&
			self::isNullableCategory( $payload['storeProfile']['pendingCategory'] );
	}

	private static function isNullableCategory( mixed $category ): bool {
		return null === $category || (
			is_array( $category ) &&
			self::hasExactKeys( $category, array( 'id', 'slug', 'displayName' ) ) &&
			self::isBoundedString( $category['id'], 128 ) &&
			self::isBoundedString( $category['slug'], 128 ) &&
			self::isBoundedString( $category['displayName'], 255 )
		);
	}

	private static function isNullableBoundedString( mixed $value, int $maximum ): bool {
		return null === $value || self::isBoundedString( $value, $maximum );
	}

	private static function isBoundedString( mixed $value, int $maximum ): bool {
		if ( ! is_string( $value ) || '' === $value || false === preg_match_all( '/./us', $value, $matches ) ) {
			return false;
		}
		return count( $matches[0] ) <= $maximum;
	}

	private static function isNullableDateTime( mixed $value ): bool {
		return null === $value || self::isDateTime( $value );
	}

	private static function isDateTime( mixed $value ): bool {
		if ( ! is_string( $value ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/', $value ) ) {
			return false;
		}
		$parsed = date_parse( $value );
		return 0 === $parsed['error_count'] && 0 === $parsed['warning_count'];
	}
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
final class ModaApiClientException extends \RuntimeException {
	public function __construct(
		string $reason,
		public readonly ?int $http_status = null,
		public readonly ?string $remote_error = null,
		public readonly ?string $transport_error_code = null,
		public readonly ?string $transport_error_message = null
	) {
		parent::__construct( $reason );
	}
}
