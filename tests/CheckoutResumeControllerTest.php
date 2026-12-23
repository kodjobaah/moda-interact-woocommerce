<?php

use ModaInteract\WooCommerce\Checkout\CheckoutActivityPublisher;
use ModaInteract\WooCommerce\Checkout\CheckoutCapture;
use ModaInteract\WooCommerce\Checkout\CheckoutCartRestorer;
use ModaInteract\WooCommerce\Checkout\CheckoutRecoverySession;
use ModaInteract\WooCommerce\Checkout\CheckoutRecoverySessionHandler;
use ModaInteract\WooCommerce\Checkout\CheckoutResumeController;
use ModaInteract\WooCommerce\Checkout\CheckoutResumeContact;
use ModaInteract\WooCommerce\Checkout\CheckoutKey;
use ModaInteract\WooCommerce\Connection\InstallationStore;
use ModaInteract\WooCommerce\Connection\SiteIdentity;
use ModaInteract\WooCommerce\Api\ModaApiClientException;
use ModaInteract\WooCommerce\Api\ModaApiConfiguration;
use ModaInteract\WooCommerce\Security\Base64Url;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

require_once dirname( __DIR__ ) . '/includes/Api/ModaApiClient.php';
require_once __DIR__ . '/fixtures/Arch046CheckoutTestFakes.php';

if ( ! class_exists( '\WC_Cart' ) ) { class WC_Cart {} }
if ( ! function_exists( 'WC' ) ) { function WC() { return $GLOBALS['arch035_wc'] ?? null; } }
if ( ! class_exists( '\\WC_Product_Simple' ) ) {
	class WC_Product_Simple {
		public function __construct( private int $id ) {}
		public function get_id(): int { return $this->id; }
		public function get_type(): string { return 'simple'; }
		public function get_sku(): string { return 'SKU-' . $this->id; }
		public function get_name(): string { return 'Product ' . $this->id; }
		public function is_purchasable(): bool { return true; }
		public function is_in_stock(): bool { return true; }
		public function has_enough_stock( int $quantity ): bool { return true; }
		public function is_sold_individually(): bool { return false; }
	}
}
if ( ! function_exists( 'wc_get_product' ) ) {
	function wc_get_product( $id ) { return $GLOBALS['restore_test_products'][ (int) $id ] ?? null; }
}
if ( ! function_exists( 'get_woocommerce_currency' ) ) { function get_woocommerce_currency() { return 'GBP'; } }
if ( ! function_exists( 'wc_get_logger' ) ) { function wc_get_logger() { return $GLOBALS['moda_interact_test_logger']; } }
if ( ! function_exists( 'wc_format_decimal' ) ) { function wc_format_decimal( $amount, $decimals = 2 ) { return number_format( (float) $amount, $decimals, '.', '' ); } }
if ( ! function_exists( 'wc_get_checkout_url' ) ) { function wc_get_checkout_url() { return 'https://merchant.example/shop/checkout'; } }
if ( ! class_exists( '\\Automattic\\WooCommerce\\Utilities\\OrderUtil' ) ) {
	final class RestoreControllerOrderUtil {
		public static function custom_orders_table_usage_is_enabled(): bool { return true; }
	}
	class_alias( RestoreControllerOrderUtil::class, '\\Automattic\\WooCommerce\\Utilities\\OrderUtil' );
}
if ( ! function_exists( 'wc_get_order_statuses' ) ) {
	function wc_get_order_statuses(): array { return array( 'wc-processing' => 'Processing', 'wc-checkout-draft' => 'Draft' ); }
}
if ( ! function_exists( 'wc_get_orders' ) ) {
	function wc_get_orders( array $args ): array {
		$GLOBALS['resume_order_query'] = $args;
		return $GLOBALS['resume_order_ids'] ?? array();
	}
}
if ( ! function_exists( 'is_ssl' ) ) { function is_ssl() { return true; } }
if ( ! function_exists( 'wc_setcookie' ) ) {
	function wc_setcookie( $name, $value, $expires, $secure, $http_only ) {
		$GLOBALS['resume_test_cookies'][ $name ] = $value;
	}
}
if ( ! function_exists( 'add_query_arg' ) ) {
	function add_query_arg( $key, $value, $url ) { return $url . '?' . http_build_query( array( $key => $value ) ); }
}
if ( ! function_exists( 'wc_get_cart_url' ) ) { function wc_get_cart_url() { return home_url( '/' ); } }
if ( ! function_exists( 'maybe_unserialize' ) ) {
	function maybe_unserialize( $data ) {
		return is_string( $data ) && str_starts_with( $data, 'a:' ) ? unserialize( $data ) : $data;
	}
}
if ( ! function_exists( 'as_enqueue_async_action' ) ) {
	function as_enqueue_async_action( $hook, $args, $group, $unique ) {
		if ( ! empty( $GLOBALS['arch035_async_fail'] ) ) throw new RuntimeException( 'Action Scheduler unavailable' );
		$GLOBALS['resume_test_actions'][] = compact( 'hook', 'args', 'group', 'unique' );
		return count( $GLOBALS['resume_test_actions'] );
	}
}

final class ResumeControllerSession {
	public array $values = array();
	public bool $cookie_set = false;
	public bool $fail_next_save = false;
	public int $save_calls = 0;
	public string|int $customer_id = 'guest-session';
	public function get_customer_id(): string|int { return $this->customer_id; }
	public function get( string $key ): mixed { return $this->values[ $key ] ?? null; }
	public function set( string $key, mixed $value ): void { $this->values[ $key ] = $value; }
	public function set_customer_session_cookie( bool $set ): void { $this->cookie_set = $set; }
	public function save_data(): void {
		++$this->save_calls;
		if ( $this->fail_next_save ) {
			$this->fail_next_save = false;
			throw new RuntimeException( 'session persistence failed' );
		}
	}
}

if ( ! class_exists( '\WC_Session_Handler' ) ) {
	class WC_Session_Handler {
		protected $_customer_id = 'original-session';
		protected $_session_expiration;
		protected $_has_cookie;
		protected $_dirty;
		protected $_data = array();
		public array|false $original_cookie = false;
		public array $stored_sessions = array();
		public function get_customer_id() { return $this->_customer_id; }
		public function get_session_data() { return array(); }
		public function get_session_cookie() { return $this->original_cookie; }
		public function get_session( $customer_id, $default = false ) { return $this->stored_sessions[ $customer_id ] ?? $GLOBALS['resume_native_email_sessions'][ $customer_id ] ?? $default; }
		public function get( $key ) { return $this->_data[ $key ] ?? null; }
		public function set( $key, $value ) { $this->_data[ $key ] = $value; }
		public function set_customer_session_cookie( $set ) {}
	}
}

final class ResumeControllerCustomer {
	public int $save_calls = 0;
	public string $first_name = '';
	public string $last_name = '';
	public function __construct( public int $id = 0, public string $email = '', public string $phone = '' ) {}
	public function get_id(): int { return $this->id; }
	public function get_date_modified( string $context = 'view' ): ?string { return null; }
	public function get_billing_first_name(): string { return $this->first_name; }
	public function get_billing_last_name(): string { return $this->last_name; }
	public function get_billing_email(): string { return $this->email; }
	public function get_billing_phone(): string { return $this->phone; }
	public function set_billing_first_name( string $name ): void { $this->first_name = $name; }
	public function set_billing_last_name( string $name ): void { $this->last_name = $name; }
	public function set_billing_email( string $email ): void { $this->email = $email; }
	public function set_billing_phone( string $phone ): void { $this->phone = $phone; }
	public function save(): void { ++$this->save_calls; }
}

