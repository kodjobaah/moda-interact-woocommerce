import { createElement } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { useSupport } from './use-support';
import { SupportThread } from './support-thread';
import { SupportComposer } from './support-composer';

/** Connected merchant Support, using the privileged WordPress REST facade. */
export function SupportScreen() {
	const support = useSupport();
	const conversation = support.state.view === 'conversation';
	const supportLabel = __('Support', 'moda-interact');
	return createElement(
		'div',
		{
			className: 'moda-support',
			'aria-labelledby': 'moda-support-heading',
		},
		createElement(
			'header',
			{ className: 'moda-support__header' },
			createElement('h1', { id: 'moda-support-heading' }, supportLabel),
			createElement(
				'p',
				null,
				__(
					'Contact Moda support and review your messages.',
					'moda-interact'
				)
			)
		),
		createElement(
			'nav',
			{ className: 'moda-support__actions', 'aria-label': supportLabel },
			createElement(
				'button',
				{
					type: 'button',
					className: conversation
						? 'button button-primary'
						: 'button',
					'aria-pressed': conversation,
					onClick: () => support.view('conversation'),
				},
				__('Support thread', 'moda-interact')
			),
			createElement(
				'button',
				{
					type: 'button',
					className: conversation
						? 'button'
						: 'button button-primary',
					'aria-pressed': !conversation,
					onClick: () => support.view('updates'),
				},
				__('System updates', 'moda-interact')
			)
		),
		createElement(
			'div',
			{ hidden: !conversation },
			createElement(SupportComposer, {
				sendStatus: support.state.sendStatus,
				canSend:
					conversation &&
					support.capabilities.send &&
					!support.state.sendBlocked &&
					support.state.status === 'READY',
				readStatus: support.state.status,
				onSend: support.send,
			})
		),
		createElement(SupportThread, {
			state: support.state,
			canRead: support.capabilities.read,
			onRefresh: support.refresh,
			onPage: support.page,
			onTranslate: support.translate,
			onView: support.view,
			onArchive: support.capabilities.archive
				? support.archive
				: undefined,
		})
	);
}
