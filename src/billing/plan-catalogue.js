import { createElement, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { planActionFor } from '../billing-controller';
import {
	formatMoney,
	formatQuantity,
	resolveBillingLocale,
} from './presentation-formatters';

export function PlanCard({
	plan,
	data,
	state,
	onSelect,
	actionRef,
	locale = resolveBillingLocale(),
}) {
	const action = planActionFor(data, plan);
	const isCurrent =
		data.currentPlan?.merchantPricingPlanId === plan.merchantPricingPlanId;
	const transitionPending = Boolean(
		data.pendingPlan ||
		data.pendingCancellation ||
		data.currentPlan?.cancelAtPeriodEnd
	);
	const disabled = !action || state.command !== null;
	let actionLabel = __('Unavailable', 'modainteract');
	if (transitionPending) {
		actionLabel = __('Billing change in progress', 'modainteract');
	} else if (state.command === 'SUBMITTING') {
		actionLabel = __('Submitting…', 'modainteract');
	} else if (action === 'CREATE') {
		actionLabel = __('Choose plan', 'modainteract');
	} else if (action === 'SWITCH') {
		actionLabel = __('Switch to plan', 'modainteract');
	}

	return createElement(
		'article',
		{
			className: `moda-interact-plan${plan.featured ? ' moda-interact-plan--featured' : ''}${isCurrent ? ' moda-interact-plan--current' : ''}`,
			key: plan.merchantPricingPlanId,
		},
		createElement(
			'div',
			{ className: 'moda-interact-plan__header' },
			createElement(
				'div',
				{ className: 'moda-interact-plan__badges' },
				isCurrent
					? createElement(
							'span',
							{ className: 'moda-interact-plan__current-badge' },
							__('Current plan', 'modainteract')
						)
					: null,
				plan.featured
					? createElement(
							'span',
							{ className: 'moda-interact-plan__featured' },
							__('Featured', 'modainteract')
						)
					: null
			),
			isCurrent
				? createElement(
						'span',
						{
							className: 'moda-interact-plan__current-mark',
							'aria-hidden': 'true',
						},
						'✓'
					)
				: null
		),
		createElement('h4', null, plan.displayName),
		createElement(
			'p',
			{ className: 'moda-interact-plan__price' },
			plan.planKind === 'FREE'
				? formatMoney(0, plan.currency, locale)
				: sprintf(
						/* translators: 1: recurring plan price. */ __(
							'%1$s per month',
							'modainteract'
						),
						formatMoney(
							plan.recurringAmountMinor,
							plan.currency,
							locale
						)
					)
		),
		plan.planKind === 'FREE'
			? createElement(
					'p',
					{ className: 'moda-interact-plan__period' },
					__('No recurring charge', 'modainteract')
				)
			: null,
		createElement(
			'p',
			{ className: 'moda-interact-plan__description' },
			plan.localizedDescription
		),
		createElement(
			'p',
			{ className: 'moda-interact-plan__allowance' },
			plan.allowancePeriod === 'LIFETIME'
				? __('Lifetime recovery credits', 'modainteract')
				: __('Recovery credits', 'modainteract'),
			': ',
			formatQuantity(plan.includedRecoveryCredits, locale)
		),
		plan.highlights.length
			? createElement(
					'ul',
					null,
					...plan.highlights.map((highlight) =>
						createElement(
							'li',
							{ key: highlight.contentKey },
							createElement('strong', null, highlight.title),
							' ',
							highlight.description
						)
					)
				)
			: null,
		// The current plan is identified by its badge; do not render a dead CTA.
		isCurrent
			? null
			: createElement(
					'button',
					{
						type: 'button',
						className: 'button button-primary',
						disabled,
						'aria-busy': state.command === 'SUBMITTING',
						ref: actionRef,
						onClick: () => {
							if (
								action === 'SWITCH' &&
								!globalThis.confirm(
									sprintf(
										/* translators: %s: plan name. */
										__(
											'Switch to %s? Your billing provider may charge a prorated amount today.',
											'modainteract'
										),
										plan.displayName
									)
								)
							) {
								return;
							}
							onSelect(plan);
						},
					},
					actionLabel
				)
	);
}

export function PlansView({
	state,
	onSelect,
	onRetry,
	locale = resolveBillingLocale(),
}) {
	const nextPlanActionRef = useRef(null);
	const [noAlternatives, setNoAlternatives] = useState(false);
	const canManagePlans = state.data.surfaces.managePlansAllowed;
	const firstActionablePlanId =
		canManagePlans && state.plansStatus === 'READY'
			? state.plans?.plans.find((plan) => planActionFor(state.data, plan))
					?.merchantPricingPlanId
			: null;

	function focusPlanChoice() {
		const choice = nextPlanActionRef.current;
		if (!choice || choice.disabled) {
			setNoAlternatives(true);
			return;
		}
		setNoAlternatives(false);
		choice.scrollIntoView?.({ block: 'nearest' });
		choice.focus();
	}

	let content;
	if (!state.data.surfaces.managePlansAllowed) {
		content = createElement(
			'p',
			{ className: 'moda-interact-message', role: 'status' },
			__(
				'Plan management is unavailable for the current billing state.',
				'modainteract'
			)
		);
	} else if (
		state.plansStatus === 'IDLE' ||
		state.plansStatus === 'LOADING'
	) {
		content = createElement(
			'p',
			{ className: 'moda-interact-message', role: 'status' },
			__('Loading available plans…', 'modainteract')
		);
	} else if (state.plansStatus !== 'READY') {
		content = createElement(
			'div',
			{ className: 'moda-interact-state' },
			createElement(
				'p',
				{ className: 'moda-interact-message', role: 'alert' },
				__('The plan catalogue could not be loaded.', 'modainteract')
			),
			createElement(
				'button',
				{ type: 'button', className: 'button', onClick: onRetry },
				__('Retry plan catalogue', 'modainteract')
			)
		);
	} else {
		content = createElement(
			'div',
			{ className: 'moda-interact-plan-grid' },
			...state.plans.plans.map((plan) =>
				createElement(PlanCard, {
					key: plan.merchantPricingPlanId,
					plan,
					data: state.data,
					state,
					onSelect,
					actionRef:
						plan.merchantPricingPlanId === firstActionablePlanId
							? nextPlanActionRef
							: undefined,
					locale,
				})
			)
		);
	}

	return createElement(
		'section',
		{
			className: 'moda-interact-plan-section',
			'aria-labelledby': 'moda-interact-plan-section-heading',
		},
		createElement(
			'header',
			{ className: 'moda-interact-plan-section__intro' },
			createElement(
				'p',
				{ className: 'moda-interact-plan-section__eyebrow' },
				__('Subscription plans', 'modainteract')
			),
			createElement(
				'h3',
				{ id: 'moda-interact-plan-section-heading' },
				__(
					'Choose the plan that fits your recovery volume',
					'modainteract'
				)
			)
		),
		content,
		// Shopify uses a separate Manage Plans route. Woo focuses the existing
		// eligible catalogue action instead, never submitting a provider command.
		canManagePlans &&
			state.plansStatus === 'READY' &&
			state.data.currentPlan
			? createElement(
					'div',
					{ className: 'moda-interact-plan-section__actions' },
					createElement(
						'button',
						{
							type: 'button',
							className:
								'moda-interact-plan-section__manage-button',
							disabled: state.command !== null,
							onClick: focusPlanChoice,
						},
						__('Change plan', 'modainteract')
					),
					noAlternatives
						? createElement(
								'p',
								{
									className:
										'moda-interact-plan-section__no-alternatives',
									role: 'status',
								},
								__(
									'No other plans are currently available.',
									'modainteract'
								)
							)
						: null
				)
			: null
	);
}
