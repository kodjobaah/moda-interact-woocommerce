import { createElement } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

export const featurePreferencesErrorMessage = (status) => {
	switch (status) {
		case 'UNAVAILABLE':
			return __(
				'Feature preferences are not yet available for this WooCommerce store. No feature settings have been changed.',
				'moda-interact'
			);
		case 'DENIED':
			return __(
				'You do not have permission to view these feature settings.',
				'moda-interact'
			);
		case 'CONFLICT':
			return __(
				'Feature settings changed elsewhere. Refresh to review the latest settings.',
				'moda-interact'
			);
		default:
			return __(
				'Feature settings could not be loaded or saved. Refresh to retry.',
				'moda-interact'
			);
	}
};

function FeatureCard({ feature, busy, onToggle }) {
	const enabled = feature.editable ? feature.enabled : feature.effective;
	const copy = createElement(
		'span',
		{ className: 'moda-interact-features__copy' },
		createElement('strong', null, feature.name),
		feature.description
			? createElement('p', null, feature.description)
			: null,
		createElement(
			'small',
			null,
			feature.required === false
				? __('Optional', 'moda-interact')
				: __('Always enabled', 'moda-interact'),
			' · ',
			enabled
				? __('Currently enabled', 'moda-interact')
				: __('Currently disabled', 'moda-interact')
		)
	);
	const className = `moda-interact-features__card${enabled ? ' is-selected' : ''}${feature.editable ? '' : ' is-core'}`;
	if (!feature.editable) {
		return createElement(
			'div',
			{ key: feature.id, className },
			createElement(
				'span',
				{
					className: 'moda-interact-features__core-icon',
					'aria-hidden': true,
				},
				enabled ? '✓' : '–'
			),
			copy
		);
	}
	return createElement(
		'label',
		{ key: feature.id, className },
		createElement('input', {
			type: 'checkbox',
			checked: enabled,
			disabled: busy,
			onChange: (event) => onToggle(feature.id, event.target.checked),
		}),
		createElement(
			'span',
			{
				className: 'moda-interact-features__switch',
				'aria-hidden': true,
			},
			createElement('span', null)
		),
		copy
	);
}

/**
 * Shopify-aligned view, with no fabricated catalogue or plan entitlements.
 * @param {Object}                                        props
 * @param {Object}                                        props.state
 * @param {string}                                        [props.featureKey] Preferences shown within their own settings panel.
 * @param {() => void}                                    props.onRefresh
 * @param {(featureId: string, enabled: boolean) => void} props.onToggle
 */
export function FeaturePreferencesPanel(props) {
	const { state, featureKey, onRefresh, onToggle } = props;
	const status = state?.status ?? 'IDLE';
	const busy = status === 'LOADING' || status === 'SAVING';
	const features = (state?.data?.features ?? []).filter((feature) =>
		featureKey
			? feature.key === featureKey
			: !['checkout_recovery', 'merchant_knowledge'].includes(feature.key)
	);
	const showFeatures =
		!!state?.data &&
		['READY', 'SAVED', 'SAVING', 'CONFLICT'].includes(status);
	const unavailable = ['ERROR', 'CONFLICT', 'DENIED', 'UNAVAILABLE'].includes(
		status
	);
	if (featureKey && !features.length && !busy && !unavailable) {
		return null;
	}
	return createElement(
		featureKey ? 'div' : 'section',
		{
			id: featureKey ? undefined : 'conversation-features',
			className: featureKey
				? 'moda-interact-features'
				: 'moda-interact-recovery__panel moda-interact-features',
			'aria-labelledby': featureKey
				? undefined
				: 'moda-interact-features-title',
			'aria-busy': busy,
		},
		!featureKey &&
			createElement(
				'div',
				{ className: 'moda-interact-features__heading' },
				createElement(
					'h2',
					{ id: 'moda-interact-features-title' },
					__('Conversation features', 'moda-interact')
				),
				createElement(
					'p',
					null,
					__(
						'Core conversation features are always enabled. You can switch optional features on or off; changes apply to new conversations only.',
						'moda-interact'
					)
				)
			),
		busy
			? createElement(
					'p',
					{
						role: 'status',
						className: 'moda-interact-features__status',
					},
					status === 'SAVING'
						? __('Saving…', 'moda-interact')
						: __('Loading…', 'moda-interact')
				)
			: null,
		unavailable
			? createElement(
					'p',
					{
						role: status === 'UNAVAILABLE' ? 'status' : 'alert',
						className: 'moda-interact-features__status',
					},
					featurePreferencesErrorMessage(status)
				)
			: null,
		!featureKey && showFeatures && !features.length
			? createElement(
					'p',
					{
						role: 'status',
						className: 'moda-interact-features__status',
					},
					__(
						'No eligible features are available on your current plan.',
						'moda-interact'
					)
				)
			: null,
		showFeatures && features.length
			? createElement(
					'div',
					{ className: 'moda-interact-features__grid' },
					features.map((feature) =>
						FeatureCard({
							feature,
							busy: busy || status === 'CONFLICT',
							onToggle,
						})
					)
				)
			: null,
		// Shopify has no permanent refresh button under a loaded feature grid.
		// Retain recovery for rejected/unavailable requests without obscuring the cards.
		unavailable
			? createElement(
					'button',
					{
						type: 'button',
						className: 'button moda-interact-features__refresh',
						onClick: onRefresh,
					},
					__('Refresh features', 'moda-interact')
				)
			: null
	);
}
