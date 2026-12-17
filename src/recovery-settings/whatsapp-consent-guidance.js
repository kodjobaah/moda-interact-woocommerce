import apiFetch from '@wordpress/api-fetch';
import { createElement, useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { featurePreferencesErrorMessage } from './feature-preferences-panel';

const CONSENT_CHECKBOX_PATH =
	'/moda-interact/v1/merchant/checkout-consent-checkbox';

export function CheckoutConsentCheckboxSetting() {
	const [enabled, setEnabled] = useState(null);
	const [saving, setSaving] = useState(false);
	const [failed, setFailed] = useState(false);
	const [reload, setReload] = useState(0);

	useEffect(() => {
		const controller = new AbortController();
		apiFetch({ path: CONSENT_CHECKBOX_PATH, signal: controller.signal })
			.then((result) => {
				if (typeof result?.enabled !== 'boolean') throw new Error();
				if (!controller.signal.aborted) setEnabled(result.enabled);
			})
			.catch(() => {
				if (!controller.signal.aborted) setFailed(true);
			});
		return () => controller.abort();
	}, [reload]);

	async function save(event) {
		const checked = event.target.checked;
		setSaving(true);
		setFailed(false);
		try {
			const result = await apiFetch({
				path: CONSENT_CHECKBOX_PATH,
				method: 'PUT',
				data: { enabled: checked },
			});
			if (result?.enabled !== checked) throw new Error();
			setEnabled(result.enabled);
		} catch {
			setEnabled(null);
			setFailed(true);
		} finally {
			setSaving(false);
		}
	}

	return createElement(
		'div',
		{ 'aria-busy': saving || (enabled === null && !failed) },
		enabled !== null
			? createElement(
					'label',
					{
						className:
							'moda-interact-woo-consent__feature moda-interact-features__card' +
							(enabled ? ' is-selected' : ''),
					},
					createElement('input', {
						type: 'checkbox',
						checked: enabled,
						disabled: saving,
						'aria-label': __(
							'Show WhatsApp consent checkbox at checkout',
							'moda-interact'
						),
						onChange: save,
					}),
					createElement(
						'strong',
						{ className: 'moda-interact-features__copy' },
						__(
							'Show WhatsApp consent checkbox at checkout',
							'moda-interact'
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
		saving || (enabled === null && !failed)
			? createElement(
					'p',
					{ role: 'status' },
					saving
						? __('Saving…', 'moda-interact')
						: __('Loading…', 'moda-interact')
				)
			: null,
		failed
			? createElement(
					'div',
					null,
					createElement(
						'p',
						{ role: 'alert' },
						__('Unavailable', 'moda-interact')
					),
					createElement(
						'button',
						{
							type: 'button',
							className: 'button',
							onClick: () => {
								setFailed(false);
								setReload((attempt) => attempt + 1);
							},
						},
						__('Retry', 'moda-interact')
					)
				)
			: null
	);
}

export function WhatsAppConsentDescription() {
	return createElement(
		'p',
		{ className: 'moda-interact-woo-consent__intro' },
		__(
			'Choose whether to show an optional WhatsApp consent checkbox at checkout. It starts unchecked for shoppers who have yet to opt in.',
			'moda-interact'
		)
	);
}

/**
 * Present checkout permission and merchant activation together.
 * The feature state is shown only after a confirmed server response.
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
	const checkoutRecoveryLabel = __('Checkout Recovery', 'moda-interact');

	return createElement(
		'div',
		{ className: 'moda-interact-recovery__activation-grid' },
		createElement(
			'section',
			{
				id: 'whatsapp-consent',
				className:
					'moda-interact-recovery__panel moda-interact-woo-consent moda-interact-recovery__body',
				'aria-labelledby': 'moda-interact-woo-whatsapp-consent-title',
			},
			createElement(
				'h3',
				{ id: 'moda-interact-woo-whatsapp-consent-title' },
				__('WhatsApp checkout-recovery permission', 'moda-interact')
			),
			createElement(WhatsAppConsentDescription),
			createElement(CheckoutConsentCheckboxSetting),
			createElement(
				'p',
				{ className: 'moda-interact-woo-consent__note' },
				__(
					'Checkout Recovery requires a verified customer choice, not just a phone number. Leaving the checkbox unchecked later does not withdraw an earlier grant; customers can contact the store to withdraw.',
					'moda-interact'
				)
			)
		),
		createElement(
			'section',
			{
				id: 'checkout-recovery',
				className:
					'moda-interact-recovery__panel moda-interact-woo-consent moda-interact-recovery__body',
				'aria-labelledby': 'moda-interact-woo-checkout-recovery-title',
				'aria-busy': status === 'LOADING' || status === 'SAVING',
			},
			createElement(
				'h3',
				{ id: 'moda-interact-woo-checkout-recovery-title' },
				checkoutRecoveryLabel
			),
			createElement(
				'p',
				null,
				__(
					'Turn on WhatsApp recovery for abandoned checkouts with verified customer consent.',
					'moda-interact'
				)
			),
			checkoutRecovery && status !== 'LOADING' && status !== 'IDLE'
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
							'aria-label': checkoutRecoveryLabel,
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
								checkoutRecoveryLabel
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
				? createElement(
						'p',
						{ role: 'status' },
						__('Saving…', 'moda-interact')
					)
				: null,
			failed
				? createElement(
						'div',
						null,
						createElement(
							'p',
							{ role: 'alert' },
							featurePreferencesErrorMessage(
								status === 'UNAVAILABLE' && checkoutRecovery
									? 'ERROR'
									: status
							)
						),
						createElement(
							'button',
							{
								type: 'button',
								className: 'button',
								onClick: onRefreshFeatures,
							},
							__('Refresh features', 'moda-interact')
						)
					)
				: null,
			(!checkoutRecovery || status === 'LOADING' || status === 'IDLE') &&
				!failed
				? createElement(
						'p',
						{ role: 'status' },
						status === 'READY' || status === 'SAVED'
							? __('Unavailable', 'moda-interact')
							: __('Loading…', 'moda-interact')
					)
				: null
		)
	);
}