final class ResumeControllerCart extends WC_Cart {
	public array $lines = array();
	public array $coupons = array();
	public ?string $throw_coupon_code = null;
	public function get_cart(): array { return $this->lines; }
	public function get_cart_hash(): string { return hash( 'sha256', serialize( $this->lines ) ); }
	public function get_applied_coupons(): array { return $this->coupons; }
	public function empty_cart(): void { $this->lines = array(); $this->coupons = array(); }
	public function add_to_cart( int $product_id, int $quantity, int $variation_id = 0, array $variation = array(), array $item_data = array() ): string|false {
		$this->lines[] = array_merge( array( 'product_id' => $product_id, 'variation_id' => $variation_id, 'quantity' => $quantity, 'variation' => $variation,
			'data' => wc_get_product( $variation_id ?: $product_id ) ), $item_data );
		return 'line-' . count( $this->lines );
	}
	public function calculate_totals(): void {}
	public function get_total( string $context = 'view' ): string { return '29.99'; }
	public function apply_coupon( string $code ): bool {
		if ( $code === $this->throw_coupon_code ) throw new RuntimeException( 'Coupon code ' . $code . ' dependency unavailable for +44 7700 900123' );
		$this->coupons[] = strtolower( $code );
		return true;
	}
	public function remove_coupon( string $code ): void { $this->coupons = array_values( array_filter( $this->coupons, static fn( $current ): bool => strtolower( $current ) !== strtolower( $code ) ) ); }
}

final class CheckoutResumeControllerTest extends TestCase {
	private CheckoutResumeController $controller;
	private ResumeControllerSession $session;
	private int $resolve_count = 0;
	private mixed $previous_home_url;
	private mixed $previous_test_logger;

	protected function setUp(): void {
		$this->previous_test_logger = $GLOBALS['moda_interact_test_logger'] ?? null;
		$GLOBALS['moda_interact_test_logger'] = new class {
			public array $notices = array();
			public function error( string $message, array $context = array() ): void {}
			public function notice( string $message, array $context = array() ): void {
				$this->notices[] = compact( 'message', 'context' );
			}
		};
		$this->previous_home_url = $GLOBALS['moda_interact_home_url'] ?? null;
		$GLOBALS['resume_order_ids'] = array();
		$GLOBALS['moda_interact_home_url'] = 'https://merchant.example/shop';
	$GLOBALS['restore_test_products'] = array();
	$GLOBALS['resume_test_actions'] = array();
	$GLOBALS['arch035_queued'] = array();
	$GLOBALS['arch035_async_fail'] = false;
		$this->session = new ResumeControllerSession();
		$GLOBALS['arch035_wc'] = (object) array( 'session' => $this->session, 'cart' => new stdClass(), 'customer' => null );
		$capture = new CheckoutCapture( new CheckoutActivityPublisher() );
		$this->controller = new CheckoutResumeController( $capture, new CheckoutCartRestorer( $capture ), null,
			function (): array { ++$this->resolve_count; return array(); } );
	}

	protected function tearDown(): void {
		$GLOBALS['moda_interact_home_url'] = $this->previous_home_url;
		if ( null === $this->previous_test_logger ) unset( $GLOBALS['moda_interact_test_logger'] );
		else $GLOBALS['moda_interact_test_logger'] = $this->previous_test_logger;
		parent::tearDown();
	}

	private function queuedActions(): array {
		return array_merge( $GLOBALS['arch035_queued'], $GLOBALS['resume_test_actions'] );
	}

	public function test_get_and_head_are_read_only_excluding_bounded_visitor_confirmation_evidence(): void {
		$query = array( 'moda_interact_resume' => '1', 'r' => 'recovery_456', 't' => str_repeat( 'A', 43 ) );
		$head = $this->controller->handleRequest( 'HEAD', '/shop/', $query, array(), array() );
		self::assertSame( '', $head['body'] );
		self::assertSame( 'no-store', $head['headers']['Cache-Control'] );
		self::assertSame( 'no-referrer', $head['headers']['Referrer-Policy'] );
		self::assertSame( array(), $this->session->values );
		$get = $this->controller->handleRequest( 'GET', '/shop/', $query, array(), array() );
		self::assertSame( 200, $get['status'] );
		self::assertSame( 'text/html; charset=utf-8', $get['headers']['Content-Type'] );
		self::assertSame( 'strict-origin', $get['headers']['Referrer-Policy'] );
		self::assertStringNotContainsString( 'name="referrer"', $get['body'] );
		self::assertStringContainsString( 'Continue to checkout', $get['body'] );
		self::assertStringNotContainsString( 'Continuing will replace', $get['body'] );
		self::assertStringContainsString( str_repeat( 'A', 43 ), $get['body'] );
		self::assertStringNotContainsString( 'woo-example-checkout', $get['body'] );
		self::assertStringNotContainsString( '<script', $get['body'] );
		self::assertTrue( $this->session->cookie_set );
		self::assertIsArray( $this->session->get( 'moda_interact_restore_nonce_v1' ) );
		self::assertSame( 0, $this->resolve_count );
	}

	public function test_only_activated_navigations_automatically_submit_the_restore(): void {
		$query = array( 'moda_interact_resume' => '1', 'r' => 'recovery_456', 't' => str_repeat( 'A', 43 ) );
		$navigation = array( 'HTTP_SEC_FETCH_USER' => '?1', 'HTTP_SEC_FETCH_DEST' => 'document', 'HTTP_SEC_FETCH_MODE' => 'navigate' );
		$preview = $this->controller->handleRequest( 'GET', '/shop/', $query, array(), $navigation + array( 'HTTP_SEC_PURPOSE' => 'prefetch' ) );
		self::assertSame( '', $preview['body'] );
		self::assertSame( array(), $this->session->values );
		$get = $this->controller->handleRequest( 'GET', '/shop/', $query, array(), $navigation );
		self::assertStringContainsString( 'form.submit()', $get['body'] );
		self::assertStringContainsString( 'document.prerendering', $get['body'] );
		self::assertStringContainsString( "form-action 'self'", $get['headers']['Content-Security-Policy'] );
		self::assertSame( 0, $this->resolve_count );
	}

	public function test_link_is_bound_to_merchant_home_subpath_and_forged_post_never_resolves(): void {
		self::assertNull( $this->controller->handleRequest( 'GET', '/shop/child/', array(
			'moda_interact_resume' => '1', 'r' => 'recovery_456', 't' => str_repeat( 'A', 43 ),
		), array(), array() ) );
		$body = array( 'moda_interact_resume' => '1', 'r' => 'recovery_456', 't' => str_repeat( 'A', 43 ),
			'nonce' => str_repeat( 'B', 43 ), 'confirm' => 'replace' );
		$response = $this->controller->handleRequest( 'POST', '/shop/', array(), $body, array(
			'HTTP_ORIGIN' => 'https://attacker.example', 'CONTENT_LENGTH' => '250',
		) );
		self::assertSame( home_url( '/' ) . '?moda_interact_restore_unavailable=session', $response['redirect'] );
		self::assertSame( 'no-referrer', $response['headers']['Referrer-Policy'] );
		self::assertSame( 0, $this->resolve_count );
	}

