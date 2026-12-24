import { createElement } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { formatMoney, formatQuantity } from './presentation-formatters';

/** @typedef {{ merchantPricingUsageEventId: string, label: string, creditsGranted: number, amountMinor: number, currency: string, purchaseEligible: boolean, unavailableReason: string | null }} TopUpOffer */
/** @typedef {{ id: string, merchantPricingUsageEventId: string, operationState: 'INITIATING' | 'AWAITING_CONFIRMATION' | 'OUTCOME_UNKNOWN' | 'CONFIRMED' }} UnresolvedPurchase */
/** @typedef {{ configured: boolean, purchaseEligible: boolean, offers: TopUpOffer[], unresolvedPurchases: UnresolvedPurchase[], stripeCheckoutPurchaseIds?: string[] }} TopUps */
/** @typedef {{ status: string, command: string | null, feedbackContext?: string | null, notice?: string | null, error?: string | null, blockedTopUpEventId?: string | null }} BillingState */

const UNKNOWN_PURCHASE_COPY = __(
	'The provider result is not yet known. Refresh the billing summary or contact support; do not retry automatically.',
	'modainteract'
);

/** @type {Record<string, string>} */
const PURCHASE_STATUS = {
	INITIATING: __('Starting purchase', 'modainteract'),
	AWAITING_CONFIRMATION: __('Awaiting confirmation', 'modainteract'),
	OUTCOME_UNKNOWN: UNKNOWN_PURCHASE_COPY,
	CONFIRMED: __(
		'Payment confirmed. Credits are being activated.',
		'modainteract'
	),
};

/** @type {Record<string, string>} */
const NOTICE_COPY = {
	CHECKOUT_CANCELED: __('Cancelled', 'modainteract'),
	CHECKOUT_COMPLETE: __('Awaiting confirmation', 'modainteract'),
	top_up_purchase_pending: __(
		'This bundle already has a pending purchase. Refresh the billing summary before trying again.',
		'modainteract'
	),
	billing_provider_outcome_unknown: UNKNOWN_PURCHASE_COPY,
	billing_provider_unavailable: __(
		'The purchase could not be started.',
		'modainteract'
	),
	billing_provider_rejected: __(
		'The purchase could not be started.',
		'modainteract'
	),
	billing_operation_in_progress: __(
		'A billing change is already in progress. Refresh the billing summary before trying again.',
		'modainteract'
	),
	billing_operation_failed: __(
		'The purchase could not be started.',
		'modainteract'
	),
	top_up_bundle_not_found: __(
		'This bundle is no longer available.',
		'modainteract'
	),
	top_up_purchase_unavailable: __('Unavailable', 'modainteract'),
	idempotency_conflict: __(
		'This purchase attempt could not be verified. Refresh the billing summary before trying again.',
		'modainteract'
	),
};

/**
 * @param {TopUpOffer}                     offer
 * @param {UnresolvedPurchase | undefined} unresolved
 * @param {TopUps}                         topUps
 * @param {BillingState}                   state
 */
function offerStatus(offer, unresolved, topUps, state) {
	if (unresolved) {
		return (
			PURCHASE_STATUS[unresolved.operationState] ??
			__('Purchase pending', 'modainteract')
		);
	}
	if (state.blockedTopUpEventId === offer.merchantPricingUsageEventId) {
		return (
			NOTICE_COPY[state.notice ?? ''] ??
			__('Purchase pending', 'modainteract')
		);
	}
	if (offer.unavailableReason === 'PENDING_PURCHASE') {
		return __('Purchase pending', 'modainteract');
	}
	if (!topUps.purchaseEligible) {
		return __('Unavailable', 'modainteract');
	}
	if (!offer.purchaseEligible) {
		return __('Unavailable', 'modainteract');
	}
	return null;
}

/**
 * @param {{ data: { topUps: TopUps }, state: BillingState, onPurchase: (usageEventId: string) => unknown, onCheckout?: (purchaseId: string, action: string) => unknown, onRefresh: () => unknown, locale: string }} props
 */
