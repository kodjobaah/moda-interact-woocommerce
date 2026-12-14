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
		return __('Checking…', 'moda-interact');
	}
	const recovery = state?.data?.features?.find(
		(feature) => feature.key === 'checkout_recovery'
	);
	if (!recovery || !['READY', 'SAVED'].includes(state.status)) {
		return __('Unavailable', 'moda-interact');
	}
	return recovery.effective
		? __('Currently enabled', 'moda-interact')
		: __('Currently disabled', 'moda-interact');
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
			createElement('h1', null, __('Setup', 'moda-interact')),
			createElement(
				'p',
				null,
				__(
					'Connect your store, configure WhatsApp recovery, and verify a test checkout.',
					'moda-interact'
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
								'moda-interact'
							),
							href: RECOVERY_SETTINGS_URL + '#whatsapp-consent',
						},
						createElement(WhatsAppConsentDescription)
					),
					createElement(
						SetupCard,
						{
							title: __('Checkout Recovery', 'moda-interact'),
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
							title: __('Recovery offer', 'moda-interact'),
							href: RECOVERY_SETTINGS_URL + '#recovery-offer',
						},
						createElement(
							'ul',
							null,
							createElement(
								'li',
								null,
								__('Do not offer a discount', 'moda-interact')
							),
							createElement(
								'li',
								null,
								__('Specific discount', 'moda-interact')
							),
							createElement(
								'li',
								null,
								__(
									'AI-selected applicable discount',
									'moda-interact'
								)
							)
						)
					),
					createElement(
						SetupCard,
						{
							title: __('Recovery messages', 'moda-interact'),
							href: RECOVERY_SETTINGS_URL + '#recovery-messages',
						},
						createElement(
							'ul',
							null,
							createElement(
								'li',
								null,
								__('Recovery start', 'moda-interact')
							),
							createElement(
								'li',
								null,
								__('No-response follow-up', 'moda-interact')
							),
							createElement(
								'li',
								null,
								__('Initial recovery notice', 'moda-interact')
							)
						)
					),
					createElement(
						SetupCard,
						{
							title: __(
								'Store & assistant context',
								'moda-interact'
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
								__('Conversation features', 'moda-interact')
							)
						)
					),
					createElement(
						SetupCard,
						{
							title: __(
								'Test checkout recovery',
								'moda-interact'
							),
						},
						createElement(
							'p',
							null,
							__(
								'Use a test checkout, opt in to WhatsApp, and leave it unfinished. Confirm the recovery appears and reply to the message to test the conversation.',
								'moda-interact'
							)
						),
						createElement(
							'a',
							{
								className: 'button',
								href: 'admin.php?page=moda-interact-recoveries',
							},
							__('Recoveries', 'moda-interact')
						)
					)
				)
			: null
	);
}
