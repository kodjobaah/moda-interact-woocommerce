import { createElement, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { RecoveryStatusBadge } from './recovery-status-badge';
import { sendRecoveryApproval } from '../manual-approval-panel';
import { CheckoutCycleHistory } from '../cycles/checkout-cycle-history';
import { checkoutCycleLabel } from '../cycles/checkout-cycle-card';

function RetryRecovery({ id }) {
	const [state, setState] = useState(null);
	async function retry() {
		setState('sending');
		try {
			await sendRecoveryApproval([id]);
			setState('accepted');
		} catch {
			setState('failed');
		}
	}
	return createElement(
		'div',
		null,
		createElement(
			'button',
			{
				type: 'button',
				className: 'button',
				disabled: state === 'sending',
				onClick: retry,
			},
			__('Retry', 'moda-interact')
		),
		state === 'accepted' &&
			createElement(
				'p',
				{ role: 'status' },
				__('Saved.', 'moda-interact')
			),
		state === 'failed' &&
			createElement(
				'p',
				{ role: 'status' },
				__(
					'The change could not be saved. Refresh and try again.',
					'moda-interact'
				)
			)
	);
}

function Detail({ label, children }) {
	return createElement(
		'div',
		null,
		createElement('dt', null, label),
		createElement('dd', null, children)
	);
}

/**
 * Presentation-only DTO; no checkout/customer fixtures are bundled into production.
 *
 * @param {Object}      root0            - Component props.
 * @param {Object}      root0.item       - Recovery row.
 * @param {string|null} root0.detailHref - WordPress Admin detail URL when available.
 * @return {Object} Row element.
 */
export function RecoveryRow({
	item,
	detailHref = null,
	hasRecoveryCredits = null,
	timeZone = null,
}) {
	return createElement(
		'li',
		{ className: 'moda-recoveries__row' },
		createElement(
			'div',
			{ className: 'moda-recoveries__customer' },
			createElement(
				'h3',
				{ dir: 'auto' },
				detailHref
					? createElement(
							'a',
							{ href: detailHref },
							item.customerName || __('Guest', 'moda-interact')
						)
					: item.customerName || __('Guest', 'moda-interact')
			),
			item.customerEmail
				? createElement('p', { dir: 'auto' }, item.customerEmail)
				: null,
			item.cycle && createElement('p', null, checkoutCycleLabel(item.cycle)),
			item.checkoutDate
				? createElement(
						'p',
						null,
						sprintf(
							/* translators: %s: the checkout date shown to the merchant. */
							__('Checkout · %s', 'moda-interact'),
							item.checkoutDate
						)
					)
				: null
		),
		createElement(
			'dl',
			{ className: 'moda-recoveries__row-metadata' },
			createElement(
				Detail,
				{ label: __('Status', 'moda-interact') },
				item.capacityBlocked && hasRecoveryCredits === false
					? createElement(
							'div',
							null,
							createElement(
								'span',
								{
									className:
										'moda-recoveries__badge moda-recoveries__badge--DETECTED',
								},
								__(
									'No recovery credits available',
									'moda-interact'
								)
							),
							createElement(
								'div',
								null,
								createElement(
									'a',
									{
										href: 'admin.php?page=moda-interact-billing',
									},
									__('Add top-up', 'moda-interact')
								)
							)
						)
					: createElement(
							'div',
							null,
							createElement(RecoveryStatusBadge, {
								status: item.status,
								cancellationReason: item.cancellationReason,
							}),
							item.capacityBlocked &&
								createElement(RetryRecovery, { id: item.id })
						)
			),
			createElement(
				Detail,
				{ label: __('Checkout value', 'moda-interact') },
				item.checkoutValue || __('Unavailable', 'moda-interact')
			),
			createElement(
				Detail,
				{ label: __('Started', 'moda-interact') },
				item.startedAt || __('Unavailable', 'moda-interact')
			),
			item.pendingRetry &&
				createElement(
					Detail,
					{
						label: item.pendingRetry.delayReason
							? __('First send from', 'moda-interact')
							: __('Next retry from', 'moda-interact'),
					},
					item.pendingRetry.nextAttemptAt
				),
			item.pendingRetry?.delayReason &&
				createElement(
					Detail,
					{ label: __('Delay reason', 'moda-interact') },
					item.pendingRetry.delayReason
				),
			item.pendingRetry &&
				createElement(
					Detail,
					{ label: __('Attempts made', 'moda-interact') },
					item.pendingRetry.attemptsMade
				)
		),
		item.cycle > 1 && createElement(CheckoutCycleHistory, { id: item.id, timeZone })
	);
}
