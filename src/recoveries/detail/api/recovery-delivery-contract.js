const RETRY_STATUSES = [
	'NONE',
	'NOT_RECORDED',
	'OUTCOME_UNKNOWN',
	'RETRY_PREPARED',
	'SUPERSEDED',
	'CANCELLED',
	'RECOVERY_CLOSED',
	'CUSTOMER_RESPONDED',
	'CONTACT_RESTRICTED',
	'HUMAN_CONTROL',
	'DO_NOT_RETRY',
	'EXHAUSTED',
	'CONFIGURATION_UNAVAILABLE',
	'DISABLED_BY_CONFIG',
	'REPAIR_REQUIRED',
	'REVIEW_REQUIRED',
	'COOLDOWN',
	'AWAITING_REVALIDATION',
];
const DELIVERY_STATES = [
	'NO_RECORDED_SUBMISSION',
	'UNCONFIRMED',
	'PROVIDER_ACCEPTED',
	'DELIVERED',
	'READ',
	'FAILED',
];
const ATTEMPT_STATUSES = [
	'PENDING',
	'WAITING_FOR_RESPONSE',
	'ENGAGED',
	'NO_RESPONSE',
	'CAPACITY_BLOCKED',
	'CANCELLED',
	'FAILED',
];
const FAILURE_REASONS = [
	'MARKETING_RESTRICTED',
	'RECIPIENT_UNDELIVERABLE',
	'MARKETING_OPT_OUT',
	'SERVICE_CONFIGURATION',
	'TEMPORARY_SERVICE_FAILURE',
	'RATE_LIMITED',
	'PERMANENT_FAILURE',
	'OTHER_FAILURE',
];
const CREDIT_STATES = [
	'NOT_RECORDED',
	'UNKNOWN',
	'RESERVED',
	'AMBIGUOUS',
	'RELEASED',
	'DEBIT_RECORDED',
	'RESTORED_SPENDABLE',
	'HELD_FOR_REFUND',
	'HISTORICAL_ONLY',
];

const exact = (value, keys) => value !== null && typeof value === 'object' &&
	!Array.isArray(value) && Object.keys(value).length === keys.length &&
	keys.every((key) => Object.hasOwn(value, key));
const integer = (value, min = 0) => Number.isInteger(value) && value >= min && value <= 2147483647;
const dateOrNull = (value) => value === null || (typeof value === 'string' &&
	/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/.test(value) &&
	Number.isFinite(Date.parse(value)) && new Date(value).toISOString() === value);

function validAttempt(item) {
	return exact(item, ['sequence', 'retry', 'initiatedBy', 'attemptStatus', 'deliveryState', 'sentAt', 'deliveredAt', 'readAt', 'failedAt', 'failureReason', 'credit']) &&
		integer(item.sequence, 1) && item.retry === (item.sequence >= 3) &&
		[null, 'HUMAN', 'AGENT', 'AUTOMATION'].includes(item.initiatedBy) &&
		ATTEMPT_STATUSES.includes(item.attemptStatus) && DELIVERY_STATES.includes(item.deliveryState) &&
		[item.sentAt, item.deliveredAt, item.readAt, item.failedAt].every(dateOrNull) &&
		(item.deliveryState === 'FAILED' ? FAILURE_REASONS.includes(item.failureReason) : (item.failureReason === null || (item.deliveryState === 'NO_RECORDED_SUBMISSION' && ['RECOVERY_ACCESS_UNAVAILABLE', 'RECOVERY_SETTING_DISABLED'].includes(item.failureReason)))) &&
		exact(item.credit, ['state', 'compensatedAt']) && CREDIT_STATES.includes(item.credit.state) && dateOrNull(item.credit.compensatedAt) &&
		(['RESTORED_SPENDABLE', 'HELD_FOR_REFUND', 'HISTORICAL_ONLY'].includes(item.credit.state) === (item.credit.compensatedAt !== null));
}

function validSlot(slot, original) {
	if (!exact(slot, ['state', 'currentSequence', 'retryStatus', 'recordedNotBeforeAt', 'additionalAttemptsRecorded', 'additionalAttemptsRemaining', 'history']) ||
		!['MISSING', 'CURRENT', 'CONFLICT'].includes(slot.state) || !RETRY_STATUSES.includes(slot.retryStatus) ||
		!dateOrNull(slot.recordedNotBeforeAt) ||
		![slot.additionalAttemptsRecorded, slot.additionalAttemptsRemaining].every((value) => value === null || integer(value)) ||
		!Array.isArray(slot.history) || slot.history.length > 100 || !slot.history.every(validAttempt) ||
		slot.history.some((item, index) => index > 0 && item.sequence <= slot.history[index - 1].sequence)) return false;
	const due = ['COOLDOWN', 'AWAITING_REVALIDATION'].includes(slot.retryStatus);
	if (due !== (slot.recordedNotBeforeAt !== null) || (due && (slot.state !== 'CURRENT' ||
		!slot.history.some((item) => item.sequence === slot.currentSequence && item.deliveryState === 'FAILED')))) return false;
	if (slot.state === 'CONFLICT') return slot.currentSequence === null && slot.retryStatus === 'OUTCOME_UNKNOWN' &&
		slot.additionalAttemptsRecorded === null && slot.additionalAttemptsRemaining === null;
	if (slot.additionalAttemptsRecorded !== slot.history.filter((item) => item.retry).length) return false;
	if (slot.state === 'MISSING') return slot.currentSequence === null && slot.history.length === 0 && slot.retryStatus === 'NONE';
	return slot.history[0]?.sequence === original && slot.history.at(-1)?.sequence === slot.currentSequence;
}

/** Mirror the API delivery projection boundary and reject foreign or ambiguous DTOs. */
export function parseRecoveryDeliveryResponse(value, id) {
	if (!exact(value, ['schemaVersion', 'recoveryId', 'initial', 'followUp']) || value.schemaVersion !== 1 ||
		typeof id !== 'string' || !/^[A-Za-z0-9_-]{1,191}$/.test(id) || /[^A-Za-z0-9_-]/.test(id) || value.recoveryId !== id ||
		!validSlot(value.initial, 1) || !validSlot(value.followUp, 2)) throw new Error('remote_response_invalid');
	const sequences = [...value.initial.history, ...value.followUp.history].map((item) => item.sequence);
	if (sequences.length > 100 || new Set(sequences).size !== sequences.length) throw new Error('remote_response_invalid');
	return value;
}
