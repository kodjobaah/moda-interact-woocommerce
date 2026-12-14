import { createElement } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { ReadAccessPanel } from './read-access/read-access-panel';
import { ConnectedWorkspace } from './page/connected-workspace';
import { ConnectionPanel } from './page/connection-panel';
import { useModaPageState } from './page/use-moda-page-state';
import { isNativeMerchantPage, SETUP_URL } from './native-admin/page-surface';
import { SetupScreen } from './setup/setup-screen';

/** Top-level composition only; each feature owns its controller and presentation. */
function ModaInteractPage() {
	const page = useModaPageState();
	if (page.activeSurface === 'SETUP') {
		return createElement(
			'main',
			{
				className:
					'moda-interact-page moda-interact-page--recovery-settings',
			},
			createElement(SetupScreen, {
				connectionState: page.connectionState,
				readAccessState: page.readAccessState,
				featurePreferencesState: page.featurePreferencesState,
				actions: page.actions,
			})
		);
	}
	const connectedRecoveries =
		page.activeSurface === 'RECOVERIES' &&
		page.connectionState.connection.status === 'CONNECTED';
	const connectedRecoverySettings =
		page.activeSurface === 'RECOVERY' &&
		page.connectionState.connection.status === 'CONNECTED';
	const connectedPromotions =
		page.activeSurface === 'PROMOTIONS' &&
		page.connectionState.connection.status === 'CONNECTED';
	const connectedUsage =
		page.activeSurface === 'USAGE' &&
		page.connectionState.connection.status === 'CONNECTED';
	const connectedSupport =
		page.activeSurface === 'SUPPORT' &&
		page.connectionState.connection.status === 'CONNECTED';
	const connectedBilling =
		page.activeSurface === 'BILLING' &&
		page.connectionState.connection.status === 'CONNECTED';

	let pageClassName = 'moda-interact-page';
	if (connectedUsage) {
		pageClassName += ' moda-interact-page--usage';
	} else if (connectedSupport) {
		pageClassName += ' moda-interact-page--support';
	} else if (connectedBilling) {
		pageClassName += ' moda-interact-page--billing';
	} else if (connectedRecoverySettings) {
		pageClassName += ' moda-interact-page--recovery-settings';
	} else if (connectedPromotions) {
		pageClassName += ' moda-interact-page--promotions';
	} else if (connectedRecoveries) {
		pageClassName += ' moda-interact-page--recoveries';
	}

	return createElement(
		'main',
		{ className: pageClassName },
		connectedBilling ||
			connectedRecoveries ||
			connectedRecoverySettings ||
			connectedPromotions ||
			connectedSupport ||
			connectedUsage
			? null
			: createElement(
					'header',
					{ className: 'moda-interact-page__header' },
					createElement(
						'p',
						{ className: 'moda-interact-page__eyebrow' },
						__('WooCommerce', 'moda-interact')
					),
					createElement(
						'h1',
						null,
						__('Moda Interact', 'moda-interact')
					)
				),
		createElement(
			'div',
			{ className: 'moda-interact-page__content' },
			page.activeSurface === 'OVERVIEW' ||
				(page.activeSurface === 'RECOVERY' &&
					!connectedRecoverySettings)
				? createElement(
						'a',
						{
							className: 'button moda-interact-setup-link',
							href: SETUP_URL,
						},
						__('Setup', 'moda-interact')
					)
				: null,
			connectedBilling ||
				connectedRecoveries ||
				connectedRecoverySettings ||
				connectedPromotions ||
				connectedSupport ||
				connectedUsage
				? null
				: createElement(ConnectionPanel, {
						state: page.connectionState,
						onConnect: page.actions.connect,
						onRetry: page.actions.retryConnection,
					}),
			page.connectionState.connection.status === 'CONNECTED'
				? createElement(ConnectedWorkspace, {
						activeSurface: page.activeSurface,
						connectionIdentity: `${page.connectionState.connection.installationId ?? ''}:${page.connectionState.connection.credentialVersion ?? ''}`,
						merchantState: page.merchantState,
						billingState: page.billingState,
						syncState: page.syncState,
						categoryState: page.categoryState,
						recoverySummaryState: page.recoverySummaryState,
						recoveryPolicyState: page.recoveryPolicyState,
						aiResponseDelayState: page.aiResponseDelayState,
						featurePreferencesState: page.featurePreferencesState,
						knowledgeState: page.knowledgeState,
						shopBrandSyncState: page.shopBrandSyncState,
						actions: page.actions,
						showSurfaceNavigation: !isNativeMerchantPage(
							globalThis.location?.search ?? ''
						),
					})
				: null,
			page.connectionState.connection.status === 'CONNECTED' &&
				page.activeSurface === 'OVERVIEW'
				? createElement(ReadAccessPanel, {
						state: page.readAccessState,
						onStart: page.actions.startReadAccess,
						onRefresh: page.actions.refreshReadAccess,
						onRevoke: page.actions.revokeReadAccess,
					})
				: null
		)
	);
}

export { ConnectionPanel } from './page/connection-panel';
export default ModaInteractPage;