	public function test_malformed_get_explains_why_its_link_cannot_restore(): void {
		$response = $this->controller->handleRequest( 'GET', '/shop/', array(
			'moda_interact_resume' => '1', 'r' => 'not valid', 't' => 'short',
		), array(), array() );
		self::assertArrayHasKey( 'redirect', $response );
		self::assertSame( home_url( '/' ) . '?moda_interact_restore_unavailable=1', $response['redirect'] );
		self::assertSame( '', $response['body'] );
		self::assertSame( 0, $this->resolve_count );
	}

	public function test_session_persistence_failure_rolls_back_cart_and_session_state(): void {
		$GLOBALS['restore_test_products'] = array( 101 => new WC_Product_Simple( 101 ) );
		$cart = new ResumeControllerCart();
		$cart->lines = array( array( 'product_id' => 999, 'variation_id' => 0, 'quantity' => 2, 'variation' => array() ) );
		$GLOBALS['arch035_wc']->cart = $cart;
		$nonce = str_repeat( 'B', 43 );
		$prior_nonce = $this->nonceEvidence( $nonce );
		$prior_completed = array( 'recoveryId' => 'previous-recovery', 'completedAt' => 123 );
		$prior_capture = array( 'checkoutKey' => 'woo-existing-checkout', 'fingerprint' => 'prior-fingerprint' );
		$this->session->values = array(
			CheckoutKey::SESSION_FIELD => 'woo-restored-checkout',
			'moda_interact_restore_nonce_v1' => $prior_nonce,
			'moda_interact_checkout_last_capture_v1' => $prior_capture,
			'moda_interact_restore_completed_v1' => $prior_completed,
		);
		$this->session->fail_next_save = true;
		$connection = array(
			'schemaVersion' => 1, 'installationId' => 'install-one', 'shopId' => 'shop-one',
			'canonicalSiteUrl' => 'https://merchant.example/shop',
			'credential' => Base64Url::encode( str_repeat( "\x02", 32 ) ), 'credentialVersion' => 1,
			'connectedAt' => '2026-10-20T12:00:00.000Z',
		);
		$GLOBALS['moda_interact_options'][ InstallationStore::OPTION_NAME ] = $connection;
		$response = json_decode( file_get_contents( __DIR__ . '/fixtures/woo-restore-v1.json' ), true )['eligibleResolveResponse'];
		$response['checkoutKey'] = 'woo-restored-checkout';
		$response['snapshot'] = array( 'schemaVersion' => 'woo.cart-restore.v1', 'kind' => 'supported', 'appliedCouponCodes' => array(),
			'lines' => array( array( 'productId' => '101', 'quantity' => 1 ) ) );
		$response['outreachOffer'] = array( 'kind' => 'NONE', 'reason' => 'NO_CONFIRMED_OFFER' );
		$capture = new CheckoutCapture( new CheckoutActivityPublisher() );
		$this->controller = new CheckoutResumeController( $capture, new CheckoutCartRestorer( $capture ), new InstallationStore(),
			static fn() => $response, new SiteIdentity( ModaApiConfiguration::MODE_LOCAL_DEVELOPMENT, static fn() => array( '127.0.0.1' ) ) );
		$before_cart = $cart->lines;
		$post = array( 'moda_interact_resume' => '1', 'r' => 'recovery_456', 't' => str_repeat( 'A', 43 ), 'nonce' => $nonce, 'confirm' => 'replace' );
		$result = $this->controller->handleRequest( 'POST', '/shop/', array(), $post, array(
			'HTTP_ORIGIN' => 'https://merchant.example', 'CONTENT_LENGTH' => '512',
		) );

		self::assertSame( home_url( '/' ) . '?moda_interact_restore_unavailable=temporary', $result['redirect'] );
		self::assertSame( array( 999 ), array_column( $cart->lines, 'product_id' ) );
		self::assertSame( array_column( $before_cart, 'quantity' ), array_column( $cart->lines, 'quantity' ) );
		self::assertSame( 'woo-restored-checkout', $this->session->get( CheckoutKey::SESSION_FIELD ) );
		self::assertSame( $prior_nonce, $this->session->get( 'moda_interact_restore_nonce_v1' ) );
		self::assertSame( $prior_completed, $this->session->get( 'moda_interact_restore_completed_v1' ) );
		self::assertSame( $prior_capture, $this->session->get( 'moda_interact_checkout_last_capture_v1' ) );
		self::assertSame( 2, $this->session->save_calls, 'The rollback session state is persisted after the failed commit.' );
		self::assertSame( array(), $this->queuedActions(), 'Session persistence must succeed before a resumption activity is enqueued.' );
	}

	public function test_activity_enqueue_failure_rolls_back_cart_and_session_state(): void {
		$cart = new ResumeControllerCart();
		$cart->lines = array( array( 'product_id' => 999, 'variation_id' => 0, 'quantity' => 2, 'variation' => array() ) );
		$post = $this->prepareRestorePost( $cart, str_repeat( 'B', 43 ) );
		$GLOBALS['arch035_async_fail'] = true;
		try {
			$result = $this->controller->handleRequest( 'POST', '/shop/', array(), $post, array(
				'HTTP_ORIGIN' => 'https://merchant.example', 'CONTENT_LENGTH' => '512',
			) );
		} finally {
			$GLOBALS['arch035_async_fail'] = false;
		}

		self::assertSame( home_url( '/' ) . '?moda_interact_restore_unavailable=temporary', $result['redirect'] );
		self::assertSame( array( 999 ), array_column( $cart->lines, 'product_id' ) );
		self::assertSame( array( 2 ), array_column( $cart->lines, 'quantity' ) );
		self::assertSame( 'woo-restored-checkout', $this->session->get( CheckoutKey::SESSION_FIELD ) );
		self::assertSame( array( 'recoveryId' => 'previous-recovery', 'completedAt' => 123 ), $this->session->get( 'moda_interact_restore_completed_v1' ) );
		self::assertSame( array( 'checkoutKey' => 'woo-existing-checkout', 'fingerprint' => 'prior-fingerprint' ), $this->session->get( 'moda_interact_checkout_last_capture_v1' ) );
		self::assertSame( 2, $this->session->save_calls, 'The rollback session state is persisted after enqueue failure.' );
		self::assertSame( array(), $this->queuedActions() );
	}

