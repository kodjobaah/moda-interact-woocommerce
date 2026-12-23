import { createElement } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { humanActionAvailability } from './conversation-command-contract';

function windowDeadline(expires, timeZone) {
	try {
		return new Intl.DateTimeFormat(undefined, {
			dateStyle: 'medium',
			timeStyle: 'short',
			timeZone,
		}).format(new Date(expires));
	} catch {
		return '';
	}
}

// Shopify-aligned control and availability region; no message submission here.
export function HumanModeControls({ summary, human }) {
	const actions = humanActionAvailability(summary);
	let modeLabel = __('Unavailable', 'modainteract');
	if (actions.mode === 'HUMAN') {
		modeLabel = __('Merchant in control', 'modainteract');
	}
	if (actions.mode === 'AI') {
		modeLabel = __('Moda assistant', 'modainteract');
	}
	const busy = human?.busy || human?.checking || !!human?.command;
	const deadline = actions.windowOpen
		? windowDeadline(summary.conversation.windowExpiresAt, summary.timeZone)
		: null;
	return createElement(
		'div',
		{
			className: 'moda-recovery-detail__human-controls',
			'aria-label': __('Human conversation controls', 'modainteract'),
		},
		createElement(
			'div',
			{ className: 'moda-recovery-detail__human-mode' },
			createElement(
				'span',
				{ className: 'moda-recovery-detail__human-mode-status' },
				createElement('span', {
					className: 'moda-recovery-detail__control-indicator',
					'aria-hidden': true,
				}),
				createElement('strong', null, modeLabel)
			),
			actions.canTakeOver
				? createElement(
						'button',
						{
							type: 'button',
							className: 'button',
							disabled: busy,
							onClick: human.onTakeOver,
						},
						__('Take Over', 'modainteract')
					)
				: null,
			actions.canResumeAI
				? createElement(
						'button',
						{
							type: 'button',
							className: 'button',
							disabled: busy,
							onClick: human.onResumeAI,
						},
						__('Resume AI', 'modainteract')
					)
				: null
		),
		createElement(
			'div',
			{ className: 'moda-recovery-detail__availability', role: 'status' },
			createElement(
				'p',
				null,
				actions.windowOpen && deadline
					? `${__('Customer reply window open until', 'modainteract')} ${deadline}`
					: __('Customer service window closed.', 'modainteract')
			),
			actions.suspended
				? createElement(
						'p',
						null,
						__(
							'Human messaging is unavailable for this store.',
							'modainteract'
						)
					)
				: null,
			actions.mode === 'AI' && !actions.suspended
				? createElement(
						'p',
						null,
						__(
							'Take Over to reply as the merchant.',
							'modainteract'
						)
					)
				: null,
			actions.mode === 'HUMAN' &&
				!actions.windowOpen &&
				!actions.suspended &&
				!human?.templates?.length
				? createElement(
						'p',
						null,
						actions.followUpUsed
							? __(
									'The recovery follow-up was already used.',
									'modainteract'
								)
							: __(
									'No server-approved recovery follow-up template is currently available.',
									'modainteract'
								)
					)
				: null
		)
	);
}
