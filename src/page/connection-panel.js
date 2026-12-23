import { createElement } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

function ConnectionPanel({ state, onConnect, onRetry }) {
	const { connection, pendingAction, actionError } = state;
	const pending = pendingAction !== null;
	let content;

	switch (connection.status) {
		case 'LOADING':
			content = createElement(
				'p',
				{
					className: 'moda-interact-message',
					role: 'status',
					'aria-live': 'polite',
				},
				__('Checking the connection to Moda Interact…', 'modainteract')
			);
			break;
		case 'DISCONNECTED':
			content = createElement(
				'div',
				{ className: 'moda-interact-state' },
				createElement(
					'p',
					null,
					__(
						'This store is not connected to Moda Interact.',
						'modainteract'
					)
				),
				createElement(
					'button',
					{
						type: 'button',
						className: 'button button-primary',
						disabled: pending,
						onClick: onConnect,
					},
					pendingAction === 'connect'
						? __('Connecting…', 'modainteract')
						: __('Connect Moda Interact', 'modainteract')
				)
			);
			break;
		case 'RECONNECT_REQUIRED':
			content = createElement(
				'div',
				{ className: 'moda-interact-state' },
				createElement(
					'p',
					null,
					__(
						'The local connection needs to be re-established. Your Moda account and store data have not been removed.',
						'modainteract'
					)
				),
				createElement(
					'button',
					{
						type: 'button',
						className: 'button button-primary',
						disabled: pending,
						onClick: onConnect,
					},
					pendingAction === 'connect'
						? __('Reconnecting…', 'modainteract')
						: __('Reconnect Moda Interact', 'modainteract')
				)
			);
			break;
		case 'CONNECTED':
			content = createElement(
				'dl',
				{ className: 'moda-interact-details' },
				createElement('dt', null, __('Connection', 'modainteract')),
				createElement('dd', null, __('Connected', 'modainteract')),
				createElement(
					'dt',
					null,
					__('WordPress site', 'modainteract')
				),
				createElement('dd', null, connection.canonicalSiteUrl)
			);
			break;
		case 'REMOTE_UNAVAILABLE':
			content = createElement(
				'div',
				{ className: 'moda-interact-state' },
				createElement(
					'p',
					null,
					__(
						'Moda Interact cannot be reached right now. The local connection has not been removed.',
						'modainteract'
					)
				),
				createElement(
					'button',
					{
						type: 'button',
						className: 'button',
						disabled: pending,
						onClick: onRetry,
					},
					pendingAction === 'refresh'
						? __('Checking…', 'modainteract')
						: __('Retry', 'modainteract')
				)
			);
			break;
		case 'SITE_URL_CHANGED':
			content = createElement(
				'p',
				{ className: 'moda-interact-message', role: 'alert' },
				__(
					'This WordPress site address differs from the address used for the Moda Interact connection. Contact support before changing the connection.',
					'modainteract'
				)
			);
			break;
		case 'API_NOT_CONFIGURED':
			content = createElement(
				'p',
				{ className: 'moda-interact-message', role: 'alert' },
				__(
					'Moda Interact service connectivity is not configured for this plugin installation. Contact your site administrator.',
					'modainteract'
				)
			);
			break;
		case 'LOCAL_STATE_INVALID':
			content = createElement(
				'p',
				{ className: 'moda-interact-message', role: 'alert' },
				__(
					'The saved local connection could not be verified. Contact support for help restoring the connection.',
					'modainteract'
				)
			);
			break;
		case 'LOAD_FAILED':
			content = createElement(
				'div',
				{ className: 'moda-interact-state' },
				createElement(
					'p',
					{ className: 'moda-interact-message', role: 'alert' },
					__(
						'The connection status could not be checked. Try again.',
						'modainteract'
					)
				),
				createElement(
					'button',
					{
						type: 'button',
						className: 'button',
						disabled: pending,
						onClick: onRetry,
					},
					pendingAction === 'refresh'
						? __('Checking…', 'modainteract')
						: __('Retry', 'modainteract')
				)
			);
			break;
		default:
			content = createElement(
				'p',
				{ className: 'moda-interact-message', role: 'alert' },
				__(
					'The connection status is unavailable. Contact support for help.',
					'modainteract'
				)
			);
	}

	return createElement(
		'section',
		{
			className: 'moda-interact-connection',
			'aria-labelledby': 'moda-interact-connection-heading',
			'aria-busy': pending,
		},
		createElement(
			'div',
			{ className: 'moda-interact-connection__heading' },
			createElement(
				'h2',
				{ id: 'moda-interact-connection-heading' },
				__('Connection', 'modainteract')
			),
			connection.status === 'CONNECTED'
				? createElement(
						'span',
						{ className: 'moda-interact-status' },
						__('Connected', 'modainteract')
					)
				: null
		),
		actionError
			? createElement(
					'p',
					{
						className:
							'moda-interact-message moda-interact-message--error',
						role: 'alert',
					},
					__(
						'The connection could not be completed. Check your connection and try again.',
						'modainteract'
					)
				)
			: null,
		content
	);
}

export { ConnectionPanel };
