import { dateI18n, getSettings } from '@wordpress/date';
import { createElement } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

function formatAdminDate(value) {
	const formats = getSettings().formats;
	const format =
		formats.datetime ||
		`${formats.date || 'Y-m-d'} ${formats.time || 'H:i'}`;
	return dateI18n(format, value);
}

function dataRow(label, value) {
	return [
		createElement('dt', { key: `${label}-label` }, label),
		createElement('dd', { key: `${label}-value` }, value),
	];
}

function categoryDetails(category) {
	if (!category) {
		return createElement(
			'p',
			{ className: 'moda-interact-overview__empty' },
			__('Not selected', 'modainteract')
		);
	}

	return createElement(
		'dl',
		{ className: 'moda-interact-details' },
		...dataRow(__('Name', 'modainteract'), category.displayName),
		...dataRow(__('Category ID', 'modainteract'), category.id),
		...dataRow(__('Slug', 'modainteract'), category.slug)
	);
}

function OverviewCard({ title, children }) {
	return createElement(
		'section',
		{ className: 'moda-interact-overview-card' },
		createElement('h3', null, title),
		children
	);
}

function OverviewContent({ data }) {
	const { shop, internationalContext, storeProfile } = data;
	const notAvailable = __('Not available', 'modainteract');
	const pendingSelectedAt = storeProfile.pendingSelectedAt
		? formatAdminDate(storeProfile.pendingSelectedAt)
		: notAvailable;

	return createElement(
		'div',
		{ className: 'moda-interact-overview-grid' },
		createElement(
			OverviewCard,
			{ title: __('Account setup', 'modainteract') },
			createElement(
				'dl',
				{ className: 'moda-interact-details' },
				...dataRow(
					__('Setup status', 'modainteract'),
					shop.onboardingCompleted
						? __('Setup completed', 'modainteract')
						: __('Setup not completed', 'modainteract')
				),
				...dataRow(__('Store', 'modainteract'), shop.domain),
				...dataRow(
					__('Store added', 'modainteract'),
					formatAdminDate(shop.installedAt)
				)
			)
		),
		createElement(
			OverviewCard,
			{ title: __('Store profile', 'modainteract') },
			createElement(
				'div',
				{ className: 'moda-interact-overview__category' },
				createElement(
					'h4',
					null,
					__('Active category', 'modainteract')
				),
				categoryDetails(storeProfile.activeCategory)
			),
			createElement(
				'div',
				{ className: 'moda-interact-overview__category' },
				createElement(
					'h4',
					null,
					__('Pending category', 'modainteract')
				),
				categoryDetails(storeProfile.pendingCategory)
			),
			createElement(
				'dl',
				{ className: 'moda-interact-details' },
				...dataRow(
					__('Selection generation', 'modainteract'),
					String(storeProfile.pendingSelectionGeneration)
				),
				...dataRow(
					__('Pending selection date', 'modainteract'),
					pendingSelectedAt
				)
			)
		),
		createElement(
			OverviewCard,
			{ title: __('Store context', 'modainteract') },
			createElement(
				'dl',
				{ className: 'moda-interact-details' },
				...dataRow(
					__('Store locale', 'modainteract'),
					internationalContext.storeLocale ?? notAvailable
				),
				...dataRow(
					__('Language tag', 'modainteract'),
					internationalContext.languageTag ?? notAvailable
				),
				...dataRow(
					__('Time zone', 'modainteract'),
					internationalContext.timeZone ?? notAvailable
				),
				...dataRow(
					__('Country code', 'modainteract'),
					internationalContext.countryCode ?? notAvailable
				)
			)
		)
	);
}

export function OverviewScreen({
	state,
	onRefresh,
	syncState = { status: 'IDLE' },
	onSync,
}) {
	let content;
	switch (state.status) {
		case 'IDLE':
		case 'LOADING':
			content = createElement(
				'p',
				{ className: 'moda-interact-message', role: 'status' },
				__('Loading store overview…', 'modainteract')
			);
			break;
		case 'READY':
			content = createElement(OverviewContent, { data: state.data });
			break;
		case 'RECONNECT_REQUIRED':
			content = createElement(
				'p',
				{ className: 'moda-interact-message', role: 'alert' },
				__(
					'The Moda Interact connection needs attention before store data can be loaded.',
					'modainteract'
				)
			);
			break;
		case 'REMOTE_UNAVAILABLE':
			content = createElement(
				'p',
				{ className: 'moda-interact-message', role: 'alert' },
				__(
					'The store overview is temporarily unavailable. Your connection and store data have not been changed.',
					'modainteract'
				)
			);
			break;
		default:
			content = createElement(
				'p',
				{ className: 'moda-interact-message', role: 'alert' },
				__(
					'The store overview could not be verified. Try again.',
					'modainteract'
				)
			);
	}

	return createElement(
		'section',
		{
			className: 'moda-interact-overview',
			'aria-labelledby': 'moda-interact-overview-heading',
			'aria-busy': state.status === 'LOADING',
		},
		createElement(
			'div',
			{ className: 'moda-interact-overview__heading' },
			createElement(
				'h2',
				{ id: 'moda-interact-overview-heading' },
				__('Overview', 'modainteract')
			),
			createElement(
				'div',
				{ className: 'moda-interact-overview__actions' },
				createElement(
					'button',
					{
						type: 'button',
						className: 'button',
						disabled: syncState.status === 'SYNCING',
						onClick: onSync,
					},
					syncState.status === 'SYNCING'
						? __('Syncing…', 'modainteract')
						: __('Sync store settings', 'modainteract')
				),
				createElement(
					'button',
					{
						type: 'button',
						className: 'button',
						disabled: state.status === 'LOADING',
						onClick: onRefresh,
					},
					state.status === 'LOADING'
						? __('Refreshing…', 'modainteract')
						: __('Refresh overview', 'modainteract')
				)
			)
		),
		syncState.status === 'ERROR'
			? createElement(
					'p',
					{
						className:
							'moda-interact-message moda-interact-message--error',
						role: 'alert',
					},
					__(
						'Store settings could not be synchronized. Your connection is unchanged. Please retry.',
						'modainteract'
					)
				)
			: null,
		syncState.status === 'SYNCED'
			? createElement(
					'p',
					{ className: 'moda-interact-message', role: 'status' },
					__('Store settings synchronized.', 'modainteract')
				)
			: null,
		content
	);
}

export { OverviewContent };
