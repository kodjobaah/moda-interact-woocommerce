import { createElement } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

const labels = {
	DETECTED: () => __('Detected', 'modainteract'),
	MESSAGE_SENT: () => __('Message sent', 'modainteract'),
	ENGAGED: () => __('Engaged', 'modainteract'),
	COMPLETED: () => __('Completed', 'modainteract'),
	EXPIRED: () => __('Expired', 'modainteract'),
	CANCELLED: () => __('Cancelled', 'modainteract'),
};

const cancellationLabels = {
	CHECKOUT_RESUMED: () => __('Checkout resumed', 'modainteract'),
	ORDER_CANCELLED: () => __('Order cancelled', 'modainteract'),
	CHECKOUT_ALREADY_COMPLETED: () =>
		__('Checkout already completed', 'modainteract'),
	CHECKOUT_NOT_FOUND: () => __('Checkout no longer found', 'modainteract'),
	CHECKOUT_VERIFICATION_EXHAUSTED: () =>
		__('Checkout could not be verified', 'modainteract'),
	TEST_RECOVERY_CANCELLED: () =>
		__('Test recovery cancelled', 'modainteract'),
};

export function RecoveryStatusBadge({ status, cancellationReason }) {
	if (!Object.hasOwn(labels, status)) {
		return createElement('span', null, __('Unavailable', 'modainteract'));
	}
	return createElement(
		'span',
		{
			className: `moda-recoveries__badge moda-recoveries__badge--${status}`,
		},
		status === 'CANCELLED' &&
			Object.hasOwn(cancellationLabels, cancellationReason)
			? cancellationLabels[cancellationReason]()
			: labels[status]()
	);
}
