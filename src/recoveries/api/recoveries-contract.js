/** Browser-side verification of the minimal paginated Woo recovery read DTO. */
export const RECOVERY_PAGE_SIZES = [10, 20, 25, 50];
export const RECOVERY_STATUSES = [
	'DETECTED',
	'MESSAGE_SENT',
	'ENGAGED',
	'COMPLETED',
	'EXPIRED',
	'CANCELLED',
];
export const RECOVERY_FILTERS = ['all', 'ongoing', ...RECOVERY_STATUSES];
export const RECOVERY_DELIVERY_FILTERS = [
	'confirmed',
	'failed',
	'pending',
	'history',
];

function record(value) {
	return value !== null && typeof value === 'object' && !Array.isArray(value);
}

function exact(value, fields) {
	return (
		record(value) &&
		Object.keys(value).length === fields.length &&
		fields.every((field) => Object.hasOwn(value, field))
	);
}

function optionalText(value, maxLength) {
	return (
		value === null ||
		(typeof value === 'string' && value.length <= maxLength)
	);
}

function timestamp(value) {
	return (
		typeof value === 'string' &&
		/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/.test(value) &&
		!Number.isNaN(Date.parse(value)) &&
		new Date(value).toISOString() === value
	);
}

export function hasValidCancellationReason(value) {
	return (
		!Object.hasOwn(value, 'cancellationReason') ||
		(value.status === 'CANCELLED' &&
			typeof value.cancellationReason === 'string' &&
			/^[A-Z][A-Z0-9_]{0,63}$/.test(value.cancellationReason))
	);
}

function recoveryItem(value, pending) {
	if (!record(value)) return false;
	const hasCapacityBlock = Object.hasOwn(value, 'capacityBlocked');
	if (
		(hasCapacityBlock &&
			(value.capacityBlocked !== true || value.status !== 'DETECTED')) ||
		!hasValidCancellationReason(value) ||
		(Object.hasOwn(value, 'cycle') &&
			(!Number.isInteger(value.cycle) || value.cycle < 1 || value.cycle > 2147483647)) ||
		!exact(value, [
			'id',
			'status',
			'detectedAt',
			'lastActivityAt',
			'totalPrice',
			'currency',
			'customer',
			...(pending ? ['pendingRetry'] : []),
			...(hasCapacityBlock ? ['capacityBlocked'] : []),
			...(Object.hasOwn(value, 'cycle') ? ['cycle'] : []),
			...(Object.hasOwn(value, 'cancellationReason')
				? ['cancellationReason']
				: []),
		]) ||
		typeof value.id !== 'string' ||
		!/^[A-Za-z0-9_-]{1,191}$/.test(value.id) ||
		!RECOVERY_STATUSES.includes(value.status) ||
		!timestamp(value.detectedAt) ||
		!timestamp(value.lastActivityAt) ||
		!(
			value.totalPrice === null ||
			(typeof value.totalPrice === 'string' &&
				/^-?\d{1,40}(?:\.\d{1,30})?$/.test(value.totalPrice))
		) ||
		!(
			value.currency === null ||
			(typeof value.currency === 'string' &&
				/^[A-Z]{3}$/.test(value.currency))
		)
	) {
		return false;
	}
	if (pending) {
		const retry = value.pendingRetry;
		const firstSend = record(retry) && Object.hasOwn(retry, 'reason');
		if (
			!exact(retry, [
				'nextAttemptAt',
				'attemptsMade',
				...(firstSend ? ['reason'] : []),
			]) ||
			!timestamp(retry.nextAttemptAt) ||
			!Number.isSafeInteger(retry.attemptsMade) ||
			(firstSend
				? retry.reason !== 'RECIPIENT_COOLDOWN' ||
					retry.attemptsMade !== 0 ||
					value.status !== 'DETECTED'
				: retry.attemptsMade < 1)
		) {
			return false;
		}
	}
	return (
		value.customer === null ||
		(exact(value.customer, ['displayName', 'email']) &&
			optionalText(value.customer.displayName, 160) &&
			optionalText(value.customer.email, 320))
	);
}

/**
 * Reject unknown fields so provider identifiers, URLs or credentials cannot leak into the UI.
 * @param {unknown} value
 */
export function parseRecoveriesResponse(value) {
	const hasDelivery = record(value) && Object.hasOwn(value, 'delivery');
	if (
		!exact(value, [
			'schemaVersion',
			'timeZone',
			'from',
			'to',
			'q',
			'status',
			'page',
			'pageSize',
			'total',
			'totalPages',
			'hasPrevious',
			'hasNext',
			'items',
			...(hasDelivery ? ['delivery'] : []),
		]) ||
		value.schemaVersion !== 1 ||
		typeof value.timeZone !== 'string' ||
		!value.timeZone ||
		value.timeZone.length > 255 ||
		typeof value.from !== 'string' ||
		!/^\d{4}-\d{2}-\d{2}$/.test(value.from) ||
		typeof value.to !== 'string' ||
		!/^\d{4}-\d{2}-\d{2}$/.test(value.to) ||
		typeof value.q !== 'string' ||
		[...value.q].length > 100 ||
		!RECOVERY_FILTERS.includes(value.status) ||
		(hasDelivery && !RECOVERY_DELIVERY_FILTERS.includes(value.delivery)) ||
		!Number.isSafeInteger(value.page) ||
		value.page < 1 ||
		value.page > 9999 ||
		!RECOVERY_PAGE_SIZES.includes(value.pageSize) ||
		!Number.isSafeInteger(value.total) ||
		value.total < 0 ||
		!Number.isSafeInteger(value.totalPages) ||
		value.totalPages !==
			Math.max(1, Math.ceil(value.total / value.pageSize)) ||
		value.page > value.totalPages ||
		value.hasPrevious !== value.page > 1 ||
		value.hasNext !== value.page < value.totalPages ||
		!Array.isArray(value.items) ||
		value.items.length > value.pageSize ||
		!value.items.every((item) =>
			recoveryItem(item, value.delivery === 'pending')
		)
	) {
		throw new Error('remote_response_invalid');
	}
	return value;
}
