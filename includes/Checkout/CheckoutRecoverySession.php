<?php

namespace ModaInteract\WooCommerce\Checkout;

defined( 'ABSPATH' ) || exit;

use ModaInteract\WooCommerce\Security\Base64Url;

/** Uses distinct Woo session rows and keeps the original Woo cart cookie intact. */
final class CheckoutRecoverySession {
	private const PENDING_COOKIE = 'wp_woocommerce_session_moda_pending_';
	private const ACTIVE_COOKIE = 'wp_woocommerce_session_moda_recovery_';
	public const LIFETIME = 172800;

	public static function register(): void {
		add_filter( 'woocommerce_session_handler', array( self::class, 'selectHandler' ), 10, 1 );
	}

	public static function selectHandler( string $handler ): string {
		if ( 'WC_Session_Handler' !== ltrim( $handler, '\\' ) ) return $handler;
		if ( null === self::selection() || ! class_exists( '\\WC_Session_Handler' ) ) return $handler;
		require_once __DIR__ . '/CheckoutRecoverySessionHandler.php';
		return CheckoutRecoverySessionHandler::class;
	}

	public static function selection(): ?array {
		// Pending carts are visible only to the explicit internal restoration POST.
		$method = sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- The POST is matched to the signed session cookie, link fingerprint and session nonce below.
		$post = wp_unslash( $_POST );
		if ( 'POST' === $method && '1' === ( $post['moda_interact_resume'] ?? null ) &&
			'isolated' === ( $post['confirm'] ?? null ) ) {
			$link = is_string( $post['r'] ?? null ) && is_string( $post['t'] ?? null )
				? self::linkFingerprint( $post['r'], $post['t'] ) : null;
			$nonce = $post['nonce'] ?? null;
			$pending = self::read( self::PENDING_COOKIE );
			if ( null !== $pending && $pending['link'] === $link && is_string( $nonce ) && hash_equals( $pending['nonce'], $nonce ) ) {
				return $pending;
			}
		}
		return self::read( self::ACTIVE_COOKIE );
	}

	public static function linkFingerprint( string $recovery_id, string $token ): string {
		return hash( 'sha256', $recovery_id . ':' . $token );
	}

	public static function begin( object $session, string $link ): ?string {
		if ( ! in_array( get_class( $session ), array( 'WC_Session_Handler', CheckoutRecoverySessionHandler::class ), true ) ) return null;
		$nonce = Base64Url::encode( random_bytes( 32 ) );
		$issued = self::write( self::PENDING_COOKIE, array(
			'id' => 't_' . bin2hex( random_bytes( 15 ) ),
			'link' => $link,
			'nonce' => $nonce,
		), time() + 300 );
		return $issued ? $nonce : null;
	}

	public static function accepts( mixed $session, string $link, string $nonce ): bool {
		$pending = self::read( self::PENDING_COOKIE );
		return ! headers_sent() && $session instanceof CheckoutRecoverySessionHandler && null !== $pending &&
			$session->get_customer_id() === $pending['id'] &&
			$pending['link'] === $link && hash_equals( $pending['nonce'], $nonce );
	}

	public static function activate( string $id ): bool {
		$pending = self::read( self::PENDING_COOKIE );
		if ( null === $pending || $pending['id'] !== $id ) return false;
		if ( ! self::write( self::ACTIVE_COOKIE, array( 'id' => $id ), time() + self::LIFETIME ) ) return false;
		self::discardPending();
		return true;
	}

	public static function discardPending(): void {
		self::clear( self::PENDING_COOKIE );
	}

	public static function forget( string $id ): void {
		foreach ( array( self::PENDING_COOKIE, self::ACTIVE_COOKIE ) as $cookie ) {
			if ( ( self::read( $cookie )['id'] ?? null ) === $id ) self::clear( $cookie );
		}
	}

	private static function name( string $cookie ): string {
		return $cookie . ( defined( 'COOKIEHASH' ) ? COOKIEHASH : '' );
	}

	private static function read( string $cookie ): ?array {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The cookie is authenticated and schema-validated below without rewriting its signed contents.
		$value = wp_unslash( $_COOKIE[ self::name( $cookie ) ] ?? null );
		if ( ! is_string( $value ) || strlen( $value ) > 768 || ! function_exists( 'wp_salt' ) ) return null;
		$parts = explode( '.', $value, 2 );
		if ( 2 !== count( $parts ) ) return null;
		list( $encoded, $tag ) = $parts;
		if ( ! hash_equals( self::tag( $cookie, $encoded ), $tag ) ) return null;
		$decoded = Base64Url::decode( $encoded );
		$scope = null === $decoded ? null : json_decode( $decoded, true );
		if ( ! is_array( $scope ) || ! is_int( $scope['expires'] ?? null ) || $scope['expires'] <= time() ||
			( $scope['shopper'] ?? null ) !== get_current_user_id() ||
			! is_string( $scope['id'] ?? null ) || 1 !== preg_match( '/^t_[a-f0-9]{30}$/D', $scope['id'] ) ) return null;
		if ( self::PENDING_COOKIE === $cookie && ( ! is_string( $scope['link'] ?? null ) || ! is_string( $scope['nonce'] ?? null ) ) ) return null;
		return $scope;
	}

	private static function write( string $cookie, array $scope, int $expiry ): bool {
		if ( headers_sent() || ! function_exists( 'wc_setcookie' ) || ! function_exists( 'wp_salt' ) ) return false;
		$encoded = Base64Url::encode( json_encode( $scope + array( 'shopper' => get_current_user_id(), 'expires' => $expiry ), JSON_THROW_ON_ERROR ) );
		wc_setcookie( self::name( $cookie ), $encoded . '.' . self::tag( $cookie, $encoded ), $expiry, is_ssl(), true );
		return true;
	}

	private static function clear( string $cookie ): void {
		$name = self::name( $cookie );
		if ( isset( $_COOKIE[ $name ] ) && function_exists( 'wc_setcookie' ) ) {
			wc_setcookie( $name, '', time() - 3600, is_ssl(), true );
			unset( $_COOKIE[ $name ] );
		}
	}

	private static function tag( string $cookie, string $encoded ): string {
		return hash_hmac( 'sha256', self::name( $cookie ) . ':' . $encoded, wp_salt( 'auth' ) );
	}
}
