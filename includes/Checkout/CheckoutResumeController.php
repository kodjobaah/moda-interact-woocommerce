<?php

namespace ModaInteract\WooCommerce\Checkout;

defined( 'ABSPATH' ) || exit;

use ModaInteract\WooCommerce\Api\ModaApiClient;
use ModaInteract\WooCommerce\Api\ModaApiClientException;
use ModaInteract\WooCommerce\Api\ModaApiConfiguration;
use ModaInteract\WooCommerce\Api\WooRestoreResolveResponseValidator;
use ModaInteract\WooCommerce\Connection\InstallationStore;
use ModaInteract\WooCommerce\Connection\SiteIdentity;

final class CheckoutResumeController {
	private const NONCE_SESSION_FIELD = 'moda_interact_restore_nonce_v1';
	public const COMPLETED_SESSION_FIELD = 'moda_interact_restore_completed_v1';
	private const NONCE_TTL_SECONDS = 900;
	private const UNAVAILABLE_NOTICE_QUERY = 'moda_interact_restore_unavailable';
	private readonly ?\Closure $resolver;
	private readonly ?\Closure $billing_phone_lookup;

	public function __construct(
		private readonly CheckoutCapture $capture,
		private readonly CheckoutCartRestorer $restorer,
		private readonly ?InstallationStore $installations = null,
		?callable $resolver = null,
		private readonly ?SiteIdentity $site_identity = null,
		?callable $billing_phone_lookup = null
	) {
		$this->resolver = null === $resolver ? null : \Closure::fromCallable( $resolver );
		$this->billing_phone_lookup = null === $billing_phone_lookup ? null : \Closure::fromCallable( $billing_phone_lookup );
	}

	public function register(): void {
		add_action( 'template_redirect', array( $this, 'dispatch' ), 0, 0 );
		add_action( 'wp_footer', array( $this, 'renderUnavailableNotice' ), 10, 0 );
	}

	/** Historical information scoped to the successfully restored Woo checkout. */
	public static function hasRecordedRecoveryOptIn(): bool {
		return true === ( self::completedForCurrentCheckout()['initialMessageSent'] ?? null );
	}

	public static function hasRestoredCheckout(): bool {
		return null !== self::completedForCurrentCheckout();
	}

	private static function completedForCurrentCheckout(): ?array {
		$completed = self::session()?->get( self::COMPLETED_SESSION_FIELD );
		$key = CheckoutKey::existing();
		return null !== $key && is_array( $completed ) && ( $completed['checkoutKey'] ?? null ) === $key ? $completed : null;
	}

