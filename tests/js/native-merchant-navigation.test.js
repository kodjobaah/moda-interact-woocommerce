import { describe, expect, it, vi } from 'vitest';
import { SetupScreen } from '../../src/setup/setup-screen';
import { ConnectedWorkspace } from '../../src/page/connected-workspace';
import { mountNativeAdmin } from '../../src/native-admin/mount';
import {
	initialMerchantSurface,
	isNativeMerchantPage,
} from '../../src/native-admin/page-surface';
import { OverviewScreen } from '../../src/overview-screen';
import { RecoveriesScreen } from '../../src/recoveries/recoveries-screen';
import { ConnectedBillingScreen } from '../../src/billing/connected-billing-screen';
import { SupportScreen } from '../../src/support/support-screen';
import { RecoverySettingsScreen } from '../../src/recovery-settings/recovery-settings-screen';
import { ConnectedPromotionsScreen } from '../../src/promotions/connected-promotions-screen';
import { UsageHistoryScreen } from '../../src/usage-history/usage-history-screen';

const actions = {
	selectSurface: vi.fn(),
	refreshMerchant: vi.fn(),
	syncStoreContext: vi.fn(),
	refreshBilling: vi.fn(),
	loadPlans: vi.fn(),
	selectPlan: vi.fn(),
	cancelPlan: vi.fn(),
	setBillingView: vi.fn(),
	refreshCategory: vi.fn(),
	chooseCategory: vi.fn(),
	toggleMapping: vi.fn(),
	saveCategory: vi.fn(),
};

function renderedNodes(node) {
	if (Array.isArray(node)) {
		return node.flatMap(renderedNodes);
	}
	if (node == null || typeof node === 'boolean') {
		return [];
	}
	if (typeof node !== 'object') {
		return [node];
	}
	if (typeof node.type === 'function') {
		return renderedNodes(node.type(node.props));
	}
	return [node, ...renderedNodes(node.props?.children)];
}

describe('native merchant navigation', () => {
	it.each([
		['?page=moda-interact', 'OVERVIEW'],
		['?page=moda-interact-setup', 'SETUP'],
		['?page=moda-interact-recoveries', 'RECOVERIES'],
		['?page=moda-interact-billing', 'BILLING'],
		['?page=moda-interact-usage-history', 'USAGE'],
		['?page=moda-interact-promotions', 'PROMOTIONS'],
		['?page=moda-interact-support', 'SUPPORT'],
		['?page=moda-interact-recovery-settings', 'RECOVERY'],
	])(
		'resolves %s to %s without another navigation bar',
		(search, surface) => {
			expect(isNativeMerchantPage(search)).toBe(true);
			expect(initialMerchantSurface(search)).toBe(surface);
		}
	);

	it('guides disconnected merchants to connect and connected merchants to the established settings', () => {
		const props = {
			connectionState: {
				connection: { status: 'DISCONNECTED' },
				pendingAction: null,
			},
			readAccessState: { status: 'READY', grantStatus: 'CONNECTED' },
			featurePreferencesState: {
				status: 'READY',
				data: {
					features: [{ key: 'checkout_recovery', effective: false }],
				},
			},
			actions: {},
		};
		const disconnected = renderedNodes(SetupScreen(props));
		expect(disconnected).toContain('Connect Moda Interact');
		expect(
			disconnected.some((node) =>
				node.props?.href?.endsWith('#checkout-recovery')
			)
		).toBe(false);

		const connected = renderedNodes(
			SetupScreen({
				...props,
				connectionState: {
					...props.connectionState,
					connection: {
						status: 'CONNECTED',
						canonicalSiteUrl: 'https://store.example.test',
					},
				},
			})
		);
		expect(connected).toContain('Read access approved');
		expect(connected).toContain('Currently disabled');
		for (const section of [
			'whatsapp-consent',
			'checkout-recovery',
			'recovery-offer',
			'recovery-messages',
			'conversation-settings',
			'store-assistant-context',
		]) {
			expect(
				connected.some(
					(node) =>
						node.props?.href ===
						'admin.php?page=moda-interact-recovery-settings#' +
							section
				)
			).toBe(true);
		}
		expect(
			connected.some(
				(node) =>
					node.type === 'input' && node.props.type === 'checkbox'
			)
		).toBe(false);
	});

	it('keeps the legacy WooCommerce route and billing return behavior', () => {
		expect(isNativeMerchantPage('?page=wc-admin&path=/moda-interact')).toBe(
			false
		);
		expect(
			initialMerchantSurface('?page=wc-admin&path=/moda-interact')
		).toBe('OVERVIEW');
		expect(
			initialMerchantSurface('?page=wc-admin&moda_billing_return=1')
		).toBe('BILLING');
		expect(isNativeMerchantPage('?page=moda-interact-support')).toBe(true);
	});

	it.each([
		['OVERVIEW', OverviewScreen],
		['RECOVERIES', RecoveriesScreen],
		['BILLING', ConnectedBillingScreen],
		['USAGE', UsageHistoryScreen],
		['PROMOTIONS', ConnectedPromotionsScreen],
		['SUPPORT', SupportScreen],
		['RECOVERY', RecoverySettingsScreen],
	])(
		'renders only the %s screen when the native menu owns navigation',
		(surface, Screen) => {
			const workspace = ConnectedWorkspace({
				activeSurface: surface,
				merchantState: { status: 'IDLE' },
				billingState: { status: 'IDLE' },
				syncState: { status: 'IDLE' },
				categoryState: { status: 'IDLE' },
				actions,
				showSurfaceNavigation: false,
			});
			const [navigation, content] = workspace.props.children;
			expect(navigation).toBeNull();
			expect(content.type).toBe(Screen);
		}
	);

	it('mounts in the native root only, with no mount on unrelated screens', () => {
		const target = {};
		const render = vi.fn();
		const rootFactory = vi.fn(() => ({ render }));
		const doc = {
			getElementById: vi.fn((id) =>
				id === 'moda-interact-native-root' ? target : null
			),
		};
		expect(mountNativeAdmin(doc, rootFactory)).toBe(true);
		expect(rootFactory).toHaveBeenCalledWith(target);
		expect(render).toHaveBeenCalledOnce();
		expect(
			mountNativeAdmin({ getElementById: () => null }, rootFactory)
		).toBe(false);
		expect(rootFactory).toHaveBeenCalledTimes(1);
	});
});
