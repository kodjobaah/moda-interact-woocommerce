import { __ } from '@wordpress/i18n';

export function deliveryStateLabel(state) {
	switch (state) {
		case 'NO_RECORDED_SUBMISSION':
			return __("No submission recorded", 'modainteract');
		case 'UNCONFIRMED':
			return __("Delivery not confirmed", 'modainteract');
		case 'PROVIDER_ACCEPTED':
			return __("Accepted by WhatsApp — delivery not confirmed", 'modainteract');
		case 'DELIVERED':
			return __("Delivered", 'modainteract');
		case 'READ':
			return __("Read", 'modainteract');
		case 'FAILED':
			return __("Failed", 'modainteract');
		default:
			return __('Not available', 'modainteract');
	}
}

export function retryStatusLabel(state) {
	switch (state) {
		case 'NONE':
			return __("No retry pending", 'modainteract');
		case 'NOT_RECORDED':
			return __("No retry decision recorded", 'modainteract');
		case 'OUTCOME_UNKNOWN':
			return __("Delivery not confirmed", 'modainteract');
		case 'RETRY_PREPARED':
			return __("Retry prepared", 'modainteract');
		case 'SUPERSEDED':
			return __("Superseded by newer checkout activity", 'modainteract');
		case 'CANCELLED':
			return __("Retry cancelled", 'modainteract');
		case 'RECOVERY_CLOSED':
			return __("Recovery closed", 'modainteract');
		case 'CUSTOMER_RESPONDED':
			return __("Customer responded", 'modainteract');
		case 'CONTACT_RESTRICTED':
			return __("Customer contact restricted", 'modainteract');
		case 'HUMAN_CONTROL':
			return __("Merchant in control", 'modainteract');
		case 'DO_NOT_RETRY':
			return __("No automatic retry", 'modainteract');
		case 'EXHAUSTED':
			return __("Retry limit reached", 'modainteract');
		case 'CONFIGURATION_UNAVAILABLE':
			return __("Retry configuration unavailable", 'modainteract');
		case 'DISABLED_BY_CONFIG':
			return __("Retries disabled", 'modainteract');
		case 'REPAIR_REQUIRED':
			return __("Service repair required", 'modainteract');
		case 'REVIEW_REQUIRED':
			return __("Delivery review required", 'modainteract');
		case 'COOLDOWN':
			return __("Waiting for cooldown", 'modainteract');
		case 'AWAITING_REVALIDATION':
			return __("Awaiting eligibility checks", 'modainteract');
		default:
			return __('Not available', 'modainteract');
	}
}

export function failureReasonLabel(state) {
	switch (state) {
		case 'RECOVERY_SETTING_DISABLED':
			return __('Checkout Recovery was switched off for this store.', 'modainteract');
		case 'RECOVERY_ACCESS_UNAVAILABLE':
			return __('Checkout Recovery was unavailable for this store when Moda tried to prepare the message. Check that it is enabled and included in your plan.', 'modainteract');
		case 'MARKETING_RESTRICTED':
			return __("WhatsApp temporarily restricted marketing delivery.", 'modainteract');
		case 'RECIPIENT_UNDELIVERABLE':
			return __("The message could not be delivered to the recipient.", 'modainteract');
		case 'MARKETING_OPT_OUT':
			return __("The recipient opted out of marketing messages.", 'modainteract');
		case 'SERVICE_CONFIGURATION':
			return __("A messaging service configuration issue requires attention.", 'modainteract');
		case 'TEMPORARY_SERVICE_FAILURE':
			return __("Temporary messaging service failure.", 'modainteract');
		case 'RATE_LIMITED':
			return __("Messaging rate limit reached.", 'modainteract');
		case 'PERMANENT_FAILURE':
			return __("Permanent delivery failure.", 'modainteract');
		case 'OTHER_FAILURE':
			return __("Other delivery failure.", 'modainteract');
		default:
			return __('Not available', 'modainteract');
	}
}

export function creditStateLabel(state) {
	switch (state) {
		case 'NOT_RECORDED':
			return __("No attributable credit record", 'modainteract');
		case 'UNKNOWN':
			return __("Credit outcome unavailable", 'modainteract');
		case 'RESERVED':
			return __("Credit reserved", 'modainteract');
		case 'AMBIGUOUS':
			return __("Credit outcome awaiting reconciliation", 'modainteract');
		case 'RELEASED':
			return __("Reservation released", 'modainteract');
		case 'DEBIT_RECORDED':
			return __("Credit deduction recorded", 'modainteract');
		case 'RESTORED_SPENDABLE':
			return __("Credit restored to spendable capacity", 'modainteract');
		case 'HELD_FOR_REFUND':
			return __("Credit held for refund", 'modainteract');
		case 'HISTORICAL_ONLY':
			return __("Historical accounting correction only", 'modainteract');
		default:
			return __('Not available', 'modainteract');
	}
}