	public function dispatch(): void {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The parsed path must match the store home path before handling a recovery.
		$uri = (string) wp_unslash( $_SERVER['REQUEST_URI'] ?? '/' );
		$path = (string) ( wp_parse_url( $uri, PHP_URL_PATH ) ?? '/' );
		$method = strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ) );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- parseQuery() rejects duplicate fields and the dispatcher validates the link token without rewriting it.
		$query = isset( $_SERVER['QUERY_STRING'] ) ? self::parseQuery( (string) wp_unslash( $_SERVER['QUERY_STRING'] ) ) : array();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handleRequest() verifies the recovery session nonce before processing a POST.
		$result = $this->handleRequest( $method, $path, $query, wp_unslash( $_POST ), wp_unslash( $_SERVER ) );
		if ( null === $result ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only controls caching for a read-only notice.
			if ( null !== self::failureMessage( sanitize_text_field( wp_unslash( $_GET[ self::UNAVAILABLE_NOTICE_QUERY ] ?? '' ) ) ) ) nocache_headers();
			return;
		}
		foreach ( $result['headers'] as $name => $value ) header( $name . ': ' . $value, true );
		if ( isset( $result['redirect'] ) ) {
			wp_safe_redirect( $result['redirect'], $result['status'] );
			exit;
		}
		if ( function_exists( 'status_header' ) ) status_header( $result['status'] );
		if ( 'HEAD' !== $method && '' !== $result['body'] ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- confirmationPage() escapes each inserted field and includes the confirmation script.
			echo $result['body'];
		}
		exit;
	}

	/** Small testable dispatcher; a null result means this is an ordinary request. */
	public function handleRequest( string $method, string $path, array $query, array $post, array $server ): ?array {
		if ( ! self::isHomePath( $path ) || ( ! array_key_exists( 'moda_interact_resume', $query ) && ! array_key_exists( 'moda_interact_resume', $post ) ) ) return null;
		$headers = array( 'Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer' );
		if ( 'HEAD' === $method ) return array( 'status' => 200, 'headers' => $headers, 'body' => '' );
		if ( 'GET' === $method ) {
			if ( ! self::validLinkFields( $query ) ) return self::notRestored( $headers, '1' );
			if ( preg_match( '/prefetch|prerender|preview/i', ( $server['HTTP_SEC_PURPOSE'] ?? '' ) . ' ' . ( $server['HTTP_PURPOSE'] ?? '' ) ) ) {
				return array( 'status' => 200, 'headers' => $headers, 'body' => '' );
			}
			try {
				$session = self::session();
				if ( ! $session || ! method_exists( $session, 'set' ) ) return self::notRestored( $headers, 'session' );
				$automatic = '?1' === ( $server['HTTP_SEC_FETCH_USER'] ?? null ) &&
					'document' === ( $server['HTTP_SEC_FETCH_DEST'] ?? null ) &&
					'navigate' === ( $server['HTTP_SEC_FETCH_MODE'] ?? null );
				return self::requestRestore( $headers, $session, $query['r'], $query['t'], $automatic );
			} catch ( \Throwable $error ) {
				self::log( 'restore_landing_unavailable', $error );
				return self::notRestored( $headers, 'temporary' );
			}
		}
		if ( 'POST' !== $method ) return self::notRestored( $headers, 'session' );
		return $this->handlePost( $post, $server, $headers );
	}

	private function handlePost( array $post, array $server, array $headers ): array {
		$content_length = $server['CONTENT_LENGTH'] ?? '0';
		if ( ! self::validPostFields( $post ) || ! in_array( $post['confirm'], array( 'restore', 'replace', 'isolated' ), true ) || ! self::sameOrigin( $server ) ||
			! is_string( $content_length ) || ! ctype_digit( $content_length ) || (int) $content_length > 2048 ) return self::notRestored( $headers, 'session' );
		$isolated = 'isolated' === $post['confirm'];
		$accepted_fork = false;
		$already_restored = false;
		try {
			$session = self::session();
			$nonce = $post['nonce'];
			$link = CheckoutRecoverySession::linkFingerprint( $post['r'], $post['t'] );
			if ( $isolated ) {
				$accepted_fork = CheckoutRecoverySession::accepts( $session, $link, $nonce );
				if ( ! $accepted_fork ) return self::notRestored( $headers, 'session' );
			} elseif ( ! self::validNonce( $session, $link, $nonce ) ) {
				return self::notRestored( $headers, 'session' );
			}
			$prior_session_state = self::snapshotSessionState( $session );
			$session->set( self::NONCE_SESSION_FIELD, null );
			$store = $this->installations ?? new InstallationStore();
			$installation = $store->read();
			if ( 'valid' !== ( $installation['state'] ?? null ) ||
				! self::siteMatches( $installation['record'] ) ) return self::notRestored( $headers, 'store' );
			$existing_key = $session->get( CheckoutKey::SESSION_FIELD );
			if ( null !== $existing_key && ! CheckoutKey::valid( $existing_key ) ) {
				return self::notRestored( $headers, 'session' );
			}
			$cart = WC()->cart ?? null;
			$customer = WC()->customer ?? null;
			if ( ! is_callable( array( $cart, 'get_cart' ) ) ) return self::notRestored( $headers, 'session' );
			$has_items = ! empty( $cart->get_cart() );
			$completed = $session->get( self::COMPLETED_SESSION_FIELD );
			// Reopening a restored checkout should preserve the shopper's subsequent edits.
			$already_restored = $has_items && null !== $existing_key && is_array( $completed ) &&
				( $completed['checkoutKey'] ?? null ) === $existing_key &&
				( $completed['link'] ?? null ) === $link;
			$reopened_contact = null;
			if ( $already_restored ) {
				// Older restored sessions can return to checkout even if the API
				// cannot refresh the message flag. Inspect the verified session first.
				$reopened_contact = CheckoutResumeContact::missingFields( $session, $customer, $existing_key, $existing_key, $post['r'] );
				$hosted_contact = $this->lookupBillingPhone( $customer, $reopened_contact, $installation['record'], $post, $existing_key );
				try {
					// Refresh the inactivity window using the shopper's current basket.
					$this->capture->captureResumption( $existing_key, $reopened_contact + $hosted_contact );
				} catch ( \Throwable $error ) {
					self::log( 'restore_capture_failed', $error );
				}
				if ( is_bool( $completed['initialMessageSent'] ?? null ) ) {
					self::applyContact( $customer, $reopened_contact + $hosted_contact );
					return self::checkoutRedirect( $headers, $session, $isolated );
				}
				// Phone prefill is independent of refreshing historical WhatsApp state.
				self::applyContact( $customer, array_intersect_key( $reopened_contact + $hosted_contact, array( 'phone' => true ) ) );
			}
			$response = ( $this->resolver ?? self::defaultResolver() )( $installation['record'], $post['r'], $post['t'] );
			$initial_message_sent = $response['initialMessageSent'] ?? null;
			$checkout_already_resumed = true === ( $response['checkoutAlreadyResumed'] ?? null );
			unset( $response['initialMessageSent'], $response['checkoutAlreadyResumed'] );
			$encoded = wp_json_encode( $response );
			$decoded = is_string( $encoded ) ? json_decode( $encoded ) : null;
			if ( ! WooRestoreResolveResponseValidator::isValid( $decoded, $post['r'] ) ) {
				return $already_restored ? self::checkoutRedirect( $headers, $session, $isolated ) : self::notRestored( $headers, 'temporary' );
			}
			if ( $checkout_already_resumed && CheckoutKey::hasPlacedOrder( $response['checkoutKey'] ) ) {
				return self::notRestored( $headers, '1' );
			}
			if ( $has_items && $existing_key === $response['checkoutKey'] &&
				is_array( $completed ) && ( $completed['recoveryId'] ?? null ) === $post['r'] ) {
				if ( is_bool( $initial_message_sent ) ) {
					$completed['initialMessageSent'] = $initial_message_sent;
					$completed['checkoutKey'] = $existing_key;
					$completed['link'] = $link;
					$session->set( self::COMPLETED_SESSION_FIELD, $completed );
				}
				$contact = $reopened_contact;
				if ( null === $contact ) {
					$contact = CheckoutResumeContact::missingFields( $session, $customer, $existing_key, $response['checkoutKey'], $post['r'] );
					$contact += $this->lookupBillingPhone( $customer, $contact, $installation['record'], $post, $response['checkoutKey'] );
				}
				self::applyContact( $customer, $contact );
				return self::checkoutRedirect( $headers, $session, $isolated );
			}
			if ( ( $has_items || null !== $existing_key ) && $existing_key !== $response['checkoutKey'] ) {
				// Let Woo load the new session before initializing its cart on the next request.
				$fork_nonce = $isolated ? null : CheckoutRecoverySession::begin( $session, $link );
				return null === $fork_nonce ? self::notRestored( $headers, 'session' ) :
					self::restoreForm( $headers, $post['r'], $post['t'], $fork_nonce, 'isolated', true );
			}
			$contact = CheckoutResumeContact::missingFields( $session, $customer, $existing_key, $response['checkoutKey'], $post['r'] );
			$reached_commit = false;
			$restored = $this->restorer->restore( $response['snapshot'], function () use ( $session, $response, $post, $link, $initial_message_sent, $prior_session_state, $customer, $installation, &$contact, &$reached_commit ): bool {
				$reached_commit = true;
				try {
					$session->set( CheckoutKey::SESSION_FIELD, $response['checkoutKey'] );
					$session->set( self::COMPLETED_SESSION_FIELD, array(
						'recoveryId' => $post['r'],
						'completedAt' => time(),
						'checkoutKey' => $response['checkoutKey'],
						'link' => $link,
						'initialMessageSent' => $initial_message_sent,
					) );
					if ( method_exists( $session, 'set_customer_session_cookie' ) ) $session->set_customer_session_cookie( true );
				} catch ( \Throwable $error ) {
					self::log( 'restore_session_commit_failed', $error );
					self::rollbackSessionState( $session, $prior_session_state );
					return false;
				}
				if ( method_exists( $session, 'save_data' ) ) {
					try {
						$session->save_data();
					} catch ( \Throwable $error ) {
						self::log( 'restore_session_persistence_failed', $error );
						self::rollbackSessionState( $session, $prior_session_state );
						return false;
					}
				}
				try {
					$contact += $this->lookupBillingPhone( $customer, $contact, $installation['record'], $post, $response['checkoutKey'] );
					if ( ! $this->capture->captureResumption( $response['checkoutKey'], $contact ) ) throw new \RuntimeException( 'restore_capture_rejected' );
				} catch ( \Throwable $error ) {
					self::log( 'restore_capture_failed', $error );
					self::rollbackSessionState( $session, $prior_session_state );
					return false;
				}
				return true;
			}, $response['outreachOffer'] );
			if ( ! $restored ) return self::notRestored( $headers, $reached_commit ? 'temporary' : 'basket' );
			self::applyContact( $customer, $contact );
			try {
				( new CheckoutCouponOutcomeHandler() )->handle( $restored );
				( new CheckoutOutreachCouponChoice() )->record( $restored['outreachOffer'] ?? null, $post['r'], $response['checkoutKey'] );
			} catch ( \Throwable $error ) {
				self::log( 'restore_coupon_notice_failed', $error );
			}
			return self::checkoutRedirect( $headers, $session, $isolated );
		} catch ( \Throwable $error ) {
			if ( $already_restored ) return self::checkoutRedirect( $headers, $session, $isolated );
			if ( $error instanceof ModaApiClientException && 404 === $error->http_status &&
				'restore_unavailable' === $error->remote_error ) {
				return self::notRestored( $headers, '1' );
			}
			self::log( 'restore_confirmation_failed', $error );
			return self::notRestored( $headers, 'temporary' );
		} finally {
			if ( $accepted_fork ) CheckoutRecoverySession::discardPending();
		}
	}

	private function lookupBillingPhone( mixed $customer, array $contact, array $connection, array $post, string $checkout_key ): array {
		try {
			if ( isset( $contact['phone'] ) || ! CheckoutResumeContact::needsBillingPhone( $customer ) ) return array();
			$phone = null !== $this->billing_phone_lookup
				? ( $this->billing_phone_lookup )( $connection, $post['r'], $post['t'], $checkout_key )
				: ( new ModaApiClient( ModaApiConfiguration::fromServerConfiguration() ) )
					->readWooRecoveryBillingPhone( $connection, $post['r'], $post['t'], $checkout_key );
			CheckoutDiagnosticLogger::recordBillingPhoneLookup( $post['r'], null === $phone ? 'unavailable' : 'available' );
			return null === $phone ? array() : array( 'phone' => $phone );
		} catch ( \Throwable $error ) {
			CheckoutDiagnosticLogger::recordBillingPhoneLookup( $post['r'], 'failed' );
			return array();
		}
	}

	private static function applyContact( mixed $customer, array $contact ): void {
		try {
			CheckoutResumeContact::apply( $customer, $contact );
		} catch ( \Throwable $error ) {
			self::log( 'restore_contact_prefill_failed' );
		}
	}

	private static function validNonce( mixed $session, string $link, string $nonce ): bool {
		$evidence = $session ? $session->get( self::NONCE_SESSION_FIELD ) : null;
		return is_array( $evidence ) && is_string( $evidence['digest'] ?? null ) && is_int( $evidence['issuedAt'] ?? null ) &&
			$evidence['issuedAt'] <= time() && time() - $evidence['issuedAt'] <= self::NONCE_TTL_SECONDS &&
			hash_equals( $evidence['digest'], hash( 'sha256', $nonce ) ) && ( $evidence['link'] ?? null ) === $link;
	}

	private static function checkoutRedirect( array $headers, object $session, bool $isolated ): array {
		if ( $isolated && ! CheckoutRecoverySession::activate( (string) $session->get_customer_id() ) ) {
			return self::notRestored( $headers, 'session' );
		}
		return self::redirect( $headers, self::checkoutUrl() );
	}

	private static function defaultResolver(): \Closure {
		return static function ( array $connection, string $recovery_id, string $token ): array {
			$client = new ModaApiClient( ModaApiConfiguration::fromServerConfiguration() );
			return $client->resolveWooRecoveryLink( $connection, $recovery_id, $token );
		};
	}

	private static function requestRestore( array $headers, object $session, string $recovery_id, string $token, bool $automatic ): array {
		$nonce = \ModaInteract\WooCommerce\Security\Base64Url::encode( random_bytes( 32 ) );
		$session->set( self::NONCE_SESSION_FIELD, array(
			'digest' => hash( 'sha256', $nonce ),
			'issuedAt' => time(),
			'link' => CheckoutRecoverySession::linkFingerprint( $recovery_id, $token ),
		) );
		if ( method_exists( $session, 'set_customer_session_cookie' ) ) $session->set_customer_session_cookie( true );
		return self::restoreForm( $headers, $recovery_id, $token, $nonce, 'restore', $automatic );
	}

	private static function restoreForm( array $headers, string $recovery_id, string $token, string $nonce, string $mode, bool $automatic ): array {
		// Keep the origin for the native POST without sending the token-bearing URL.
		$headers['Referrer-Policy'] = 'strict-origin';
		$headers['Content-Security-Policy'] = "default-src 'none'; script-src 'nonce-" . $nonce . "'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'";
		return array( 'status' => 200, 'headers' => $headers + array( 'Content-Type' => 'text/html; charset=utf-8' ),
			'body' => self::confirmationPage( $recovery_id, $token, $nonce, $mode, $automatic ) );
	}

	private static function confirmationPage( string $recovery_id, string $token, string $nonce, string $mode, bool $automatic ): string {
		$action = self::escapeAttribute( home_url( '/' ) );
		$language = str_replace( '_', '-', (string) get_locale() );
		$title = esc_html__( 'Restore your basket?', 'moda-interact' );
		$submit = $automatic ? '<script nonce="' . self::escapeAttribute( $nonce ) . '">(() => {' .
			'const form = document.getElementById("moda-restore-form");const submit = () => {' .
			'if (document.visibilityState !== "visible" || document.prerendering) return;' .
			'document.removeEventListener("visibilitychange",submit);form.submit();};' .
			'document.addEventListener("visibilitychange",submit);submit();})();</script>' : '';
		return '<!doctype html><html lang="' . self::escapeAttribute( $language ) . '"><head>'
			. '<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
			. '<title>' . $title . '</title>'
			. '</head><body><main>'
			. '<h1>' . esc_html__( 'Restore your basket?', 'moda-interact' ) . '</h1>'
			. '<form id="moda-restore-form" method="post" action="' . $action . '">'
			. '<input type="hidden" name="moda_interact_resume" value="1">'
			. '<input type="hidden" name="r" value="' . self::escapeAttribute( $recovery_id ) . '">'
			. '<input type="hidden" name="t" value="' . self::escapeAttribute( $token ) . '">'
			. '<input type="hidden" name="nonce" value="' . self::escapeAttribute( $nonce ) . '">'
			. '<input type="hidden" name="confirm" value="' . self::escapeAttribute( $mode ) . '">'
			. '<button type="submit">' . esc_html__( 'Continue to checkout', 'moda-interact' ) . '</button>'
			. '</form></main>' . $submit . '</body></html>';
	}

	public function renderUnavailableNotice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only notice, selected from fixed translated messages.
		$message = self::failureMessage( sanitize_text_field( wp_unslash( $_GET[ self::UNAVAILABLE_NOTICE_QUERY ] ?? '' ) ) );
		if ( null === $message ) return;
		?>
		<aside id="moda-interact-restore-notice"
			data-query-key="<?php echo esc_attr( self::UNAVAILABLE_NOTICE_QUERY ); ?>"
			style="position:fixed;inset-inline-end:1rem;bottom:1rem;z-index:1000;box-sizing:border-box;width:min(24rem,calc(100% - 2rem));padding:1rem;background:#fff;color:#1d2327;border:1px solid #767676;border-radius:.5rem;box-shadow:0 .25rem 1rem #0003;">
			<p role="alert" style="margin:0 0 .5rem;"><?php echo esc_html( $message ); ?></p>
			<button type="button" hidden><?php echo esc_html__( 'Close', 'moda-interact' ); ?></button>
		</aside>
		<script>
			(() => {
				const notice = document.getElementById('moda-interact-restore-notice');
				const close = notice.querySelector('button');
				close.addEventListener('click', () => notice.remove());
				close.hidden = false;

				const url = new URL(window.location.href);
				url.searchParams.delete(notice.dataset.queryKey);
				window.history.replaceState(window.history.state, '', url);
			})();
		</script>
		<?php
	}

	private static function notRestored( array $headers, string $reason ): array {
		return self::redirect( $headers, add_query_arg( self::UNAVAILABLE_NOTICE_QUERY, $reason, home_url( '/' ) ) );
	}

	private static function failureMessage( mixed $reason ): ?string {
		return match ( $reason ) {
			'1' => __( 'This recovery link can no longer restore your basket.', 'moda-interact' ),
			'session' => __( 'Your checkout session could not be confirmed. Open the recovery link again in this browser.', 'moda-interact' ),
			'store' => __( 'This store cannot restore saved baskets right now. You can continue shopping or contact the store.', 'moda-interact' ),
			'basket' => __( 'The store could not rebuild your saved basket. Check product availability or contact the store for help.', 'moda-interact' ),
			'temporary' => __( 'The store could not finish restoring your basket. Please open the recovery link and try again.', 'moda-interact' ),
			default => null,
		};
	}

	private static function escapeAttribute( string $value ): string {
		return htmlspecialchars( $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}

	private static function validLinkFields( array $fields ): bool {
		$keys = array_keys( $fields );
		sort( $keys );
		return array( 'moda_interact_resume', 'r', 't' ) === $keys && '1' === $fields['moda_interact_resume'] &&
			is_string( $fields['r'] ) && 1 === preg_match( '/^[A-Za-z0-9][A-Za-z0-9._:~-]{0,127}$/D', $fields['r'] ) &&
			is_string( $fields['t'] ) && 1 === preg_match( '/^[A-Za-z0-9_-]{43}$/D', $fields['t'] );
	}

	private static function validPostFields( array $fields ): bool {
		$keys = array_keys( $fields );
		sort( $keys );
		return array( 'confirm', 'moda_interact_resume', 'nonce', 'r', 't' ) === $keys &&
			'1' === $fields['moda_interact_resume'] && is_string( $fields['r'] ) &&
			1 === preg_match( '/^[A-Za-z0-9][A-Za-z0-9._:~-]{0,127}$/D', $fields['r'] ) &&
			is_string( $fields['t'] ) && 1 === preg_match( '/^[A-Za-z0-9_-]{43}$/D', $fields['t'] ) &&
			is_string( $fields['nonce'] ) && 1 === preg_match( '/^[A-Za-z0-9_-]{43}$/D', $fields['nonce'] ) && is_string( $fields['confirm'] );
	}

	private static function parseQuery( string $query ): array {
		if ( 1 !== preg_match( '/(?:^|&)moda_interact_resume(?:=|&|$)/', $query ) ) return array();
		$invalid = array( 'moda_interact_resume' => null );
		if ( strlen( $query ) > 1024 ) return $invalid;
		parse_str( $query, $fields );
		foreach ( array( 'moda_interact_resume', 'r', 't' ) as $key ) {
			if ( 1 !== preg_match_all( '/(?:^|&)' . preg_quote( $key, '/' ) . '=/', $query ) ) return $invalid;
		}
		return $fields;
	}

	private static function isHomePath( string $path ): bool {
		$home_path = (string) ( wp_parse_url( home_url( '/' ), PHP_URL_PATH ) ?? '/' );
		$home_path = '/' . trim( $home_path, '/' );
		if ( '/' === $home_path ) return '/' === $path;
		return rtrim( $home_path, '/' ) . '/' === $path || rtrim( $home_path, '/' ) === $path;
	}

	private static function sameOrigin( array $server ): bool {
		$origin = $server['HTTP_ORIGIN'] ?? '';
		if ( ! is_string( $origin ) || '' === $origin || false !== strpos( $origin, '/' , 8 ) ) return false;
		$expected = wp_parse_url( home_url( '/' ) );
		$actual = wp_parse_url( $origin );
		return is_array( $expected ) && is_array( $actual ) &&
			strtolower( (string) ( $expected['scheme'] ?? '' ) ) === strtolower( (string) ( $actual['scheme'] ?? '' ) ) &&
			strtolower( (string) ( $expected['host'] ?? '' ) ) === strtolower( (string) ( $actual['host'] ?? '' ) ) &&
			( $expected['port'] ?? null ) === ( $actual['port'] ?? null ) &&
			! isset( $actual['user'] ) && ! isset( $actual['pass'] ) && ! isset( $actual['path'] ) && ! isset( $actual['query'] ) && ! isset( $actual['fragment'] );
	}

	private function siteMatches( array $record ): bool {
		try {
			$identity = $this->site_identity ?? new SiteIdentity( ModaApiConfiguration::serverMode() );
			return $identity->currentCanonicalUrl() === $record['canonicalSiteUrl'];
		} catch ( \Throwable $error ) {
			self::log( 'restore_site_identity_unavailable', $error );
			return false;
		}
	}

	private static function session(): mixed {
		$commerce = function_exists( 'WC' ) ? WC() : null;
		return is_object( $commerce ) ? ( $commerce->session ?? null ) : null;
	}

	private static function snapshotSessionState( mixed $session ): array {
		$state = array();
		foreach ( array( self::NONCE_SESSION_FIELD, CheckoutKey::SESSION_FIELD, self::COMPLETED_SESSION_FIELD, CheckoutCapture::LAST_CAPTURE_SESSION_FIELD ) as $key ) {
			$state[ $key ] = $session->get( $key );
		}
		return $state;
	}

	private static function rollbackSessionState( mixed $session, array $state ): void {
		try {
			foreach ( $state as $key => $value ) $session->set( $key, $value );
			if ( method_exists( $session, 'save_data' ) ) $session->save_data();
		} catch ( \Throwable $error ) {
			self::log( 'restore_session_rollback_failed', $error );
		}
	}

	private static function checkoutUrl(): string {
		return function_exists( 'wc_get_checkout_url' ) ? wc_get_checkout_url() : home_url( '/' );
	}

	private static function redirect( array $headers, string $url ): array {
		return array( 'status' => 303, 'headers' => $headers, 'redirect' => $url, 'body' => '' );
	}

	private static function log( string $reason, ?\Throwable $error = null ): void {
		CheckoutDiagnosticLogger::record( 'checkout_restore', $reason, $error );
	}
}
