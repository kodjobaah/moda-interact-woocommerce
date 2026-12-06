import { createElement } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { formatDateTime } from '../recovery-detail-presentation';
import {
	resolveBillingLocale,
	formatQuantity,
} from '../../../billing/presentation-formatters';
import {
	creditStateLabel,
	deliveryStateLabel,
	failureReasonLabel,
	retryStatusLabel,
} from './recovery-delivery-copy';

function field(label, value) {
	return createElement(
		'div',
		{ key: label },
		createElement('dt', null, label),
		createElement('dd', null, value)
	);
}

function DeliveryHistoryEntry({ item, stamp }) {
	const times = [
		[__('Submission time', 'moda-interact'), item.sentAt],
		[__('Delivered', 'moda-interact'), item.deliveredAt],
		[__('Read', 'moda-interact'), item.readAt],
		[__('Failed', 'moda-interact'), item.failedAt],
	];
	return createElement(
		'li',
		{ className: 'moda-recovery-detail__delivery-entry' },
		createElement(
			'strong',
			null,
			item.retry
				? __('Additional attempt', 'moda-interact')
				: __('Original attempt', 'moda-interact')
		),
		createElement('p', null, deliveryStateLabel(item.deliveryState)),
		item.failureReason &&
			createElement('p', null, failureReasonLabel(item.failureReason)),
		createElement(
			'dl',
			null,
			...times
				.filter(([, time]) => time !== null)
				.map(([label, time]) => field(label, stamp(time))),
			field(__('Credit outcome', 'moda-interact'), creditStateLabel(item.credit.state)),
			item.credit.compensatedAt &&
				field(__('Compensation recorded at', 'moda-interact'), stamp(item.credit.compensatedAt))
		)
	);
}

function DeliverySlot({ slot, heading, stamp, locale }) {
	const current = slot.state === 'CURRENT'
		? slot.history.find((item) => item.sequence === slot.currentSequence)
		: null;
	const count = (value) => value === null
		? __('Not available', 'moda-interact')
		: formatQuantity(value, locale);
	return createElement(
		'section',
		{ className: 'moda-recovery-detail__delivery-slot' },
		createElement('h3', null, heading),
		slot.state === 'MISSING'
			? createElement('p', null, __('No delivery attempts recorded.', 'moda-interact'))
			: createElement(
					'div',
					null,
					current && createElement(
						'p',
						null,
						createElement('strong', null, deliveryStateLabel(current.deliveryState)),
						current.failureReason && ` · ${failureReasonLabel(current.failureReason)}`
					),
					createElement(
						'dl',
						null,
						current && field(__('Credit outcome', 'moda-interact'), creditStateLabel(current.credit.state)),
						field(__('Retry status', 'moda-interact'), retryStatusLabel(slot.retryStatus)),
						slot.recordedNotBeforeAt && field(__('Recorded earliest reconsideration', 'moda-interact'), stamp(slot.recordedNotBeforeAt)),
						field(__('Additional attempts recorded', 'moda-interact'), count(slot.additionalAttemptsRecorded)),
						!(current?.deliveryState === 'NO_RECORDED_SUBMISSION' && !current.retry) && field(__('Remaining retry budget', 'moda-interact'), count(slot.additionalAttemptsRemaining))
					),
					slot.state === 'CURRENT' && slot.history.length > 0 &&
						createElement(
							'details',
							null,
							createElement('summary', null, __('Delivery history', 'moda-interact')),
							createElement(
								'ol',
								null,
								...slot.history.map((item) => createElement(DeliveryHistoryEntry, { key: item.sequence, item, stamp }))
							)
						)
				)
	);
}

/** Read only. Refresh reads a GET endpoint; it never schedules a send. */
export function RecoveryDeliveryPanel({ status, data, timeZone, onRefresh }) {
	const locale = resolveBillingLocale();
	const stamp = (value) => formatDateTime(value, timeZone, locale) ?? __('Not available', 'moda-interact');
	const page = status === 'READY' ? data : null;
	const busy = status === 'LOADING' || status === 'IDLE';
	return createElement(
		'section',
		{
			className: 'moda-recovery-detail__card moda-recovery-detail__delivery',
			'aria-labelledby': 'moda-recovery-delivery-heading',
			'aria-busy': busy,
		},
		createElement(
			'div',
			{ className: 'moda-recovery-detail__section-heading' },
			createElement('h2', { id: 'moda-recovery-delivery-heading' }, __('WhatsApp delivery', 'moda-interact')),
			createElement(
				'button',
				{ className: 'button', type: 'button', disabled: busy || !onRefresh, onClick: onRefresh },
				__('Refresh', 'moda-interact')
			)
		),
		page
			? createElement(
					'div',
					null,
					createElement('p', null, __('Moda Interact manages eligible retries automatically. Recorded dates are not guaranteed send times.', 'moda-interact')),
					createElement(DeliverySlot, { slot: page.initial, heading: __('Initial outreach', 'moda-interact'), stamp, locale }),
					createElement(DeliverySlot, { slot: page.followUp, heading: __('Follow-up', 'moda-interact'), stamp, locale })
				)
			: createElement(
					'p',
					{ role: 'status' },
					busy ? __('Loading recoveries…', 'moda-interact') : __('This section could not be loaded.', 'moda-interact')
				)
	);
}