	public function test_coupon_dependency_failure_rolls_back_with_a_safe_customer_message(): void {
		$cart = new ResumeControllerCart();
		$cart->lines = array( array( 'product_id' => 999, 'variation_id' => 0, 'quantity' => 2, 'variation' => array() ) );
		$cart->throw_coupon_code = 'SAVE10';
		$post = $this->prepareRestorePost( $cart, str_repeat( 'B', 43 ), array( 'SAVE10' ) );

		$result = $this->controller->handleRequest( 'POST', '/shop/', array(), $post, array(
			'HTTP_ORIGIN' => 'https://merchant.example', 'CONTENT_LENGTH' => '512',
		) );

		self::assertSame( home_url( '/' ) . '?moda_interact_restore_unavailable=basket', $result['redirect'] );
		self::assertStringNotContainsString( 'SAVE10', $result['redirect'] );
		self::assertStringNotContainsString( '7700 900123', $result['redirect'] );
		self::assertSame( array( 999 ), array_column( $cart->lines, 'product_id' ) );
		self::assertSame( array( 2 ), array_column( $cart->lines, 'quantity' ) );
		self::assertSame( 'woo-restored-checkout', $this->session->get( CheckoutKey::SESSION_FIELD ) );
		self::assertSame( array(), $this->queuedActions() );
	}

	public function test_confirmed_offer_is_applied_after_original_coupon_and_resolver_outage_leaves_cart_unchanged(): void {
		$cart = new ResumeControllerCart();
		$cart->lines = array( array( 'product_id' => 999, 'variation_id' => 0, 'quantity' => 1, 'variation' => array() ) );
		$this->prepareRestorePost( $cart, str_repeat( 'C', 43 ), array( 'SAVE10' ), array( 'kind' => 'CHECKOUT_CODE', 'code' => 'EXTRA15', 'providerDiscountId' => 'woo:coupon:15' ) );
		$post = array( 'moda_interact_resume' => '1', 'r' => 'recovery_456', 't' => str_repeat( 'A', 43 ), 'nonce' => str_repeat( 'C', 43 ), 'confirm' => 'replace' );
		$result = $this->controller->handleRequest( 'POST', '/shop/', array(), $post, array( 'HTTP_ORIGIN' => 'https://merchant.example', 'CONTENT_LENGTH' => '512' ) );
		self::assertSame( wc_get_checkout_url(), $result['redirect'] );
		self::assertSame( array( 'save10', 'extra15' ), $cart->coupons );
		self::assertSame( 1, $this->resolve_count );
		self::assertCount( 1, $this->queuedActions(), 'Confirmed offer processing emits one final checkout activity.' );

		$before_lines = $cart->lines;
		$this->prepareRestorePost( $cart, str_repeat( 'D', 43 ), array(), null, static function (): array { throw new RuntimeException( 'API unavailable' ); } );
		$post['nonce'] = str_repeat( 'D', 43 );
		$result = $this->controller->handleRequest( 'POST', '/shop/', array(), $post, array( 'HTTP_ORIGIN' => 'https://merchant.example', 'CONTENT_LENGTH' => '512' ) );
		self::assertSame( home_url( '/' ) . '?moda_interact_restore_unavailable=temporary', $result['redirect'] );
		self::assertSame( $before_lines, $cart->lines );
		self::assertSame( array( 'save10', 'extra15' ), $cart->coupons );
	}

	public function test_restores_missing_contact_only_for_the_original_guest_checkout(): void {
		$key = 'woo-restored-checkout';
		$cart = new ResumeControllerCart();
		$post = $this->prepareRestorePost( $cart, str_repeat( 'B', 43 ) );
		$cart->add_to_cart( 101, 1 );
		$this->session->set( CheckoutKey::SESSION_FIELD, $key );
		$customer = new ResumeControllerCustomer( 0, 'shopper@example.test', '+447700900123' );
		$GLOBALS['arch035_wc']->customer = $customer;
		( new CheckoutCapture( new CheckoutActivityPublisher() ) )->capture();
		self::assertSame( array( 'email' => $customer->email, 'phone' => $customer->phone ),
			$this->session->get( CheckoutResumeContact::SESSION_FIELD )['contact'] );

		CheckoutResumeContact::remember( $this->session, $customer, $key, array( 'email' => $customer->email ) );
		$customer->email = 'updated@example.test';
		$customer->phone = '';
		self::assertSame( array( 'phone' => '+447700900123' ),
			CheckoutResumeContact::missingFields( $this->session, $customer, $key, $key ) );
		$customer->email = '';
		$result = $this->controller->handleRequest( 'POST', '/shop/', array(), $post, array(
			'HTTP_ORIGIN' => 'https://merchant.example', 'CONTENT_LENGTH' => '512',
		) );

		self::assertSame( wc_get_checkout_url(), $result['redirect'] );
		self::assertSame( 'shopper@example.test', $customer->email );
		self::assertSame( '+447700900123', $customer->phone );
		self::assertSame( 1, $customer->save_calls );
	}

	public function test_recovery_link_alone_does_not_reuse_unbound_local_contact(): void {
		$key = 'woo-restored-checkout';
		$post = $this->prepareRestorePost( new ResumeControllerCart(), str_repeat( 'B', 43 ) );
		$post['confirm'] = 'restore';
		$customer = new ResumeControllerCustomer();
		$GLOBALS['arch035_wc']->customer = $customer;
		CheckoutResumeContact::remember( $this->session, $customer, $key, array(
			'email' => 'shopper@example.test', 'phone' => '+447700900123',
		) );
		$result = $this->controller->handleRequest( 'POST', '/shop/', array(), $post, array(
			'HTTP_ORIGIN' => 'https://merchant.example', 'CONTENT_LENGTH' => '512',
		) );

		self::assertSame( wc_get_checkout_url(), $result['redirect'] );
		self::assertSame( '', $customer->email );
		self::assertSame( '', $customer->phone );
		self::assertSame( 0, $customer->save_calls );
	}

	public function test_restores_billing_details_from_a_matching_native_session_without_a_modacopy(): void {
		$post = $this->prepareRestorePost( new ResumeControllerCart(), str_repeat( 'B', 43 ), initial_message_sent: true );
		$this->session->set( CheckoutKey::SESSION_FIELD, 'woo-restored-checkout' );
		$this->session->set( 'customer', self::nativeBillingRecord( '0' ) );
		$customer = new ResumeControllerCustomer( 0, 'updated@example.test' );
		$GLOBALS['arch035_wc']->customer = $customer;

		$result = $this->controller->handleRequest( 'POST', '/shop/', array(), $post, array(
			'HTTP_ORIGIN' => 'https://merchant.example', 'CONTENT_LENGTH' => '512',
		) );

		self::assertSame( wc_get_checkout_url(), $result['redirect'] );
		self::assertSame( 'Jane', $customer->first_name );
		self::assertSame( 'Example', $customer->last_name );
		self::assertSame( '+447700900123', $customer->phone );
		self::assertSame( 'updated@example.test', $customer->email );
		self::assertSame( 1, $customer->save_calls );
		$notices = wc_get_logger()->notices;
		self::assertCount( 1, $notices );
		$lookup = $notices[0]['context'];
		self::assertSame( 'moda-interact', $lookup['source'] );
		self::assertSame( 'contact_session_lookup', $lookup['reason'] );
		self::assertSame( $post['r'], $lookup['recovery_id'] );
		self::assertSame( 'current_session_matched_checkout', $lookup['original_session']['status'] );
		self::assertSame( array( 'billing_first_name', 'billing_last_name', 'billing_email', 'billing_phone' ), $lookup['current_session']['saved_billing_fields'] );
		self::assertSame( array( 'billing_first_name', 'billing_last_name', 'billing_phone' ), $lookup['billing_fields_available_to_prefill'] );
		foreach ( array( 'Jane', 'Example', 'shopper@example.test', '+447700900123', $post['t'], $post['nonce'], 'woo-restored-checkout' ) as $private_value ) {
			self::assertStringNotContainsString( $private_value, wp_json_encode( $notices ) );
		}

		$post['nonce'] = str_repeat( 'C', 43 );
		$this->session->set( 'moda_interact_restore_nonce_v1', $this->nonceEvidence( $post['nonce'] ) );
		$result = $this->controller->handleRequest( 'POST', '/shop/', array(), $post, array(
			'HTTP_ORIGIN' => 'https://merchant.example', 'CONTENT_LENGTH' => '512',
		) );
		self::assertSame( wc_get_checkout_url(), $result['redirect'] );
		self::assertSame( 1, $this->resolve_count, 'The already-restored checkout should reuse its current cart.' );
		$notices = wc_get_logger()->notices;
		self::assertCount( 2, $notices );
		self::assertSame( $post['r'], $notices[1]['context']['recovery_id'] );
		self::assertSame( $lookup['current_session']['saved_billing_fields'], $notices[1]['context']['current_session']['saved_billing_fields'] );
		self::assertSame( array(), $notices[1]['context']['billing_fields_available_to_prefill'] );
	}

