import { isBillingReturn } from '../billing-controller';

export const SETUP_URL = 'admin.php?page=moda-interact-setup';
export const RECOVERY_SETTINGS_URL =
	'admin.php?page=moda-interact-recovery-settings';

const nativeSurfaces = {
	'moda-interact-setup': 'SETUP',
	'moda-interact': 'OVERVIEW',
	'moda-interact-recoveries': 'RECOVERIES',
	'moda-interact-billing': 'BILLING',
	'moda-interact-usage-history': 'USAGE',
	'moda-interact-promotions': 'PROMOTIONS',
	'moda-interact-support': 'SUPPORT',
	'moda-interact-recovery-settings': 'RECOVERY',
};

export function isNativeMerchantPage(search = '') {
	return Object.hasOwn(
		nativeSurfaces,
		new URLSearchParams(search).get('page')
	);
}

/**
 * Native menu destinations take precedence over legacy WooCommerce return URLs.
 *
 * @param {string} search Current location search string.
 */
export function initialMerchantSurface(search = '') {
	const slug = new URLSearchParams(search).get('page');
	if (Object.hasOwn(nativeSurfaces, slug)) {
		return nativeSurfaces[slug];
	}
	return isBillingReturn(search) ? 'BILLING' : 'OVERVIEW';
}
