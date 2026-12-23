import { createElement } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

export function RecoveryResultsState({ state, onRetry, onClear }) {
	const messages = {
		UNAVAILABLE: () =>
			__('Recovery data is not connected.', 'modainteract'),
		LOADING: () => __('Loading recoveries…', 'modainteract'),
		NEVER_USED: () => __('No recoveries yet', 'modainteract'),
		EMPTY: () => __('No matching recoveries', 'modainteract'),
		ERROR: () => __('Recoveries could not be loaded.', 'modainteract'),
	};

	return createElement(
		'div',
		{
			className: `moda-recoveries__state moda-recoveries__state--${state.toLowerCase()}`,
			role: state === 'ERROR' ? 'alert' : 'status',
		},
		createElement(
			'h3',
			null,
			messages[state]?.() ?? __('Unavailable', 'modainteract')
		),
		state === 'UNAVAILABLE'
			? createElement(
					'p',
					null,
					__(
						'Recovery records will appear after the read API is connected.',
						'modainteract'
					)
				)
			: null,
		state === 'NEVER_USED'
			? createElement(
					'p',
					null,
					__(
						'Recovery records will appear here when recovery starts.',
						'modainteract'
					)
				)
			: null,
		state === 'EMPTY'
			? createElement(
					'p',
					null,
					__(
						'Try another date range, customer or status.',
						'modainteract'
					)
				)
			: null,
		state === 'LOADING'
			? createElement('div', {
					className: 'moda-recoveries__skeleton',
					'aria-hidden': true,
				})
			: null,
		state === 'ERROR' && onRetry
			? createElement(
					'button',
					{ type: 'button', className: 'button', onClick: onRetry },
					__('Refresh', 'modainteract')
				)
			: null,
		state === 'EMPTY' && onClear
			? createElement(
					'button',
					{
						type: 'button',
						className: 'button-link',
						onClick: onClear,
					},
					__('Clear filters', 'modainteract')
				)
			: null
	);
}
