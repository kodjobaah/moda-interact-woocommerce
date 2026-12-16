import { createElement } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

const labels = {
	DETECTED: () => __('Detected', 'moda-interact'),
	MESSAGE_SENT: () => __('Message sent', 'moda-interact'),
	ENGAGED: () => __('Engaged', 'moda-interact'),
	COMPLETED: () => __('Completed', 'moda-interact'),
	EXPIRED: () => __('Expired', 'moda-interact'),
	CANCELLED: () => __('Cancelled', 'moda-interact'),
};

const cancellationLabels = {
	CHECKOUT_RESUMED: () => __('Checkout resumed', 'moda-interact'),
	ORDER_CANCELLED: () => __('Order cancelled', 'moda-interact'),
	CHECKOUT_ALREADY_COMPLETED: () =>
		__('Checkout already completed', 'moda-interact'),
	CHECKOUT_NOT_FOUND: () => __('Checkout no longer found', 'moda-interact'),
	CHECKOUT_VERIFICATION_EXHAUSTED: () =>
		__('Checkout could not be verified', 'moda-interact'),
	TEST_RECOVERY_CANCELLED: () =>
		__('Test recovery cancelled', 'moda-interact'),
};

export function RecoveryStatusBadge({ status, cancellationReason }) {
	if (!Object.hasOwn(labels, status)) {
		return createElement('span', null, __('Unavailable', 'moda-interact'));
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
