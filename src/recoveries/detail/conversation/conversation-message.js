import { createElement } from '@wordpress/element';
import { MessageTranslation } from './message-translation';
import { __ } from '@wordpress/i18n';
import { safeRecoveryMessageUrl } from '../api/recovery-message-url';

/**
 * Escape all message content using React text nodes; link only safe HTTP(S) URLs.
 * @param {Object} root0
 * @param {string} root0.text
 */
export function SafeMessageText({ text }) {
	return createElement(
		'p',
		{ className: 'moda-recovery-detail__message-text', dir: 'auto' },
		...(typeof text === 'string'
			? text.split(/(https?:\/\/[^\s<>]+)/giu)
			: []
		).map((part, index) => {
			return safeRecoveryMessageUrl(part)
				? createElement(
						'a',
						{
							key: index,
							href: part,
							target: '_blank',
							rel: 'noopener noreferrer',
						},
						part
					)
				: part;
		})
	);
}

function messageImage(url) {
	return safeRecoveryMessageUrl(url, true)
		? createElement('img', {
				src: url,
				alt: '',
				loading: 'lazy',
				referrerPolicy: 'no-referrer',
			})
		: null;
}

function receipt({ deliveryStatus, sentAt, deliveredAt, readAt }) {
	return deliveryStatus
		? createElement(
				'div',
				{ className: 'moda-recovery-detail__receipt' },
				deliveryStatus,
				...[sentAt, deliveredAt, readAt].map((date, index) =>
					date
						? createElement('span', { key: index }, ` · ${date}`)
						: null
				)
			)
		: null;
}

function SentParts({ parts }) {
	return createElement(
		'div',
		{ className: 'moda-recovery-detail__sent-template' },
		...parts.map((part) => {
			const sent = ['ACKNOWLEDGED', 'DELIVERED', 'READ'].includes(
				part.state
			);
			return createElement(
				'div',
				{
					key: part.ordinal,
					className: 'moda-recovery-detail__sent-template',
				},
				sent && part.hasImage
					? (messageImage(part.imageUrl) ??
							createElement(
								'p',
								null,
								__('Image unavailable', 'moda-interact')
							))
					: null,
				sent && part.body
					? createElement(SafeMessageText, { text: part.body })
					: null,
				receipt(part)
			);
		})
	);
}

function SentTemplate({ template }) {
	return createElement(
		'div',
		{ className: 'moda-recovery-detail__sent-template' },
		messageImage(template.imageUrl),
		template.headerText
			? createElement('strong', { dir: 'auto' }, template.headerText)
			: null,
		createElement(SafeMessageText, { text: template.body }),
		template.footer
			? createElement(SafeMessageText, { text: template.footer })
			: null,
		...template.buttons.map(({ label, url }, index) =>
			createElement(
				safeRecoveryMessageUrl(url) ? 'a' : 'span',
				{
					key: index,
					className: 'moda-recovery-detail__sent-template-button',
					...(safeRecoveryMessageUrl(url)
						? {
								href: url,
								target: '_blank',
								rel: 'noopener noreferrer',
							}
						: {}),
				},
				label
			)
		)
	);
}

const SENDER = {
	assistant: 'Moda assistant',
	customer: 'Customer',
	automation: 'Automated message',
	team: 'Team member',
};

function senderLabel(sender) {
	// Keep gettext calls literal so WordPress translation extraction sees them.
	switch (SENDER[sender]) {
		case 'Moda assistant':
			return __('Moda assistant', 'moda-interact');
		case 'Customer':
			return __('Customer', 'moda-interact');
		case 'Automated message':
			return __('Automated message', 'moda-interact');
		case 'Team member':
			return __('Team member', 'moda-interact');
		default:
			return __('Unknown sender', 'moda-interact');
	}
}

/**
 * Testable message bubble; input is presentation data, not an API contract.
 * @param {Object} root0
 * @param {Object} root0.message
 */
export function ConversationMessage({ message, translate }) {
	const direction =
		message?.direction === 'outbound' ? 'outbound' : 'inbound';
	let content = createElement(SafeMessageText, { text: message.text ?? '' });
	const parts = direction === 'outbound' ? message.parts : null;
	if (parts?.length) {
		content = createElement(SentParts, { parts });
	} else if (direction === 'outbound' && message.template) {
		content = createElement(SentTemplate, { template: message.template });
	} else if (direction === 'outbound' && message.imageUrl) {
		content = createElement(
			'div',
			{ className: 'moda-recovery-detail__sent-template' },
			messageImage(message.imageUrl),
			content
		);
	} else if (message.contentType === 'AUDIO') {
		content = createElement(
			'div',
			null,
			createElement('strong', null, __('Voice message', 'moda-interact')),
			message.text
				? createElement(SafeMessageText, { text: message.text })
				: createElement(
						'p',
						null,
						__('Transcription unavailable', 'moda-interact')
					)
		);
	} else if (message.contentType !== 'TEXT') {
		content = createElement(
			'p',
			null,
			__('Unsupported message', 'moda-interact')
		);
	}
	return createElement(
		'li',
		{
			className: `moda-recovery-detail__bubble moda-recovery-detail__bubble--${direction}`,
		},
		createElement(
			'div',
			{ className: 'moda-recovery-detail__bubble-heading' },
			createElement('strong', null, senderLabel(message.sender)),
			message.createdAt
				? createElement(
						'time',
						{ dateTime: message.instant || undefined },
						message.time || message.createdAt
					)
				: null
		),
		content,
		translate &&
			message.sender === 'customer' &&
			message.contentType === 'TEXT' &&
			message.text
			? createElement(MessageTranslation, {
					text: message.text,
					translate,
				})
			: null,
		message.moderationStatus === 'BLOCK'
			? createElement(
					'p',
					{ role: 'status' },
					__('Message blocked by moderation.', 'moda-interact')
				)
			: null,
		message.moderationStatus === 'REVIEW_REQUIRED'
			? createElement(
					'p',
					{ role: 'status' },
					__('Message requires review.', 'moda-interact')
				)
			: null,
		message.moderationStatus === 'RETRYABLE_ERROR'
			? createElement(
					'p',
					{ role: 'status' },
					__('Moderation temporarily unavailable.', 'moda-interact')
				)
			: null,
		parts?.length ? null : receipt(message)
	);
}
