<?php

use ModaInteract\WooCommerce\Api\ModaApiClient;
use ModaInteract\WooCommerce\Api\ModaApiConfiguration;
use ModaInteract\WooCommerce\Api\RecoveryDetailResponseValidator;
use ModaInteract\WooCommerce\Api\RecoveryDeliveryResponseValidator;
use ModaInteract\WooCommerce\Connection\InstallationStore;
use ModaInteract\WooCommerce\Connection\SiteIdentity;
use ModaInteract\WooCommerce\Rest\RecoveryDetailController;
use ModaInteract\WooCommerce\Security\Base64Url;
use PHPUnit\Framework\TestCase;

final class RecoveryDetailControllerTest extends TestCase {
	protected function setUp(): void {
		$GLOBALS['moda_interact_options'] = array();
		$GLOBALS['moda_interact_home_url'] = 'http://woocommerce-sandbox.local:8080';
		$GLOBALS['moda_interact_can_manage_woocommerce'] = true;
		$GLOBALS['moda_interact_registered_rest_routes'] = array();
	}

	private static function installed(): array {
		return array(
			'schemaVersion' => 1, 'installationId' => 'install_1', 'shopId' => 'shop_1',
			'canonicalSiteUrl' => 'http://woocommerce-sandbox.local:8080',
			'credential' => Base64Url::encode( str_repeat( "\x07", 32 ) ),
			'credentialVersion' => 2, 'connectedAt' => '2026-10-03T12:00:00+00:00',
		);
	}

	private static function summary(): array {
		return array(
			'schemaVersion' => 1, 'id' => 'rec_1', 'status' => 'COMPLETED', 'timeZone' => 'Europe/London',
			'value' => array( 'amount' => '89.99', 'currency' => 'GBP', 'incomplete' => false ),
			'customer' => array( 'firstName' => 'Ada', 'lastName' => 'Lovelace', 'email' => 'ada@example.invalid' ),
			'hasConversation' => true,
			'basket' => array( 'items' => array( array( 'title' => 'Book', 'variantTitle' => null, 'quantity' => 2, 'unitPrice' => array( 'amount' => '20.00', 'currency' => 'GBP' ), 'lineTotal' => null, 'imageUrl' => null ) ), 'recoveryTotal' => array( 'amount' => '89.99', 'currency' => 'GBP' ), 'unavailableReason' => null ),
			'conversation' => array( 'id' => 'conv_1', 'controlMode' => 'AI', 'controlRevision' => 1, 'lastInboundAt' => null, 'windowExpiresAt' => null, 'followUp' => array( 'sequence2Used' => false, 'initiatedBy' => null ) ),
			'humanMessagingAllowed' => true, 'humanMessagingStatus' => 'ACTIVE',
			'milestones' => array(
				'detectedAt' => '2026-10-09T12:00:00.000Z', 'messageSentAt' => '2026-10-09T13:00:00.000Z',
				'engagedAt' => null, 'completedAt' => '2026-10-09T14:00:00.000Z', 'expiredAt' => null,
			),
		);
	}

	private static function messages(): array {
		return array( 'schemaVersion' => 1, 'previousCursor' => null, 'nextCursor' => 'abc_123', 'items' => array(
			array( 'id' => 'msg_1', 'createdAt' => '2026-10-09T13:00:00.000Z', 'direction' => 'OUTBOUND',
				'sender' => 'AGENT', 'moderationStatus' => 'ALLOW', 'moderationReasonCode' => null, 'content' => array( 'type' => 'TEXT', 'text' => 'Welcome', 'transcriptionStatus' => null ),
				'delivery' => array( 'status' => 'DELIVERED', 'sentAt' => '2026-10-09T13:00:00.000Z',
					'deliveredAt' => '2026-10-09T13:00:01.000Z', 'readAt' => null ) ),
		) );
	}

	private function request( string $id = 'rec_1', array $query = array() ): WP_REST_Request {
		$request = new WP_REST_Request( 'GET', $query );
		$request->set_url_params( array( 'recoveryId' => $id ) );
		return $request;
	}

	private function makeController( array &$requests, array $payload, int $status = 200 ): RecoveryDetailController {
		$store = new InstallationStore();
		self::assertTrue( $store->save( self::installed() ) );
		$api = new ModaApiClient( ModaApiConfiguration::fromServerConfiguration( 'https://api.example.test' ),
			static function ( string $url, array $options ) use ( &$requests, $payload, $status ): array {
				$requests[] = array( $url, $options );
				return array( 'headers' => array( 'content-type' => 'application/json' ),
					'body' => wp_json_encode( $payload ), 'response' => array( 'code' => $status ) );
			} );
		return new RecoveryDetailController( $api,
			new SiteIdentity( ModaApiConfiguration::MODE_LOCAL_DEVELOPMENT, static fn() => array( '127.0.0.1' ) ), $store );
	}