export function TopUpSection({
	data,
	state,
	onPurchase,
	onCheckout,
	onRefresh,
	locale,
}) {
	const topUps = data.topUps;
	const notice =
		state.feedbackContext === 'TOP_UP'
			? (NOTICE_COPY[state.notice ?? ''] ??
				NOTICE_COPY[state.error ?? ''])
			: undefined;
	const offers = topUps.configured ? topUps.offers : [];

	return createElement(
		'section',
		{
			className: 'moda-interact-top-ups',
			'aria-labelledby': 'moda-interact-top-ups-heading',
			'aria-busy': state.command === 'SUBMITTING',
		},
		createElement(
			'header',
			{ className: 'moda-interact-top-ups__heading' },
			createElement(
				'p',
				{ className: 'moda-interact-top-ups__eyebrow' },
				__('Recovery capacity', 'modainteract')
			),
			createElement(
				'h3',
				{ id: 'moda-interact-top-ups-heading' },
				__('Predefined credit bundles', 'modainteract')
			)
		),
		data.capacity?.purchased
			? createElement(
					'div',
					{ className: 'moda-interact-top-ups__balance' },
					createElement(
						'strong',
						null,
						formatQuantity(
							data.capacity.purchased.available,
							locale
						)
					),
					createElement(
						'span',
						null,
						__('Purchased credits available', 'modainteract')
					)
				)
			: null,
		notice
			? createElement(
					'p',
					{
						className: 'moda-interact-top-ups__notice',
						role: 'alert',
					},
					notice
				)
			: null,
		offers.length > 0
			? createElement(
					'div',
					{ className: 'moda-interact-top-ups__grid' },
					...offers.map((offer) => {
						const unresolved = topUps.unresolvedPurchases.find(
							(purchase) =>
								purchase.merchantPricingUsageEventId ===
								offer.merchantPricingUsageEventId
						);
						const status = offerStatus(
							offer,
							unresolved,
							topUps,
							state
						);
						const stripeCheckout =
							unresolved &&
							onCheckout &&
							topUps.stripeCheckoutPurchaseIds?.includes(
								unresolved.id
							);
						const pending = Boolean(
							unresolved ||
							offer.unavailableReason === 'PENDING_PURCHASE'
						);
						const disabled = Boolean(
							status ||
							state.command !== null ||
							state.status !== 'READY'
						);
						const outcomeUnknown =
							unresolved?.operationState === 'OUTCOME_UNKNOWN' ||
							(!unresolved &&
								state.blockedTopUpEventId ===
									offer.merchantPricingUsageEventId &&
								state.notice ===
									'billing_provider_outcome_unknown');

						return createElement(
							'article',
							{
								className: `moda-interact-top-up${
									status
										? ' moda-interact-top-up--unavailable'
										: ''
								}`,
								key: offer.merchantPricingUsageEventId,
							},
							createElement('h4', null, offer.label),
							createElement(
								'p',
								{ className: 'moda-interact-top-up__credits' },
								formatQuantity(offer.creditsGranted, locale),
								' ',
								__('Recovery credits', 'modainteract')
							),
							createElement(
								'p',
								{ className: 'moda-interact-top-up__price' },
								formatMoney(
									offer.amountMinor,
									offer.currency,
									locale
								)
							),
							stripeCheckout
								? createElement(
										'div',
										{
											className:
												'moda-interact-top-up__actions',
										},
										createElement(
											'p',
											{
												role: 'status',
												className:
													'moda-interact-top-up__status',
											},
											status
										),
										createElement(
											'button',
											{
												type: 'button',
												className:
													'button button-primary',
												disabled:
													state.command !== null,
												onClick: () =>
													onCheckout(
														unresolved.id,
														'resume'
													),
											},
											__(
												'Continue to checkout',
												'modainteract'
											)
										),
										createElement(
											'button',
											{
												type: 'button',
												className: 'button',
												disabled:
													state.command !== null,
												onClick: () =>
													onCheckout(
														unresolved.id,
														'cancel'
													),
											},
											__(
												'Cancel checkout',
												'modainteract'
											)
										)
									)
								: outcomeUnknown
									? createElement(
											'div',
											{
												className:
													'moda-interact-top-up__actions',
											},
											createElement(
												'p',
												{
													className:
														'moda-interact-top-up__status',
													role: 'status',
												},
												status
											),
											createElement(
												'button',
												{
													type: 'button',
													className: 'button',
													disabled:
														state.command !== null,
													onClick: onRefresh,
												},
												__(
													'Check purchase status',
													'modainteract'
												)
											),
											createElement(
												'a',
												{
													className: 'button',
													href: 'admin.php?page=moda-interact-support',
												},
												__(
													'Contact support',
													'modainteract'
												)
											)
										)
									: pending
										? createElement(
												'p',
												{
													className:
														'moda-interact-top-up__status',
													role: 'status',
												},
												status
											)
										: createElement(
												'div',
												{
													className:
														'moda-interact-top-up__actions',
												},
												status
													? createElement(
															'p',
															{
																className:
																	'moda-interact-top-up__status',
																role: 'status',
															},
															status
														)
													: null,
												createElement(
													'button',
													{
														type: 'button',
														className:
															'button button-primary',
														disabled,
														'aria-busy':
															state.command ===
															'SUBMITTING',
														onClick: () =>
															onPurchase(
																offer.merchantPricingUsageEventId
															),
													},
													state.command ===
														'SUBMITTING'
														? __(
																'Submitting…',
																'modainteract'
															)
														: sprintf(
																/* translators: %s: recovery-credit quantity. */
																__(
																	'Buy %s credits',
																	'modainteract'
																),
																formatQuantity(
																	offer.creditsGranted,
																	locale
																)
															)
												)
											)
						);
					})
				)
			: createElement(
					'p',
					{
						className: 'moda-interact-top-ups__empty',
						role: 'status',
					},
					__(
						'No top-ups are currently available for this subscription.',
						'modainteract'
					)
				)
	);
}
