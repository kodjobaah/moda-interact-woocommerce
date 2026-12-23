import { createElement } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { PurchaseRefundGuidance } from './purchase-history-guidance';
import { formatDate, formatQuantity } from './presentation-formatters';

const PURCHASE_LABELS = {
	REQUESTED: __('Awaiting confirmation', 'modainteract'),
	ACTIVE: __('Active', 'modainteract'),
	WITHDRAWN: __('Refund pending', 'modainteract'),
	COMPLETED: __('Completed', 'modainteract'),
	REFUNDED: __('Refunded', 'modainteract'),
};
const REFUND_LABELS = {
	REQUESTED: __('Refund request being prepared', 'modainteract'),
	PROVIDER_ACTION_REQUIRED: __('Refund pending', 'modainteract'),
	COMPLETED: __('Refund completed', 'modainteract'),
	REJECTED: __('Refund rejected', 'modainteract'),
	CANCELLED: __('Refund cancelled', 'modainteract'),
	NEEDS_ATTENTION: __('Refund needs review', 'modainteract'),
};

const FIELDS = [
	['creditsGranted', __('Original credits', 'modainteract')],
	['currentAmount', __('Current credits', 'modainteract')],
	['reservedAmount', __('Reserved / in progress', 'modainteract')],
	['availableAmount', __('Available now', 'modainteract')],
	['heldForRefundAmount', __('Credits held for refund', 'modainteract')],
];

/**
 * Display only. Prices and refundable quantities are never calculated in-browser.
 * @param {Object|null} money  - Provider supplied original amount and currency.
 * @param {string}      locale - Administrator locale.
 */
function formatProviderAmount(money, locale) {
	if (!money) {
		return __('Not available', 'modainteract');
	}
	const n = Number(money.amount);
	if (Number.isSafeInteger(Math.trunc(n)) && Number.isFinite(n)) {
		try {
			return new Intl.NumberFormat(locale, {
				style: 'currency',
				currency: money.currency,
				maximumFractionDigits: 6,
			}).format(n);
		} catch {
			// The safe original is available below.
		}
	}
	return `${money.amount} ${money.currency}`;
}

export function PurchaseHistoryCard({ purchase, data, locale }) {
	const dl = [
		[
			__('Purchase date', 'modainteract'),
			formatDate(purchase.activatedAt ?? purchase.createdAt, locale),
		],
		...FIELDS.map(([field, label]) => [
			label,
			formatQuantity(purchase[field], locale),
		]),
		[
			__('Original purchase amount', 'modainteract'),
			formatProviderAmount(purchase.originalProviderPurchase, locale),
		],
	];
	return createElement(
		'article',
		{ className: 'moda-purchase-history__card' },
		createElement(
			'header',
			{ className: 'moda-purchase-history__card-head' },
			createElement(
				'div',
				null,
				createElement(
					'h3',
					null,
					purchase.bundleLabel ?? __('Purchase', 'modainteract')
				),
				createElement('p', null, purchase.planName)
			),
			createElement(
				'span',
				{ className: 'moda-purchase-history__status' },
				PURCHASE_LABELS[purchase.status]
			)
		),
		createElement(
			'dl',
			{ className: 'moda-purchase-history__details' },
			...dl.flatMap(([label, value], index) => [
				createElement('dt', { key: `d${index}` }, label),
				createElement('dd', { key: `v${index}` }, value),
			])
		),
		purchase.latestRefund
			? createElement(
					'p',
					{
						className: 'moda-purchase-history__refund-status',
						role: 'status',
					},
					REFUND_LABELS[purchase.latestRefund.status]
				)
			: null,
		createElement(PurchaseRefundGuidance, { purchase, data })
	);
}