	public static function unavailableRestoreRefreshes(): array {
		return array(
			'invalid response' => array( static fn (): array => array() ),
			'recovery unavailable' => array( static function (): array {
				throw new ModaApiClientException( 'not_found', 404, 'restore_unavailable' );
			} ),
		);
	}

	#[DataProvider( 'unavailableRestoreRefreshes' )]
	public function test_reopening_an_already_restored_checkout_logs_contact_before_an_unavailable_refresh( callable $resolver ): void {
		$cart = new ResumeControllerCart();
		$post = $this->prepareRestorePost(
			$cart, str_repeat( 'B', 43 ), resolver: $resolver,
			billing_phone_lookup: static fn (): string => '+447700900123'
		);
		$cart->add_to_cart( 101, 1 );
		$key = 'woo-restored-checkout';
		$this->session->set( CheckoutKey::SESSION_FIELD, $key );
		$this->session->set( 'customer', array( 'id' => '0', 'date_modified' => '', 'first_name' => 'Jane' ) );
		$this->session->set( 'moda_interact_restore_completed_v1', array(
			'recoveryId' => $post['r'],
			'checkoutKey' => $key,
			'link' => CheckoutRecoverySession::linkFingerprint( $post['r'], $post['t'] ),
		) );
		$customer = new ResumeControllerCustomer();
		$GLOBALS['arch035_wc']->customer = $customer;

		$result = $this->controller->handleRequest( 'POST', '/shop/', array(), $post, array(
			'HTTP_ORIGIN' => 'https://merchant.example', 'CONTENT_LENGTH' => '512',
		) );

		self::assertSame( wc_get_checkout_url(), $result['redirect'] );
		self::assertSame( '+447700900123', $customer->phone );
		self::assertSame( '', $customer->first_name );
		self::assertSame( 1, $customer->save_calls );
		$notices = wc_get_logger()->notices;
		self::assertCount( 2, $notices );
		self::assertSame( $post['r'], $notices[0]['context']['recovery_id'] );
		self::assertSame( array( 'billing_first_name' ), $notices[0]['context']['current_session']['saved_billing_fields'] );
		self::assertSame( 'available', $notices[1]['context']['outcome'] );
		self::assertStringNotContainsString( 'Jane', wp_json_encode( $notices ) );
		self::assertStringNotContainsString( $customer->phone, wp_json_encode( $notices ) );
		self::assertStringNotContainsString( $customer->phone, wp_json_encode( $result ) );
	}

	public static function freshRecoveryBillingPhones(): array {
		return array(
			'blank phone' => array( '', '+447700900123', 1 ),
			'existing phone' => array( '+447700900124', '+447700900124', 0 ),
			'unavailable phone' => array( '', null, 1 ),
		);
	}

	#[DataProvider( 'freshRecoveryBillingPhones' )]
	public function test_fresh_recovery_only_fetches_a_phone_to_fill_a_blank_field( string $existing_phone, ?string $expected_phone, int $expected_calls ): void {
		$calls = array();
		$customer = new ResumeControllerCustomer( 0, '', $existing_phone );
		$GLOBALS['arch035_wc']->customer = $customer;
		$post = $this->prepareRestorePost(
			new ResumeControllerCart(), str_repeat( 'B', 43 ),
			billing_phone_lookup: static function ( array $installation, string $id, string $token, string $key ) use ( &$calls, $expected_phone ): ?string {
				$calls[] = array( $installation['installationId'], $id, $token, $key );
				return $expected_phone;
			}
		);
		$result = $this->controller->handleRequest( 'POST', '/shop/', array(), $post, array(
			'HTTP_ORIGIN' => 'https://merchant.example', 'CONTENT_LENGTH' => '512',
		) );

		self::assertSame( wc_get_checkout_url(), $result['redirect'] );
		self::assertSame( $expected_phone ?? '', $customer->phone );
		self::assertCount( $expected_calls, $calls );
		if ( $expected_calls ) {
			self::assertSame( array( 'install-one', $post['r'], $post['t'], 'woo-restored-checkout' ), $calls[0] );
		}
	}

	public function test_replays_the_basket_and_phone_and_records_fresh_checkout_activity(): void {
		$cart = new ResumeControllerCart();
		$customer = new ResumeControllerCustomer();
		$GLOBALS['arch035_wc']->customer = $customer;
		$post = $this->prepareRestorePost( $cart, str_repeat( 'B', 43 ),
			initial_message_sent: true, billing_phone_lookup: static fn (): string => '+12025550123', checkout_already_resumed: true );
		$result = $this->controller->handleRequest( 'POST', '/shop/', array(), $post, array(
			'HTTP_ORIGIN' => 'https://merchant.example', 'CONTENT_LENGTH' => '512',
		) );
		self::assertSame( wc_get_checkout_url(), $result['redirect'] );
		self::assertSame( 101, $cart->get_cart()[0]['product_id'] );
		self::assertSame( '+12025550123', $customer->phone );
		self::assertArrayNotHasKey( 'wc-checkout-draft', array_flip( $GLOBALS['resume_order_query']['status'] ) );
		self::assertSame( array( array( 'key' => CheckoutKey::ORDER_META, 'value' => 'woo-restored-checkout' ) ), $GLOBALS['resume_order_query']['meta_query'] );
		$queued_actions = $this->queuedActions();
		self::assertCount( 1, $queued_actions );
		$observation = $queued_actions[0]['args']['event'];
		self::assertSame( 'CHECKOUT_UPDATED', $observation['eventType'] );
		self::assertSame( 'woo-restored-checkout', $observation['checkoutKey'] );
		self::assertSame( $customer->phone, $observation['checkout']['contact']['phone'] );
		self::assertSame( '12025550123', $observation['checkout']['contact']['canonicalPhone'] );
		$cart->lines[0]['quantity'] = 2;
		$this->session->set( 'moda_interact_restore_nonce_v1', $this->nonceEvidence( $post['nonce'] ) );
		$result = $this->controller->handleRequest( 'POST', '/shop/', array(), $post, array(
			'HTTP_ORIGIN' => 'https://merchant.example', 'CONTENT_LENGTH' => '512',
		) );
		self::assertSame( wc_get_checkout_url(), $result['redirect'] );
		self::assertSame( 2, $cart->get_cart()[0]['quantity'] );
		$queued_actions = $this->queuedActions();
		self::assertCount( 2, $queued_actions );
		self::assertSame( 2, $queued_actions[1]['args']['event']['checkout']['items'][0]['quantity'] );
	}

