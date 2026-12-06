import { __ } from '@wordpress/i18n';

export function deliveryStateLabel(state) {
	switch (state) {
		case 'NO_RECORDED_SUBMISSION':
			return __("No submission recorded", 'moda-interact');
		case 'UNCONFIRMED':
			return __("Delivery not confirmed", 'moda-interact');
		case 'PROVIDER_ACCEPTED':
			return __("Accepted by WhatsApp — delivery not confirmed", 'moda-interact');
		case 'DELIVERED':
			return __("Delivered", 'moda-interact');
		case 'READ':
			return __("Read", 'moda-interact');
		case 'FAILED':
			return __("Failed", 'moda-interact');
		default:
			return __('Not available', 'moda-interact');
	}
}

export function retryStatusLabel(state) {
	switch (state) {
		case 'NONE':
			return __("No retry pending", 'moda-interact');
		case 'NOT_RECORDED':
			return __("No retry decision recorded", 'moda-interact');
		case 'OUTCOME_UNKNOWN':
			return __("Delivery not confirmed", 'moda-interact');
		case 'RETRY_PREPARED':
			return __("Retry prepared", 'moda-interact');
		case 'SUPERSEDED':
			return __("Superseded by newer checkout activity", 'moda-interact');
		case 'CANCELLED':
			return __("Retry cancelled", 'moda-interact');
		case 'RECOVERY_CLOSED':
			return __("Recovery closed", 'moda-interact');
		case 'CUSTOMER_RESPONDED':
			return __("Customer responded", 'moda-interact');
		case 'CONTACT_RESTRICTED':
			return __("Customer contact restricted", 'moda-interact');
		case 'HUMAN_CONTROL':
			return __("Merchant in control", 'moda-interact');
		case 'DO_NOT_RETRY':
			return __("No automatic retry", 'moda-interact');
		case 'EXHAUSTED':
			return __("Retry limit reached", 'moda-interact');
		case 'CONFIGURATION_UNAVAILABLE':
			return __("Retry configuration unavailable", 'moda-interact');
		case 'DISABLED_BY_CONFIG':
			return __("Retries disabled", 'moda-interact');
		case 'REPAIR_REQUIRED':
			return __("Service repair required", 'moda-interact');
		case 'REVIEW_REQUIRED':
			return __("Delivery review required", 'moda-interact');
		case 'COOLDOWN':
			return __("Waiting for cooldown", 'moda-interact');
		case 'AWAITING_REVALIDATION':
			return __("Awaiting eligibility checks", 'moda-interact');
		default:
			return __('Not available', 'moda-interact');
	}
}

export function failureReasonLabel(state) {
	switch (state) {
		case 'RECOVERY_SETTING_DISABLED':
			return __('Checkout Recovery was switched off for this store.', 'moda-interact');
		case 'RECOVERY_ACCESS_UNAVAILABLE':
			return __('Checkout Recovery was unavailable for this store when Moda tried to prepare the message. Check that it is enabled and included in your plan.', 'moda-interact');
		case 'MARKETING_RESTRICTED':
			return __("WhatsApp temporarily restricted marketing delivery.", 'moda-interact');
		case 'RECIPIENT_UNDELIVERABLE':
			return __("The message could not be delivered to the recipient.", 'moda-interact');
		case 'MARKETING_OPT_OUT':
			return __("The recipient opted out of marketing messages.", 'moda-interact');
		case 'SERVICE_CONFIGURATION':
			return __("A messaging service configuration issue requires attention.", 'moda-interact');
		case 'TEMPORARY_SERVICE_FAILURE':
			return __("Temporary messaging service failure.", 'moda-interact');
		case 'RATE_LIMITED':
			return __("Messaging rate limit reached.", 'moda-interact');
		case 'PERMANENT_FAILURE':
			return __("Permanent delivery failure.", 'moda-interact');
		case 'OTHER_FAILURE':
			return __("Other delivery failure.", 'moda-interact');
		default:
			return __('Not available', 'moda-interact');
	}
}

export function creditStateLabel(state) {
	switch (state) {
		case 'NOT_RECORDED':
			return __("No attributable credit record", 'moda-interact');
		case 'UNKNOWN':
			return __("Credit outcome unavailable", 'moda-interact');
		case 'RESERVED':
			return __("Credit reserved", 'moda-interact');
		case 'AMBIGUOUS':
			return __("Credit outcome awaiting reconciliation", 'moda-interact');
		case 'RELEASED':
			return __("Reservation released", 'moda-interact');
		case 'DEBIT_RECORDED':
			return __("Credit deduction recorded", 'moda-interact');
		case 'RESTORED_SPENDABLE':
			return __("Credit restored to spendable capacity", 'moda-interact');
		case 'HELD_FOR_REFUND':
			return __("Credit held for refund", 'moda-interact');
		case 'HISTORICAL_ONLY':
			return __("Historical accounting correction only", 'moda-interact');
		default:
			return __('Not available', 'moda-interact');
	}
}
