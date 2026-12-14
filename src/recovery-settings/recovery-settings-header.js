import { createElement } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { SETUP_URL } from '../native-admin/page-surface';
import { RecoveryEffectiveSummary } from './recovery-effective-summary';

// Shopify-style hero with an independently loaded read-only summary.
export function RecoverySettingsHeader({ summaryState, onRefreshSummary }) {
	return createElement(
		'header',
		{ className: 'moda-interact-recovery__hero' },
		createElement(
			'div',
			{ className: 'moda-interact-recovery__hero-copy' },
			createElement(
				'h2',
				{ id: 'moda-interact-recovery-heading' },
				__('Recovery Settings', 'moda-interact')
			),
			createElement(
				'a',
				{
					className: 'button moda-interact-setup-link',
					href: SETUP_URL,
				},
				__('Setup', 'moda-interact')
			)
		),
		createElement(RecoveryEffectiveSummary, {
			state: summaryState,
			onRetry: onRefreshSummary,
		})
	);
}
