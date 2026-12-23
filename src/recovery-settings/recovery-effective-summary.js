import { createElement } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

function effectiveOffer(mode) {
	switch (mode) {
		case 'NONE':
			return __('Do not offer a discount', 'modainteract');
		case 'FIXED':
			return __('Specific discount', 'modainteract');
		case 'AI_BEST_APPLICABLE':
			return __('AI-selected applicable discount', 'modainteract');
		default:
			return __('Unavailable', 'modainteract');
	}
}

function effectiveFollowUp(data, placeholder) {
	if (!data) {
		return placeholder;
	}
	if (!data.followUpEnabled) {
		return __('Effective follow-up: disabled', 'modainteract');
	}
	return sprintf(
		/* translators: %d: minutes until automatic follow-up. */
		__('Effective follow-up: %d minutes', 'modainteract'),
		data.followUpDelayMinutes
	);
}

// Presentation only: never substitute guesses for a failed policy read.
export function RecoveryEffectiveSummary({ state, onRetry }) {
	const ready = state?.status === 'READY' && state.data;
	const data = ready ? state.data : null;
	const placeholder =
		state?.status === 'LOADING'
			? __('Loading…', 'modainteract')
			: __('Unavailable', 'modainteract');
	const cards = [
		{
			label: __('Recovery start', 'modainteract'),
			value: data
				? sprintf(
						/* translators: %d: number of minutes before recovery starts. */
						__('Effective value: %d minutes', 'modainteract'),
						data.recoveryDelayMinutes
					)
				: placeholder,
		},
		{
			label: __('Recovery offer', 'modainteract'),
			value: data
				? sprintf(
						/* translators: %s: effective offer setting. */
						__('Currently active: %s', 'modainteract'),
						effectiveOffer(data.recoveryOfferMode)
					)
				: placeholder,
		},
		{
			label: __('No-response follow-up', 'modainteract'),
			value: effectiveFollowUp(data, placeholder),
		},
	];
	const extras = [];
	if (data?.source === 'ADMIN_OVERRIDE') {
		extras.push(
			createElement(
				'span',
				{
					className: 'moda-interact-recovery__override',
					role: 'status',
				},
				__(
					'Effective settings include an administrator override',
					'modainteract'
				)
			)
		);
	}
	if (state?.status === 'ERROR') {
		extras.push(
			createElement(
				'button',
				{ type: 'button', className: 'button', onClick: onRetry },
				__('Retry recovery summary', 'modainteract')
			)
		);
	}
	return createElement(
		'div',
		{
			className: 'moda-interact-recovery__effective-grid',
			'aria-label': __('Effective recovery settings', 'modainteract'),
		},
		...cards.map(({ label, value }) =>
			createElement(
				'div',
				{
					className: 'moda-interact-recovery__effective-card',
					key: label,
				},
				createElement('span', null, label),
				createElement('strong', null, value)
			)
		),
		...extras
	);
}
