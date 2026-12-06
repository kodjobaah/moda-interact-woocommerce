import { createElement } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { featurePreferencesErrorMessage } from './feature-preferences-panel';

/**
 * Explain checkout consent and place its merchant control in this permission
 * card. The feature state is shown only after a confirmed server response.
 */
export function WhatsAppConsentGuidance({
	featurePreferencesState,
	onToggleFeature,
	onRefreshFeatures,
} = {}) {
	const status = featurePreferencesState?.status;
	const editable = status === 'READY' || status === 'SAVED';
	const failed = ['ERROR', 'CONFLICT', 'DENIED', 'UNAVAILABLE'].includes(
		status
	);
	const checkoutRecovery = featurePreferencesState?.data?.features?.find(
		(feature) => feature.key === 'checkout_recovery'
	);

	return createElement(
		'section',
		{
			className:
				'moda-interact-recovery__panel moda-interact-woo-consent',
			'aria-labelledby': 'moda-interact-woo-whatsapp-consent-title',
			'aria-busy': status === 'LOADING' || status === 'SAVING',
		},
		createElement(
			'div',
			{ className: 'moda-interact-recovery__body' },
			createElement(
				'h2',
				{ id: 'moda-interact-woo-whatsapp-consent-title' },
				__('WhatsApp checkout-recovery permission', 'moda-interact')
			),
			createElement(
				'p',
				{ className: 'moda-interact-woo-consent__intro' },
				__(
					'Moda automatically adds an optional, unchecked WhatsApp marketing checkbox for unfinished-checkout reminders when Checkout Recovery is eligible. No manual installation is needed. Classic: after billing phone. Blocks: under Order Information.',
					'moda-interact'
				)
			),
			checkoutRecovery
				? createElement(
						'label',
						{
							className:
								'moda-interact-woo-consent__feature moda-interact-features__card' +
								(checkoutRecovery.effective
									? ' is-selected'
									: ''),
						},
						createElement('input', {
							type: 'checkbox',
							checked: checkoutRecovery.effective,
							disabled: !editable || !checkoutRecovery.editable,
							'aria-label': checkoutRecovery.name,
							onChange: (event) =>
								onToggleFeature?.(
									checkoutRecovery.id,
									event.target.checked
								),
						}),
						createElement(
							'span',
							{ className: 'moda-interact-features__copy' },
							createElement(
								'strong',
								null,
								checkoutRecovery.name
							),
							createElement(
								'small',
								null,
								checkoutRecovery.effective
									? __('Currently enabled', 'moda-interact')
									: __('Currently disabled', 'moda-interact')
							)
						),
						createElement(
							'span',
							{
								className: 'moda-interact-features__switch',
								'aria-hidden': true,
							},
							createElement('span', null)
						)
					)
				: null,
			status === 'SAVING'
				? createElement('p', { role: 'status' }, __('Saving…', 'moda-interact'))
				: null,
			failed
				? createElement(
						'div',
						null,
						createElement(
							'p',
							{ role: 'alert' },
							featurePreferencesErrorMessage(status === 'UNAVAILABLE' && checkoutRecovery ? 'ERROR' : status)
						),
						createElement(
							'button',
							{ type: 'button', className: 'button', onClick: onRefreshFeatures },
							__('Refresh features', 'moda-interact')
						)
					)
				: null,
			createElement(
				'p',
				{ className: 'moda-interact-woo-consent__note' },
				__(
					'Checkout Recovery requires a verified customer choice, not just a phone number. Leaving the checkbox unchecked later does not withdraw an earlier grant; customers can contact the store to withdraw.',
					'moda-interact'
				)
			)
		)
	);
}