	public function test_replay_denies_a_checkout_with_a_placed_woo_order(): void {
		$cart = new ResumeControllerCart();
		$post = $this->prepareRestorePost( $cart, str_repeat( 'B', 43 ), checkout_already_resumed: true,
			billing_phone_lookup: static function (): ?string { self::fail( 'An ordered checkout cannot look up billing details' ); } );
		$GLOBALS['resume_order_ids'] = array( 123 );
		$result = $this->controller->handleRequest( 'POST', '/shop/', array(), $post, array(
			'HTTP_ORIGIN' => 'https://merchant.example', 'CONTENT_LENGTH' => '512',
		) );
		self::assertSame( home_url( '/' ) . '?moda_interact_restore_unavailable=1', $result['redirect'] );
		self::assertSame( array(), $cart->get_cart() );
		self::assertSame( array(), $this->queuedActions() );
	}

	public static function nativeSessionContacts(): array {
		$guest = 't_' . str_repeat( 'a', 30 );
		return array(
			'original guest session' => array( 0, $guest, '0', 'woo-restored-checkout', 300, 'matched_checkout', 'matched_shopper' ),
			'original signed-in account' => array( 42, '42', '42', 'woo-restored-checkout', 300, 'matched_checkout', 'matched_shopper' ),
			'different checkout key' => array( 0, $guest, '0', 'woo-previous-checkout', 300, 'original_session_checkout_mismatch', null ),
			'no original cookie' => array( 0, null, null, null, 300, 'original_cookie_missing_or_invalid', null ),
			'expired cookie' => array( 0, $guest, '0', 'woo-restored-checkout', -300, 'original_cookie_expired', null ),
			'another account cookie' => array( 42, '43', '43', 'woo-restored-checkout', 300, 'original_cookie_shopper_mismatch', null ),
			'missing original session' => array( 0, $guest, null, null, 300, 'original_session_not_found', null ),
			'original session has no billing record' => array( 0, $guest, null, 'woo-restored-checkout', 300, 'matched_checkout', 'missing' ),
			'mismatched native billing owner' => array( 42, '42', '43', 'woo-restored-checkout', 300, 'matched_checkout', 'shopper_or_profile_version_mismatch' ),
		);
	}

	#[DataProvider( 'nativeSessionContacts' )]
	public function test_isolated_checkout_reads_only_its_verified_original_native_session( int $user_id, ?string $cookie_id, ?string $billing_owner, ?string $original_key, int $expiry, string $session_status, ?string $billing_status ): void {
		require_once dirname( __DIR__ ) . '/includes/Checkout/CheckoutRecoverySessionHandler.php';
		$session = new CheckoutRecoverySessionHandler();
		if ( null !== $cookie_id ) $session->original_cookie = array( $cookie_id, (string) ( time() + $expiry ) );
		if ( null !== $original_key ) {
			$session->stored_sessions[ $cookie_id ] = array(
				CheckoutKey::SESSION_FIELD => $original_key,
				'customer' => null === $billing_owner ? null : serialize( self::nativeBillingRecord( $billing_owner ) ),
			);
		}
		$previous_user_id = get_current_user_id();
		$GLOBALS['arch046_current_user_id'] = $user_id;
		try {
			$contact = CheckoutResumeContact::missingFields( $session, new ResumeControllerCustomer( $user_id ), null, 'woo-restored-checkout', 'recovery_456' );
			self::assertSame(
				'matched_shopper' === $billing_status ? array( 'firstName' => 'Jane', 'lastName' => 'Example', 'email' => 'shopper@example.test', 'phone' => '+447700900123' ) : array(),
				$contact
			);
			$notices = wc_get_logger()->notices;
			self::assertCount( 1, $notices );
			$original_lookup = $notices[0]['context']['original_session'];
			self::assertSame( $session_status, $original_lookup['status'] );
			self::assertSame( $billing_status, $original_lookup['billing_record_status'] ?? null );
			if ( null !== $billing_status ) {
				self::assertSame(
					'missing' === $billing_status ? array() : array( 'billing_first_name', 'billing_last_name', 'billing_email', 'billing_phone' ),
					$original_lookup['saved_billing_fields']
				);
			}
			self::assertStringNotContainsString( 'shopper@example.test', wp_json_encode( $notices ) );
			if ( null !== $cookie_id && str_starts_with( $cookie_id, 't_' ) ) {
				self::assertStringNotContainsString( $cookie_id, wp_json_encode( $notices ) );
			}
		} finally {
			$GLOBALS['arch046_current_user_id'] = $previous_user_id;
		}
	}

	private static function nativeBillingRecord( string $owner ): array {
		return array(
			'id' => $owner, 'date_modified' => '', 'first_name' => 'Jane', 'last_name' => 'Example',
			'email' => 'shopper@example.test', 'phone' => '+447700900123',
		);
	}

	public function test_merchant_email_uses_only_the_matched_native_session_even_if_checkout_already_has_an_email(): void {
		require_once dirname( __DIR__ ) . '/includes/Checkout/CheckoutRecoverySessionHandler.php';
		$key = 'woo-native-email-reference';
		$id = 't_' . str_repeat( 'e', 30 );
		$session = new CheckoutRecoverySessionHandler();
		$session->original_cookie = array( $id, (string) ( time() + 300 ) );
		$session->stored_sessions[ $id ] = array(
			CheckoutKey::SESSION_FIELD => $key,
			'customer' => serialize( self::nativeBillingRecord( '0' ) ),
			CheckoutResumeController::COMPLETED_SESSION_FIELD => serialize( array( 'checkoutKey' => $key, 'recoveryId' => 'recovery_456' ) ),
		);
		$GLOBALS['resume_native_email_sessions'] = $session->stored_sessions;
		try {
			self::assertNull( CheckoutResumeContact::readEmailForCheckout( $key ) );
			CheckoutResumeContact::missingFields( $session, new ResumeControllerCustomer( 0, 'already-filled@example.test' ), null, $key, 'a_different_recovery' );
			self::assertNull( CheckoutResumeContact::readEmailForCheckout( $key ) );
			$contact = CheckoutResumeContact::missingFields( $session, new ResumeControllerCustomer( 0, 'already-filled@example.test' ), null, $key, 'recovery_456' );
			self::assertArrayNotHasKey( 'email', $contact );
			self::assertSame( 'shopper@example.test', CheckoutResumeContact::readEmailForCheckout( $key ) );
			self::assertNull( CheckoutResumeContact::readEmailForCheckout( 'woo-other-checkout' ) );
			$GLOBALS['resume_native_email_sessions'][ $id ][ CheckoutKey::SESSION_FIELD ] = 'woo-other-checkout';
			self::assertNull( CheckoutResumeContact::readEmailForCheckout( $key ) );
			$GLOBALS['resume_native_email_sessions'][ $id ] = $session->stored_sessions[ $id ];
			$GLOBALS['resume_native_email_sessions'][ $id ]['customer'] = self::nativeBillingRecord( '42' );
			self::assertNull( CheckoutResumeContact::readEmailForCheckout( $key ) );
			$reference = 'moda_woo_checkout_email_session_' . hash( 'sha256', $key );
			self::assertStringNotContainsString( 'shopper@example.test', wp_json_encode( get_transient( $reference ) ) );
		} finally {
			unset( $GLOBALS['resume_native_email_sessions'] );
			delete_transient( 'moda_woo_checkout_email_session_' . hash( 'sha256', $key ) );
		}
	}

