import { __ } from '@wordpress/i18n';

// The hosted read projection is the only source of counts and catalogue choices.
export function sourceCapacity(data) {
	return {
		configured: data?.configuredCount,
		limit: data?.maxKnowledgeSources,
		eligible: data?.planEligibleSourceCount,
	};
}

export function sourceCapacityAvailable(data) {
	const { limit, configured } = sourceCapacity(data);
	return (
		Number.isSafeInteger(limit) &&
		limit > 0 &&
		Number.isSafeInteger(configured) &&
		configured >= 0 &&
		configured < limit
	);
}

export function catalogueFor(data, kind) {
	return (data?.catalogue ?? []).filter(
		(item) =>
			item?.purpose?.key &&
			item?.dataFormat?.key &&
			item.dataFormat.inputKind === kind
	);
}

// Localised UI labels are keyed by the approved catalogue identifiers. Display
// names from the server are only fallbacks for future, unrecognised entries.
export function purposeLabel(key, fallback = key) {
	switch (key) {
		case 'COMPANY_INFORMATION':
			return __('Company information', 'modainteract');
		case 'CUSTOMER_SUPPORT':
			return __('Customer support', 'modainteract');
		case 'POLICIES':
			return __('Policies', 'modainteract');
		case 'FAQ':
			return __('Frequently asked questions', 'modainteract');
		case 'PRODUCT_INFORMATION':
			return __('Product information', 'modainteract');
		case 'SHIPPING_AND_DELIVERY':
			return __('Shipping and delivery', 'modainteract');
		case 'PRICING':
			return __('Pricing', 'modainteract');
		default:
			return fallback;
	}
}

export function formatLabel(key, fallback = key) {
	switch (key) {
		case 'WEB_PAGE':
			return __('Web page', 'modainteract');
		case 'CSV':
			return __('CSV spreadsheet', 'modainteract');
		case 'XLSX':
			return __('Excel spreadsheet (.xlsx)', 'modainteract');
		default:
			return fallback;
	}
}

export function sourceStatus(source) {
	switch (source.dormantReason) {
		case 'MERCHANT_DISABLED':
			return {
				label: __('Configured — processing paused', 'modainteract'),
				tone: 'paused',
			};
		case 'NO_CURRENT_PLAN':
			return {
				label: __(
					'Configured — unavailable on current plan',
					'modainteract'
				),
				tone: 'inactive',
			};
		case 'SOURCE_TYPE':
			return {
				label: __(
					'Configured — source type unavailable',
					'modainteract'
				),
				tone: 'inactive',
			};
		case 'SOURCE_COUNT':
			return {
				label: __(
					'Configured — over current source limit',
					'modainteract'
				),
				tone: 'inactive',
			};
		default:
			break;
	}
	switch (source.revision?.status) {
		case 'ACTIVE':
			return { label: __('Ready', 'modainteract'), tone: 'ready' };
		case 'FAILED':
			return { label: __('Failed', 'modainteract'), tone: 'failed' };
		case 'SUPERSEDED':
			return {
				label: __('Superseded', 'modainteract'),
				tone: 'inactive',
			};
		case 'PENDING':
		case 'PROCESSING':
			return {
				label: __('Processing', 'modainteract'),
				tone: 'processing',
			};
		default:
			return {
				label: __('Unavailable', 'modainteract'),
				tone: 'inactive',
			};
	}
}
