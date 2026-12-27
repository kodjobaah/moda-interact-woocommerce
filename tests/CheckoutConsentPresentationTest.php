<?php

use ModaInteract\WooCommerce\Checkout\CheckoutConsentPresentation;
use ModaInteract\WooCommerce\Checkout\CheckoutResumeController;
use ModaInteract\WooCommerce\Checkout\CheckoutKey;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/includes/Checkout/CheckoutConsentPresentation.php';
require_once __DIR__ . '/fixtures/Arch046CheckoutTestFakes.php';

if ( ! function_exists( 'is_checkout' ) ) {
	function is_checkout() { return $GLOBALS['arch046_checkout_page'] ?? false; }
}
if ( ! function_exists( 'is_order_received_page' ) ) {
	function is_order_received_page() { return $GLOBALS['arch046_order_received'] ?? false; }
}
if ( ! function_exists( 'is_checkout_pay_page' ) ) {
	function is_checkout_pay_page() { return $GLOBALS['arch046_order_pay'] ?? false; }
}

final class CheckoutConsentPresentationTest extends TestCase {
	protected function setUp(): void {
		$GLOBALS['moda_interact_is_admin'] = false;
		$GLOBALS['arch046_checkout_page'] = true;
		$GLOBALS['arch046_order_received'] = false;
		$GLOBALS['arch046_order_pay'] = false;
	}

	protected function tearDown(): void {
		$GLOBALS['moda_interact_is_admin'] = true;
		$GLOBALS['arch046_checkout_page'] = false;
	}

	public function test_native_woocommerce_fields_replace_custom_block_injection(): void {
		$reflection = new ReflectionClass( CheckoutConsentPresentation::class );
		self::assertFalse( $reflection->hasMethod( 'insertCheckoutConsentBlock' ) );
		self::assertFalse( $reflection->hasMethod( 'registerCheckoutBlock' ) );
		self::assertFalse( $reflection->hasMethod( 'enqueueBlockEditor' ) );
		self::assertTrue( $reflection->hasMethod( 'enqueue' ) );
	}

	public function test_presentation_eligibility_failure_does_not_break_checkout(): void {
		$presenter = new CheckoutConsentPresentation( static function (): bool {
			throw new \RuntimeException( 'test hosted feature timeout' );
		} );
		$check = new ReflectionMethod( CheckoutConsentPresentation::class, 'isCheckoutEnabled' );
		self::assertFalse( $check->invoke( $presenter ) );
		self::assertFalse( $check->invoke( $presenter ) );
	}

	public function test_request_scoped_local_decision_is_shared_without_blocking_checkout(): void {
		$reads = 0;
		$presenter = new CheckoutConsentPresentation( static function () use ( &$reads ): bool {
			++$reads;
			return true;
		} );
		$check = new ReflectionMethod( CheckoutConsentPresentation::class, 'isCheckoutEnabled' );
		self::assertTrue( $check->invoke( $presenter ) );
		self::assertTrue( $check->invoke( $presenter ) );
		self::assertSame( 1, $reads );
		$GLOBALS['arch046_order_received'] = true;
		self::assertFalse( $check->invoke( $presenter ) );
	}

	public function test_checkout_shows_sent_recovery_opt_in_as_a_read_only_record(): void {
		$session = new Arch046Session();
		$previous_woo = $GLOBALS['arch046_woo'] ?? null;
		$previous_capture_woo = $GLOBALS['arch035_wc'] ?? null;
		$GLOBALS['arch046_woo'] = $GLOBALS['arch035_wc'] = (object) array( 'session' => $session );
		try {
			$key = 'woo-restored-checkout';
			$session->set( CheckoutKey::SESSION_FIELD, $key );
			$presenter = new CheckoutConsentPresentation( static fn(): bool => true );
			$form = '<form></form>';
			self::assertSame( $form, $presenter->prependBlocksOptInRecord( $form ) );
			self::assertFalse( CheckoutResumeController::hasRestoredCheckout() );

			$session->set( 'moda_interact_restore_completed_v1', array(
				'checkoutKey' => $key,
			) );
			self::assertTrue( CheckoutResumeController::hasRestoredCheckout() );
			self::assertSame( $form, $presenter->prependBlocksOptInRecord( $form ) );
			$session->set( 'moda_interact_restore_completed_v1', array(
				'checkoutKey' => $key,
				'initialMessageSent' => true,
			) );
			$markup = $presenter->prependBlocksOptInRecord( $form );
			self::assertStringContainsString( 'WhatsApp opt-in was recorded when the recovery message was sent.', $markup );
			self::assertStringNotContainsString( '<input', $markup );
			self::assertStringEndsWith( $form, $markup );

			$session->set( CheckoutKey::SESSION_FIELD, 'woo-new-checkout' );
			self::assertSame( $form, $presenter->prependBlocksOptInRecord( $form ) );
			self::assertFalse( CheckoutResumeController::hasRestoredCheckout() );
		} finally {
			$GLOBALS['arch046_woo'] = $previous_woo;
			$GLOBALS['arch035_wc'] = $previous_capture_woo;
		}
	}

	public function test_choice_scope_survives_checkout_key_creation_but_fences_another_checkout(): void {
		$session = new Arch046Session();
		$previous_woo = $GLOBALS['arch046_woo'] ?? null;
		$previous_capture_woo = $GLOBALS['arch035_wc'] ?? null;
		$GLOBALS['arch046_woo'] = $GLOBALS['arch035_wc'] = (object) array( 'session' => $session );
		try {
			$presenter = new CheckoutConsentPresentation( static fn(): bool => true );
			$read = new ReflectionMethod( CheckoutConsentPresentation::class, 'choiceScope' );
			$scope = $read->invoke( $presenter );
			self::assertIsString( $scope );
			self::assertNull( CheckoutKey::existing() );
			$session->set( CheckoutKey::SESSION_FIELD, 'woo-original-checkout' );
			self::assertSame( $scope, $read->invoke( $presenter ) );
			self::assertTrue( CheckoutConsentPresentation::acceptsChoiceScope( $scope ) );

			$session->set( CheckoutKey::SESSION_FIELD, 'woo-other-checkout' );
			self::assertFalse( CheckoutConsentPresentation::acceptsChoiceScope( $scope ) );
			$next = $read->invoke( $presenter );
			self::assertNotSame( $scope, $next );
			$presenter->endChoiceScope();
			self::assertFalse( CheckoutConsentPresentation::acceptsChoiceScope( $next ) );
		} finally {
			$GLOBALS['arch046_woo'] = $previous_woo;
			$GLOBALS['arch035_wc'] = $previous_capture_woo;
		}
	}
}