	public function test_all_read_routes_are_capability_protected_and_use_installation_identity(): void {
		$requests = array();
		$controller = $this->makeController( $requests, self::summary() );
		$controller->registerRoutes();
		self::assertCount( 5, $GLOBALS['moda_interact_registered_rest_routes'] );
		foreach ( $GLOBALS['moda_interact_registered_rest_routes'] as $route ) {
			self::assertSame( 'GET', $route['methods'] );
			self::assertSame( array( $controller, 'authorizeAdministrator' ), $route['permission_callback'] );
		}
		$GLOBALS['moda_interact_can_manage_woocommerce'] = false;
		self::assertSame( 403, $controller->authorizeAdministrator()->get_error_data()['status'] );
		$GLOBALS['moda_interact_can_manage_woocommerce'] = true;
		$response = $controller->read( $this->request() );
		self::assertSame( 200, $response->get_status() );
		self::assertSame( self::summary(), $response->get_data() );
		self::assertSame( 'private, no-store', $response->get_headers()['Cache-Control'] );
		self::assertCount( 1, $requests );
		self::assertSame( '/v1/merchant/recoveries/rec_1', parse_url( $requests[0][0], PHP_URL_PATH ) );
		self::assertSame( 'Bearer ' . self::installed()['credential'], $requests[0][1]['headers']['Authorization'] );
		self::assertArrayNotHasKey( 'body', $requests[0][1] );
	}

	public function test_cursor_pages_are_forwarded_without_unrelated_or_tenant_fields(): void {
		$requests = array();
		$controller = $this->makeController( $requests, self::messages() );
		$response = $controller->read( $this->request( 'rec_1', array( 'cursor' => 'abc_123' ) ), 'messages' );
		self::assertSame( 200, $response->get_status() );
		self::assertSame( self::messages(), $response->get_data() );
		self::assertSame( '/v1/merchant/recoveries/rec_1/messages', parse_url( $requests[0][0], PHP_URL_PATH ) );
		self::assertSame( 'cursor=abc_123', parse_url( $requests[0][0], PHP_URL_QUERY ) );
		self::assertFalse( str_contains( $requests[0][0], 'shopId' ) );
	}

	public function test_the_native_checkout_reference_is_consumed_server_side_and_not_exposed(): void {
		$requests = array();
		$summary = self::summary();
		$summary['customer']['email'] = null;
		$controller = $this->makeController( $requests, $summary + array( 'nativeCheckoutKey' => 'woo-no-matching-session' ) );
		$response = $controller->read( $this->request() );
		self::assertSame( 200, $response->get_status() );
		self::assertSame( $summary, $response->get_data() );
		self::assertSame( '1', $requests[0][1]['headers']['X-Moda-Recovery-Native-Email'] );
	}

	public function test_bad_inputs_fail_before_outbound_http_and_not_found_is_safe(): void {
		$requests = array();
		$controller = $this->makeController( $requests, self::summary() );
		foreach ( array( $this->request( '../1' ), $this->request( 'rec_1', array( 'shopId' => 'foreign' ) ),
			$this->request( 'rec_1', array( 'cursor' => array( 'x', 'y' ) ) ),
			$this->request( 'rec_1', array( 'cursor' => 'abc', 'window' => 'latest' ) ) ) as $request ) {
			self::assertSame( 400, $controller->read( $request )->get_status() );
		}
		self::assertSame( array(), $requests );
		$missing = $this->makeController( $requests, array( 'error' => 'not_found' ), 404 );
		self::assertSame( 404, $missing->read( $this->request() )->get_status() );
	}

	public function test_strict_response_redaction_rejects_hidden_credentials_and_bad_cursor_pages(): void {
		self::assertTrue( RecoveryDetailResponseValidator::isSummary( self::summary() ) );
		self::assertTrue( RecoveryDetailResponseValidator::isPage( self::messages(), 'messages' ) );
		self::assertFalse( RecoveryDetailResponseValidator::isSummary( array_merge( self::summary(), array( 'token' => 'secret' ) ) ) );
		$bad = self::messages();
		$bad['items'][0]['content']['rawMedia'] = 'private';
		self::assertFalse( RecoveryDetailResponseValidator::isPage( $bad, 'messages' ) );
		$requests = array();
		$controller = $this->makeController( $requests, array_merge( self::summary(), array( 'token' => 'secret' ) ) );
		self::assertSame( 502, $controller->read( $this->request() )->get_status() );
		delete_option( InstallationStore::OPTION_NAME );
		self::assertSame( 401, $controller->read( $this->request() )->get_status() );
		self::assertCount( 1, $requests );
	}

	private static function delivery(): array {
		return json_decode( file_get_contents( __DIR__ . '/fixtures/recovery-delivery.json' ), true, 512, JSON_THROW_ON_ERROR );
	}

