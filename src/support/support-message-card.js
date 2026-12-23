import { createElement, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { recoveryConversationHref } from '../recoveries/detail/detail-navigation';
import {
	isMessageInMerchantLanguage,
	MessageTranslation,
} from '../recoveries/detail/conversation/message-translation';

const systemActions = Object.freeze({
	BILLING_FREE_ALLOWANCE_WARNING: 'moda-interact-billing',
	BILLING_SUBSCRIPTION_ENDED: 'moda-interact-billing',
	BILLING_PLAN_UPGRADED: 'moda-interact-billing',
	BILLING_PLAN_DOWNGRADE_SCHEDULED: 'moda-interact-billing',
	BILLING_SAFETY_LIMIT_REACHED: 'moda-interact-billing',
});

/**
 * Fixed first-party targets only; never render a provider-supplied href.
 * @param {Object} message Support message data.
 */
export function supportSystemHref(message) {
	if (
		message.kind === 'SYSTEM' &&
		message.state === 'AVAILABLE' &&
		message.systemCode === 'RECOVERY_INITIAL_OUTREACH_SENT' &&
		message.systemVersion === '1' &&
		typeof message.checkoutRecoveryId === 'string'
	) {
		return recoveryConversationHref(message.checkoutRecoveryId);
	}
	const page =
		message.kind === 'SYSTEM' ? systemActions[message.systemCode] : null;
	return page ? `admin.php?page=${page}` : null;
}

/** @param {Object} message Support message data. */
export function supportSystemActionLabel(message) {
	return message.systemCode === 'RECOVERY_INITIAL_OUTREACH_SENT' &&
		supportSystemHref(message)
		? __('View conversation', 'modainteract')
		: __('View billing', 'modainteract');
}

export function SupportMessageCard({ message, onTranslate }) {
	const [original, setOriginal] = useState(false);
	let sender = __('Moda Support', 'modainteract');
	if (message.kind === 'MERCHANT') {
		sender = __('You', 'modainteract');
	} else if (message.kind === 'SYSTEM') {
		sender = __('System', 'modainteract');
	}
	const translated =
		message.isTranslated === true &&
		typeof message.originalBody === 'string' &&
		typeof message.displayBody === 'string';
	const notReady =
		message.kind !== 'MERCHANT' &&
		(message.displayBody === null || message.displayBody === undefined);
	const href = supportSystemHref(message);
	const hrefLabel = supportSystemActionLabel(message);
	let body;
	if (notReady) {
		body =
			message.state === 'FAILED'
				? __('Translation unavailable', 'modainteract')
				: __('Translation pending', 'modainteract');
	} else if (original) {
		body = message.originalBody;
	} else {
		body = message.displayBody ?? message.originalBody;
	}
	return createElement(
		'li',
		{
			className: `moda-support__message moda-support__message--${
				['MERCHANT', 'SYSTEM', 'ADMINISTRATIVE'].includes(message.kind)
					? message.kind.toLowerCase()
					: 'unknown'
			}`,
		},
		createElement(
			'div',
			{ className: 'moda-support__message-head' },
			createElement('strong', null, sender),
			createElement(
				'time',
				{ dateTime: message.createdAt },
				new Date(message.createdAt).toLocaleString(undefined, {
					month: 'short',
					day: 'numeric',
					hour: 'numeric',
					minute: '2-digit',
				})
			),
			!message.readAt &&
				message.kind !== 'MERCHANT' &&
				message.state === 'AVAILABLE'
				? createElement(
						'span',
						{ className: 'moda-support__unread' },
						__('Unread', 'modainteract')
					)
				: null
		),
		createElement('p', { dir: 'auto' }, body),
		translated
			? createElement(
					'button',
					{
						type: 'button',
						className: 'button-link',
						onClick: () => setOriginal((value) => !value),
					},
					original
						? __('View translation', 'modainteract')
						: __('View original', 'modainteract')
				)
			: null,
		onTranslate &&
			message.kind !== 'MERCHANT' &&
			message.state === 'AVAILABLE' &&
			typeof message.originalBody === 'string' &&
			message.originalBody.trim() &&
			!isMessageInMerchantLanguage(message.sourceLanguageTag) &&
			(!translated ||
				!isMessageInMerchantLanguage(message.displayLanguageTag))
			? createElement(MessageTranslation, {
					text: message.originalBody,
					translate: (_text, language) =>
						onTranslate(message.id, language),
				})
			: null,
		href ? createElement('a', { href }, hrefLabel) : null
	);
}