	public function test_restores_a_missing_phone_for_the_original_signed_in_shopper(): void {
		$key = 'woo-restored-checkout';
		$cart = new ResumeControllerCart();
		$post = $this->prepareRestorePost( $cart, str_repeat( 'B', 43 ) );
		$cart->add_to_cart( 101, 1 );
		$this->session->customer_id = 42;
		$this->session->set( CheckoutKey::SESSION_FIELD, $key );
		$customer = new ResumeControllerCustomer( 42, 'first@example.test', '+447700900123' );
		$GLOBALS['arch035_wc']->customer = $customer;
		$previous_user_id = get_current_user_id();
		$GLOBALS['arch046_current_user_id'] = 42;
		try {
			( new CheckoutCapture( new CheckoutActivityPublisher() ) )->capture();
			$customer->email = 'updated@example.test';
			$customer->phone = '';

			$result = $this->controller->handleRequest( 'POST', '/shop/', array(), $post, array(
				'HTTP_ORIGIN' => 'https://merchant.example', 'CONTENT_LENGTH' => '512',
			) );

			self::assertSame( wc_get_checkout_url(), $result['redirect'] );
			self::assertSame( '+447700900123', $customer->phone );
			self::assertSame( 'updated@example.test', $customer->email );
			self::assertSame( 1, $customer->save_calls );
		} finally {
			$GLOBALS['arch046_current_user_id'] = $previous_user_id;
		}
	}

	public function test_saved_contact_cannot_follow_a_signed_in_shopper_to_a_different_session_or_account(): void {
		$key = 'woo-restored-checkout';
		$session = $this->session;
		$shopper = new ResumeControllerCustomer( 42 );
		$other = new ResumeControllerCustomer( 43 );
		$previous_user_id = get_current_user_id();
		$GLOBALS['arch046_current_user_id'] = 42;
		try {
			CheckoutResumeContact::remember( $session, $shopper, $key, array( 'phone' => '+447700900123' ) );
			self::assertSame( array(), CheckoutResumeContact::missingFields( new ResumeControllerSession(), $shopper, 'woo-another-checkout', $key ) );
			$session->customer_id = 'another-session';
			self::assertSame( array(), CheckoutResumeContact::missingFields( $session, $shopper, $key, $key ) );

			$session->customer_id = 'guest-session';
			$GLOBALS['arch046_current_user_id'] = 43;
			self::assertSame( array(), CheckoutResumeContact::missingFields( $session, $other, $key, $key ) );
			self::assertSame( array(), CheckoutResumeContact::missingFields( $session, $shopper, $key, $key ) );
		} finally {
			$GLOBALS['arch046_current_user_id'] = $previous_user_id;
		}
	}

	public function test_completed_restore_keeps_the_historical_opt_in_for_its_own_checkout(): void {
		$post = $this->prepareRestorePost( new ResumeControllerCart(), str_repeat( 'B', 43 ), initial_message_sent: true );
		self::assertFalse( CheckoutResumeController::hasRecordedRecoveryOptIn() );

		$result = $this->controller->handleRequest( 'POST', '/shop/', array(), $post, array(
			'HTTP_ORIGIN' => 'https://merchant.example', 'CONTENT_LENGTH' => '512',
		) );

		self::assertSame( wc_get_checkout_url(), $result['redirect'] );
		self::assertTrue( CheckoutResumeController::hasRecordedRecoveryOptIn() );
		$this->session->set( CheckoutKey::SESSION_FIELD, 'woo-another-checkout' );
		self::assertFalse( CheckoutResumeController::hasRecordedRecoveryOptIn() );
	}

	public static function isolatedRestores(): array {
		return array(
			'guest unkeyed basket' => array( 0, null, true, true ),
			'signed-in empty checkout' => array( 42, 'woo-different-checkout', false, true ),
			'failed restore preserves active session' => array( 42, 'woo-different-checkout', true, false ),
		);
	}

	#[DataProvider( 'isolatedRestores' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_different_checkout_uses_a_separate_session( int $shopper, ?string $original_key, bool $has_items, bool $success ): void {
		$GLOBALS['arch046_current_user_id'] = $shopper;
		$cart = new ResumeControllerCart();
		if ( $has_items ) $cart->add_to_cart( 999, 1 );
		$original_items = $cart->lines;
		$post = $this->prepareRestorePost( $cart, str_repeat( 'B', 43 ), initial_message_sent: true );
		$original = new WC_Session_Handler();
		$original->set( CheckoutKey::SESSION_FIELD, $original_key );
		$GLOBALS['arch035_wc']->session = $original;
		$query = array_intersect_key( $post, array_flip( array( 'moda_interact_resume', 'r', 't' ) ) );
		$server = array( 'HTTP_ORIGIN' => 'https://merchant.example', 'CONTENT_LENGTH' => '512' );

		$landing = $this->controller->handleRequest( 'GET', '/shop/', $query, array(), array() );
		preg_match( '/name="nonce" value="([^"]+)"/', $landing['body'], $nonce );
		$post['nonce'] = $nonce[1];
		$post['confirm'] = 'restore';

		$fork = $this->controller->handleRequest( 'POST', '/shop/', array(), $post, $server );
		self::assertSame( 200, $fork['status'] );
		self::assertStringContainsString( 'name="confirm" value="isolated"', $fork['body'] );
		self::assertStringContainsString( 'form.submit()', $fork['body'] );
		self::assertSame( $original_items, $cart->lines );
		self::assertSame( array(), $this->queuedActions() );
		preg_match( '/name="nonce" value="([^"]+)"/', $fork['body'], $nonce );
		$post['nonce'] = $nonce[1];
		$post['confirm'] = 'isolated';
		$_COOKIE = array( 'wp_woocommerce_session_original' => 'original-cookie' ) + $GLOBALS['resume_test_cookies'];
		self::assertSame( 'WC_Session_Handler', CheckoutRecoverySession::selectHandler( 'WC_Session_Handler' ) );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST = $post;
		$handler = CheckoutRecoverySession::selectHandler( 'WC_Session_Handler' );
		$isolated = new $handler();
		$isolated->init();
		self::assertNotSame( $original->get_customer_id(), $isolated->get_customer_id() );
		$GLOBALS['arch035_wc']->session = $isolated;
		$restored = new ResumeControllerCart();
		$GLOBALS['arch035_wc']->cart = $restored;
		if ( ! $success ) $GLOBALS['restore_test_products'] = array();