	public function test_delivery_route_is_read_only_and_uses_local_installation_credentials(): void {
		$requests = array();
		$controller = $this->makeController( $requests, self::delivery() );
		$controller->registerRoutes();
		$route = $GLOBALS['moda_interact_registered_rest_routes']['moda-interact/v1/merchant/recoveries/(?P<recoveryId>[A-Za-z0-9_-]{1,191})/delivery'];
		self::assertSame( 'GET', $route['methods'] );
		$GLOBALS['moda_interact_can_manage_woocommerce'] = false;
		self::assertSame( 403, $route['permission_callback']()->get_error_data()['status'] );
		self::assertSame( array(), $requests );
		$GLOBALS['moda_interact_can_manage_woocommerce'] = true;
		self::assertTrue( $route['permission_callback']() );
		$response = $route['callback']( $this->request( 'rec_1', array( '_locale' => 'user' ) ) );
		self::assertSame( 200, $response->get_status() );
		self::assertSame( self::delivery(), $response->get_data() );
		self::assertSame( 'private, no-store', $response->get_headers()['Cache-Control'] );
		self::assertSame( '/v1/merchant/recoveries/rec_1/delivery', parse_url( $requests[0][0], PHP_URL_PATH ) );
		self::assertNull( parse_url( $requests[0][0], PHP_URL_QUERY ) );
		self::assertSame( 'GET', $requests[0][1]['method'] );
		self::assertSame( 'Bearer ' . self::installed()['credential'], $requests[0][1]['headers']['Authorization'] );
		self::assertSame( self::installed()['installationId'], $requests[0][1]['headers']['X-Moda-Installation-Id'] );
		self::assertSame( 131073, $requests[0][1]['limit_response_size'] );
		self::assertArrayNotHasKey( 'body', $requests[0][1] );
	}

	public function test_delivery_rejects_untrusted_request_fields_before_http(): void {
		$requests = array();
		$controller = $this->makeController( $requests, self::delivery() );
		foreach ( array( $this->request( 'a/b' ), $this->request( 'rec_1', array( 'shopId' => 'foreign' ) ),
			$this->request( 'rec_1', array( 'cursor' => 'abc' ) ), $this->request( 'rec_1', array( 'window' => 'latest' ) ) ) as $request ) {
			self::assertSame( 400, $controller->read( $request, 'delivery' )->get_status() );
		}
		$request = new WP_REST_Request( 'GET', array(), array( 'shopId' => 'foreign' ) );
		$request->set_url_params( array( 'recoveryId' => 'rec_1' ) );
		self::assertSame( 400, $controller->read( $request, 'delivery' )->get_status() );
		self::assertSame( array(), $requests );
	}

	public function test_delivery_rejects_foreign_and_contradictory_evidence(): void {
		$valid = self::delivery();
		self::assertTrue( RecoveryDeliveryResponseValidator::isValid( $valid, 'rec_1' ) );
		self::assertFalse( RecoveryDeliveryResponseValidator::isValid( $valid, 'rec_2' ) );
		$bad = $valid;
		$bad['initial']['history'][0]['providerFailureCode'] = '131049';
		self::assertFalse( RecoveryDeliveryResponseValidator::isValid( $bad, 'rec_1' ) );
		$requests = array();
		$controller = $this->makeController( $requests, $bad );
		$response = $controller->read( $this->request(), 'delivery' );
		self::assertSame( 502, $response->get_status() );
		self::assertSame( array( 'status' => 'REMOTE_RESPONSE_INVALID' ), $response->get_data() );
		$bad = $valid;
		$bad['initial']['history'][0]['credit']['compensatedAt'] = null;
		self::assertFalse( RecoveryDeliveryResponseValidator::isValid( $bad, 'rec_1' ) );
		$bad = $valid;
		$bad['initial']['recordedNotBeforeAt'] = '2026-02-30T11:22:39.000Z';
		self::assertFalse( RecoveryDeliveryResponseValidator::isValid( $bad, 'rec_1' ) );
		$bad = $valid;
		$bad['initial']['additionalAttemptsRecorded'] = 2;
		self::assertFalse( RecoveryDeliveryResponseValidator::isValid( $bad, 'rec_1' ) );
		$bad = $valid;
		$bad['initial']['history'] = array_fill( 0, 101, $bad['initial']['history'][0] );
		self::assertFalse( RecoveryDeliveryResponseValidator::isValid( $bad, 'rec_1' ) );
		$bad = $valid;
		$bad['initial']['currentSequence'] = 2;
		self::assertFalse( RecoveryDeliveryResponseValidator::isValid( $bad, 'rec_1' ) );
	}

	public function test_delivery_remote_errors_do_not_relay_provider_text(): void {
		foreach ( array( 401 => 'RECONNECT_REQUIRED', 404 => 'RECOVERY_NOT_FOUND', 409 => 'RECOVERY_UNAVAILABLE', 500 => 'REMOTE_UNAVAILABLE' ) as $status => $expected ) {
			$requests = array();
			$controller = $this->makeController( $requests, array( 'error' => 'sensitive provider failure' ), $status );
			$response = $controller->read( $this->request(), 'delivery' );
			self::assertSame( array( 'status' => $expected ), $response->get_data() );
			self::assertSame( 'private, no-store', $response->get_headers()['Cache-Control'] );
		}
	}
}
