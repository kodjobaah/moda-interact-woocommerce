import { createElement } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { CheckoutBasket } from '../detail/context/checkout-basket';
import { formatDateTime } from '../detail/recovery-detail-presentation';
import { RecoveryStatusBadge } from '../list/recovery-status-badge';
import { CheckoutCycleConversation } from './checkout-cycle-conversation';

export function checkoutCycleLabel(cycle) {
	return sprintf(
		/* translators: %d: recovery cycle number for the same checkout. */
		__('Recovery cycle %d', 'moda-interact'),
		cycle
	);
}

export function CheckoutCycleCard({ item, timeZone }) {
	return createElement(
		'li',
		{ className: 'moda-recoveries__cycle' },
		createElement(
			'header',
			null,
			createElement('h4', null, checkoutCycleLabel(item.cycle)),
			createElement(
				'time',
				{ dateTime: item.detectedAt },
				formatDateTime(item.detectedAt, timeZone)
			),
			createElement(RecoveryStatusBadge, {
				status: item.status,
				cancellationReason: item.cancellationReason,
			})
		),
		createElement(CheckoutBasket, { basket: item.basket }),
		createElement(CheckoutCycleConversation, { id: item.id, timeZone })
	);
}