		$result = $this->controller->handleRequest( 'POST', '/shop/', array(), $post, $server );
		self::assertSame( $original_items, $cart->lines );
		self::assertSame( $original_key, $original->get( CheckoutKey::SESSION_FIELD ) );
		self::assertSame( 'original-cookie', $_COOKIE['wp_woocommerce_session_original'] );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_COOKIE = $GLOBALS['resume_test_cookies'];
		if ( $success ) {
			self::assertSame( wc_get_checkout_url(), $result['redirect'] );
			self::assertSame( array( 101 ), array_column( $restored->lines, 'product_id' ) );
			self::assertSame( 'woo-restored-checkout', $isolated->get( CheckoutKey::SESSION_FIELD ) );
			self::assertSame( $isolated->get_customer_id(), CheckoutRecoverySession::selection()['id'] );
			self::assertTrue( CheckoutResumeController::hasRecordedRecoveryOptIn() );
			self::assertCount( 1, $this->queuedActions() );
		} else {
			self::assertSame( home_url( '/' ) . '?moda_interact_restore_unavailable=basket', $result['redirect'] );
			self::assertSame( array(), $restored->lines );
			self::assertNull( CheckoutRecoverySession::selection() );
		}
	}

	public function test_saved_guest_contact_is_unavailable_after_session_or_account_change(): void {
		$key = 'woo-restored-checkout';
		$guest = new ResumeControllerCustomer();
		CheckoutResumeContact::remember( $this->session, $guest, $key, array(
			'email' => 'shopper@example.test', 'phone' => '+447700900123',
		) );
		self::assertSame( array(), CheckoutResumeContact::missingFields( $this->session, new ResumeControllerCustomer( 5 ), $key, $key ) );
		$this->session->customer_id = 'different-session';
		self::assertSame( array(), CheckoutResumeContact::missingFields( $this->session, $guest, $key, $key ) );
	}

	public function test_unavailable_recovery_link_redirects_to_the_homepage_with_a_public_notice_marker(): void {
		$cart = new ResumeControllerCart();
		$post = $this->prepareRestorePost( $cart, str_repeat( 'C', 43 ), array(), null, static function (): array {
			throw new ModaApiClientException( 'not_found', 404, 'restore_unavailable' );
		} );
		$result = $this->controller->handleRequest( 'POST', '/shop/', array(), $post, array(
			'HTTP_ORIGIN' => 'https://merchant.example',
			'CONTENT_LENGTH' => '512',
		) );

		self::assertSame( 303, $result['status'] );
		self::assertSame( home_url( '/' ) . '?moda_interact_restore_unavailable=1', $result['redirect'] );
		self::assertSame( 'no-store', $result['headers']['Cache-Control'] );
		self::assertSame( 'no-referrer', $result['headers']['Referrer-Policy'] );
		self::assertSame( array(), $cart->lines );
		self::assertSame( array(), $GLOBALS['arch035_queued'] );
	}

	public function test_homepage_notice_only_renders_for_known_failure_reasons(): void {
		$previous_query = $_GET;
		ob_start();
		try {
			$_GET = array();
			$this->controller->renderUnavailableNotice();
			self::assertSame( '', ob_get_contents() );

			$_GET = array( 'moda_interact_restore_unavailable' => '1' );
			$this->controller->renderUnavailableNotice();
			$notice = ob_get_contents();
			self::assertStringContainsString( 'This recovery link can no longer restore your basket.', $notice );
			self::assertStringContainsString( '<button type="button" hidden>Close</button>', $notice );
			ob_clean();
			$_GET = array( 'moda_interact_restore_unavailable' => 'session' );
			$this->controller->renderUnavailableNotice();
			self::assertStringContainsString( 'Your checkout session could not be confirmed.', ob_get_contents() );
			ob_clean();
			$_GET = array( 'moda_interact_restore_unavailable' => '<script>' );
			$this->controller->renderUnavailableNotice();
			self::assertSame( '', ob_get_contents() );
		} finally {
			ob_end_clean();
			$_GET = $previous_query;
		}
	}

	private function nonceEvidence( string $nonce ): array {
		return array(
			'digest' => hash( 'sha256', $nonce ),
			'issuedAt' => time(),
			'link' => hash( 'sha256', 'recovery_456:' . str_repeat( 'A', 43 ) ),
		);
	}

	private function prepareRestorePost( ResumeControllerCart $cart, string $nonce, array $coupon_codes = array(), ?array $offer = null, ?callable $resolver = null, ?bool $initial_message_sent = null, ?callable $billing_phone_lookup = null, bool $checkout_already_resumed = false ): array {
		$GLOBALS['restore_test_products'] = array( 101 => new WC_Product_Simple( 101 ) );
		$GLOBALS['arch035_wc']->cart = $cart;
		$prior_nonce = $this->nonceEvidence( $nonce );
		$this->session->values = array(
			'moda_interact_restore_nonce_v1' => $prior_nonce,
			'moda_interact_checkout_last_capture_v1' => array( 'checkoutKey' => 'woo-existing-checkout', 'fingerprint' => 'prior-fingerprint' ),
			'moda_interact_restore_completed_v1' => array( 'recoveryId' => 'previous-recovery', 'completedAt' => 123 ),
		);
		if ( $cart->lines ) $this->session->set( CheckoutKey::SESSION_FIELD, 'woo-restored-checkout' );
		$connection = array(
			'schemaVersion' => 1, 'installationId' => 'install-one', 'shopId' => 'shop-one',
			'canonicalSiteUrl' => 'https://merchant.example/shop',
			'credential' => Base64Url::encode( str_repeat( "\x02", 32 ) ), 'credentialVersion' => 1,
			'connectedAt' => '2026-10-20T12:00:00.000Z',
		);
		$GLOBALS['moda_interact_options'][ InstallationStore::OPTION_NAME ] = $connection;
		$response = json_decode( file_get_contents( __DIR__ . '/fixtures/woo-restore-v1.json' ), true )['eligibleResolveResponse'];
		$response['checkoutKey'] = 'woo-restored-checkout';
		$response['snapshot'] = array( 'schemaVersion' => 'woo.cart-restore.v1', 'kind' => 'supported', 'appliedCouponCodes' => $coupon_codes,
			'lines' => array( array( 'productId' => '101', 'quantity' => 1 ) ) );
		$response['outreachOffer'] = $offer ?? array( 'kind' => 'NONE', 'reason' => 'NO_CONFIRMED_OFFER' );
		if ( null !== $initial_message_sent ) $response['initialMessageSent'] = $initial_message_sent;
		if ( $checkout_already_resumed ) $response['checkoutAlreadyResumed'] = true;
		$capture = new CheckoutCapture( new CheckoutActivityPublisher() );
		$this->controller = new CheckoutResumeController( $capture, new CheckoutCartRestorer( $capture ), new InstallationStore(),
			$resolver ?? function () use ( $response ): array { ++$this->resolve_count; return $response; },
			new SiteIdentity( ModaApiConfiguration::MODE_LOCAL_DEVELOPMENT, static fn() => array( '127.0.0.1' ) ),
			$billing_phone_lookup ?? static fn (): ?string => null );
		return array( 'moda_interact_resume' => '1', 'r' => 'recovery_456', 't' => str_repeat( 'A', 43 ), 'nonce' => $nonce, 'confirm' => 'replace' );
	}
}
