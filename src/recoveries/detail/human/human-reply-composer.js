import { createElement, useState } from '@wordpress/element';
import { MessageTranslation } from '../conversation/message-translation';
import { __ } from '@wordpress/i18n';
import { humanActionAvailability } from './conversation-command-contract';

function errorLabel(error) {
	switch (error) {
		case 'STALE_CONTROL_REVISION':
		case 'CONVERSATION_CONTROL_CONFLICT':
			return __(
				'Conversation changed. Refresh before retrying.',
				'modainteract'
			);
		case 'HUMAN_MESSAGING_SUSPENDED':
			return __(
				'Human messaging is unavailable for this store.',
				'modainteract'
			);
		case 'SERVICE_WINDOW_CLOSED':
			return __(
				'The customer service window is closed.',
				'modainteract'
			);
		case 'FOLLOW_UP_UNAVAILABLE':
			return __('Recovery follow-up is not available.', 'modainteract');
		case 'TEMPLATE_NOT_ALLOWED':
			return __(
				'Approved follow-up template unavailable.',
				'modainteract'
			);
		case 'HUMAN_CONTENT_INVALID':
			return __('Please revise the message.', 'modainteract');
		default:
			return __(
				'Unable to confirm the command. Check status before retrying.',
				'modainteract'
			);
	}
}

// Composer stays below the transcript; it never starts a second send while a command exists.
export function HumanReplyComposer({ summary, human }) {
	const [draft, setDraft] = useState('');
	const [templateKey, setTemplateKey] = useState('');
	const choices = human?.templates ?? [];
	const keyFor = (choice) => choice.name + ':' + choice.language;
	const selected =
		choices.find((choice) => keyFor(choice) === templateKey) ?? choices[0];
	const actions = humanActionAvailability(summary);
	const pending = human?.busy || human?.checking || !!human?.command;
	const replyLimit = summary?.conversation?.merchantReplyMaxLength ?? 4000;
	const message = draft.trim();
	const replyUnavailable = replyLimit === 0;
	const draftTooLong = !replyUnavailable && message.length > replyLimit;
	const canSend = actions.canText && !pending && !replyUnavailable && !!message && !draftTooLong;
	const submit = async (event) => {
		event.preventDefault();
		if (!canSend) {
			return;
		}
		if (await human.onSendText(message)) {
			setDraft('');
		}
	};
	return createElement(
		'div',
		{ className: 'moda-recovery-detail__reply-region' },
		actions.canText || (actions.mode === 'HUMAN' && actions.windowOpen)
			? createElement(
					'form',
					{
						onSubmit: submit,
						className: 'moda-recovery-detail__composer',
					},
					createElement(
						'label',
						{ htmlFor: 'moda-recovery-human-text' },
						__('Reply to customer', 'modainteract')
					),
					createElement('textarea', {
						id: 'moda-recovery-human-text',
						value: draft,
						rows: 3,
						dir: 'auto',
						disabled: !actions.canText || pending || replyUnavailable,
						'aria-invalid': draftTooLong,
						'aria-describedby': 'moda-recovery-human-text-length',
						onChange: (event) => setDraft(event.target.value),
					}),
					createElement(
						'p',
						{
							id: 'moda-recovery-human-text-length',
							className: 'moda-recovery-detail__muted',
							role: draftTooLong || replyUnavailable ? 'alert' : undefined,
						},
						replyUnavailable
							? errorLabel('HUMAN_CONTENT_INVALID')
							: `${message.length} / ${replyLimit}${draftTooLong ? ' ' + errorLabel('HUMAN_CONTENT_INVALID') : ''}`
					),
					human?.onTranslate && actions.canText
						? createElement(MessageTranslation, {
								text: draft,
								suggestedLanguage: human.replyLanguageTag,
								translate: human.onTranslate,
								onUse: setDraft,
								disabled: pending || replyUnavailable,
							})
						: null,
					createElement(
						'div',
						{ className: 'moda-recovery-detail__composer-actions' },
						createElement(
							'button',
							{
								type: 'submit',
								className: 'button button-primary',
								disabled: !canSend,
							},
							__('Queue reply', 'modainteract')
						)
					)
				)
			: null,
		actions.canText || (actions.mode === 'HUMAN' && actions.windowOpen)
			? createElement(
					'p',
					{ className: 'moda-recovery-detail__muted' },
					__(
						'A queued reply is not a confirmed WhatsApp send.',
						'modainteract'
					)
				)
			: null,
		actions.canRequestTemplates && selected
			? createElement(
					'form',
					{
						className: 'moda-recovery-detail__composer',
						onSubmit: (event) => {
							event.preventDefault();
							if (!pending) void human.onSendTemplate(selected);
						},
					},
					createElement(
						'label',
						{ htmlFor: 'moda-approved-follow-up' },
						__('Follow-up', 'modainteract')
					),
					createElement(
						'select',
						{
							id: 'moda-approved-follow-up',
							value: keyFor(selected),
							disabled: pending,
							onChange: (event) =>
								setTemplateKey(event.target.value),
						},
						choices.map((choice) =>
							createElement(
								'option',
								{ key: keyFor(choice), value: keyFor(choice) },
								choice.name + ' (' + choice.language + ')'
							)
						)
					),
					createElement(
						'button',
						{
							type: 'submit',
							className: 'button button-primary',
							disabled: pending,
						},
						__('Send', 'modainteract')
					)
				)
			: null,
		human?.templateLookupFailed
			? createElement(
					'p',
					{ role: 'alert' },
					__(
						'Approved follow-up template unavailable.',
						'modainteract'
					)
				)
			: null,
		human?.error
			? createElement('p', { role: 'alert' }, errorLabel(human.error))
			: null,
		human?.error && human?.retryable && !human.command
			? createElement(
					'button',
					{
						type: 'button',
						className: 'button',
						disabled: human.busy,
						onClick: human.onRetry,
					},
					__('Retry same request', 'modainteract')
				)
			: null
	);
}
