import { createElement } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { RECOVERY_SETTINGS_URL } from '../native-admin/page-surface';
import { ConnectionPanel } from '../page/connection-panel';
import { ReadAccessPanel } from '../read-access/read-access-panel';
import { WhatsAppConsentDescription } from '../recovery-settings/whatsapp-consent-guidance';

function SetupCard({ title, href, children }) {
	return createElement(
		'section',
		{
			className:
				'moda-interact-recovery__panel moda-interact-recovery__body',
		},
		createElement(
			'h2',
			null,
			href ? createElement('a', { href }, title) : title
		),
		children
	);
}

function activationStatus(state) {
	if (state?.status === 'IDLE' || state?.status === 'LOADING') {
		return __('Checking…', 'modainteract');
	}
	const recovery = state?.data?.features?.find(
		(feature) => feature.key === 'checkout_recovery'
	);
	if (!recovery || !['READY', 'SAVED'].includes(state.status)) {
		return __('Unavailable', 'modainteract');
	}
	return recovery.effective
		? __('Currently enabled', 'modainteract')
		: __('Currently disabled', 'modainteract');
}

export function SetupScreen({
	connectionState,
	readAccessState,
	featurePreferencesState,
	actions,
}) {
	const connected = connectionState.connection.status === 'CONNECTED';
	return createElement(
		'div',
		{ className: 'moda-interact-recovery moda-interact-setup' },
		createElement(
			'header',
			{
				className:
					'moda-interact-recovery__hero moda-interact-setup__hero',
			},
			createElement('h1', null, __('Setup', 'modainteract')),
			createElement(
				'p',
				null,
				__(
					'Connect your store, configure WhatsApp recovery, and verify a test checkout.',
					'modainteract'
				)
			)
		),
		createElement(
			'div',
			{
				className: connected
					? 'moda-interact-recovery__activation-grid'
					: undefined,
			},
			createElement(ConnectionPanel, {
				state: connectionState,
				onConnect: actions.connect,
				onRetry: actions.retryConnection,
			}),
			connected
				? createElement(ReadAccessPanel, {
						state: readAccessState,
						onStart: actions.startReadAccess,
						onRefresh: actions.refreshReadAccess,
						onRevoke: actions.revokeReadAccess,
					})
				: null
		),
		connected
			? createElement(
					'div',
					{ className: 'moda-interact-recovery__activation-grid' },
					createElement(
						SetupCard,
						{
							title: __(
								'WhatsApp checkout-recovery permission',
								'modainteract'
							),
							href: RECOVERY_SETTINGS_URL + '#whatsapp-consent',
						},
						createElement(WhatsAppConsentDescription)
					),
					createElement(
						SetupCard,
						{
							title: __('Checkout Recovery', 'modainteract'),
							href: RECOVERY_SETTINGS_URL + '#checkout-recovery',
						},
						createElement(
							'p',
							{ role: 'status' },
							activationStatus(featurePreferencesState)
						)
					),
					createElement(
						SetupCard,
						{
							title: __('Recovery offer', 'modainteract'),
							href: RECOVERY_SETTINGS_URL + '#recovery-offer',
						},
						createElement(
							'ul',
							null,
							createElement(
								'li',
								null,
								__('Do not offer a discount', 'modainteract')
							),
							createElement(
								'li',
								null,
								__('Specific discount', 'modainteract')
							),
							createElement(
								'li',
								null,
								__(
									'AI-selected applicable discount',
									'modainteract'
								)
							)
						)
					),
					createElement(
						SetupCard,
						{
							title: __('Recovery messages', 'modainteract'),
							href: RECOVERY_SETTINGS_URL + '#recovery-messages',
						},
						createElement(
							'ul',
							null,
							createElement(
								'li',
								null,
								__('Recovery start', 'modainteract')
							),
							createElement(
								'li',
								null,
								__('No-response follow-up', 'modainteract')
							),
							createElement(
								'li',
								null,
								__('Initial recovery notice', 'modainteract')
							)
						)
					),
					createElement(
						SetupCard,
						{
							title: __(
								'Store & assistant context',
								'modainteract'
							),
							href:
								RECOVERY_SETTINGS_URL +
								'#store-assistant-context',
						},
						createElement(
							'p',
							null,
							createElement(
								'a',
								{
									href:
										RECOVERY_SETTINGS_URL +
										'#conversation-settings',
								},
								__('Conversation features', 'modainteract')
							)
						)
					),
					createElement(
						SetupCard,
						{
							title: __(
								'Test checkout recovery',
								'modainteract'
							),
						},
						createElement(
							'p',
							null,
							__(
								'Use a test checkout, opt in to WhatsApp, and leave it unfinished. Confirm the recovery appears and reply to the message to test the conversation.',
								'modainteract'
							)
						),
						createElement(
							'a',
							{
								className: 'button',
								href: 'admin.php?page=moda-interact-recoveries',
							},
							__('Recoveries', 'modainteract')
						)
					)
				)
			: null
	);
}
