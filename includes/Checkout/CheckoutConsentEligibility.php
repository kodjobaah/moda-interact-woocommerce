<?php

namespace ModaInteract\WooCommerce\Checkout;

defined( 'ABSPATH' ) || exit;

use ModaInteract\WooCommerce\Connection\InstallationStore;

/**
 * Local checkout-field presentation gate. A shopper's opt-in is passive
 * evidence, not a request to start recovery or send WhatsApp messages.
 *
 * The locally cached merchant preference controls field visibility; hosted
 * recovery admission and send-time gates remain authoritative for entitlement.
 * The hosted consent writer authenticates the installation and records evidence.
 */
final class CheckoutConsentEligibility {
	private const RECOVERY_PREFERENCE_OPTION = 'moda_interact_checkout_recovery_preference';
	private readonly InstallationStore $installation;
	private ?bool $presentationDecision = null;

	public function __construct( ?InstallationStore $installation = null ) {
		$this->installation = $installation ?? new InstallationStore();
	}

	/**
	 * One local-only decision per page render: no API call or DNS lookup.
	 * Presentation is never authoritative consent evidence.
	 */
	public function eligibleForPresentation(): bool {
		if ( null === $this->presentationDecision ) {
			$this->presentationDecision = $this->locallyEligible();
		}
		return $this->presentationDecision;
	}

	/**
	 * Recheck the local installation, site and confirmed preference for every
	 * explicit positive action. The v2 consent writer performs the final
	 * remote installation/tenant check.
	 */
	public function eligible(): bool {
		return $this->locallyEligible();
	}

	private function locallyEligible(): bool {
		try {
			$connection = $this->installation->read();
			if ( 'valid' !== ( $connection['state'] ?? null ) ) {
				CheckoutConsentDiagnostics::warn( 'eligibility_installation_' .
					( 'missing' === ( $connection['state'] ?? null ) ? 'missing' : 'invalid' ) );
				return false;
			}
			// InstallationStore validates the record. Match the local, configured
			// WordPress origin against the bound installation site without DNS.
			// A changed tunnel/host must reconnect before publishing consent.
			$current_url = home_url( '/' );
			if ( ! is_string( $current_url ) || '' === $current_url || strlen( $current_url ) > 512 ||
				rtrim( $current_url, '/' ) !== $connection['record']['canonicalSiteUrl'] ) {
				CheckoutConsentDiagnostics::warn( 'eligibility_site_identity_mismatch' );
				return false;
			}
			$preference = get_option( self::RECOVERY_PREFERENCE_OPTION, array() );
			return is_array( $preference ) &&
				( $preference['installationId'] ?? null ) ===
					$connection['record']['installationId'] &&
				( $preference['credentialVersion'] ?? null ) ===
					$connection['record']['credentialVersion'] &&
				true === ( $preference['enabled'] ?? false );
		} catch ( \Throwable $exception ) {
			CheckoutConsentDiagnostics::warn( 'eligibility_local_check_failed', $exception );
			return false;
		}
	}
}
