import { createElement } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { RecoverySettingsHeader } from './recovery-settings-header';
import { RecoveryBehaviourPanel } from './recovery-behaviour-panel';
import { WhatsAppConsentGuidance } from './whatsapp-consent-guidance';
import { FeaturePreferencesPanel } from './feature-preferences-panel';
import { StoreAssistantContext } from './store-assistant-context';
import { StoreProfileAccordion } from './store-profile-accordion';
import { MerchantKnowledgePanel } from './merchant-knowledge/knowledge-panel';
import { AiResponseDelayPanel } from './ai-response-delay-panel';
import { StoreBrandPanel } from './store-brand-panel';

function scrollToSettingsSection(screen) {
	const section = globalThis.location?.hash?.slice(1);
	if (screen && section) {
		const target = screen.ownerDocument.getElementById(section);
		if (target && screen.contains(target)) {
			target.scrollIntoView?.();
		}
	}
}

/**
 * Compose Recovery Settings without owning category or knowledge form state.
 *
 * @param {Object} props Component state and callbacks.
 */
export function RecoverySettingsScreen(props) {
	const {
		state,
		onRefresh,
		onChoose,
		onToggleMapping,
		onSave,
		summaryState,
		onRefreshSummary,
		policyState,
		onRefreshPolicy,
		onSavePolicy,
		aiResponseDelayState,
		onRefreshAiResponseDelay,
		onSaveAiResponseDelay,
		featurePreferencesState,
		onRefreshFeatures,
		onToggleFeature,
		knowledgeState,
		onRefreshKnowledge,
		onKnowledgeAction,
		shopBrandSyncState,
		onRefreshShopBrandSync,
		onSyncShopBrand,
	} = props;
	return createElement(
		'section',
		{
			className: 'moda-interact-recovery',
			ref: scrollToSettingsSection,
			'aria-labelledby': 'moda-interact-recovery-heading',
			'aria-busy': ['LOADING', 'SAVING', 'VERIFYING'].includes(
				state.status
			),
		},
		createElement(RecoverySettingsHeader, {
			summaryState,
			onRefreshSummary,
		}),
		createElement(
			'section',
			{
				className: 'moda-interact-recovery__group',
				'aria-labelledby': 'recovery-activation-heading',
			},
			createElement(
				'h2',
				{ id: 'recovery-activation-heading' },
				__('Activation', 'moda-interact')
			),
			createElement(WhatsAppConsentGuidance, {
				featurePreferencesState,
				onToggleFeature,
				onRefreshFeatures,
			})
		),
		createElement(
			'section',
			{
				id: 'recovery-messages',
				className: 'moda-interact-recovery__group',
				'aria-labelledby': 'recovery-messages-heading',
			},
			createElement(
				'h2',
				{ id: 'recovery-messages-heading' },
				__('Recovery messages', 'moda-interact')
			),
			createElement(RecoveryBehaviourPanel, {
				policyState,
				onRefreshPolicy,
				onSavePolicy,
			})
		),
		createElement(
			'div',
			{
				id: 'conversation-settings',
				className: 'moda-interact-recovery__group',
			},
			createElement(FeaturePreferencesPanel, {
				state: featurePreferencesState,
				onRefresh: onRefreshFeatures,
				onToggle: onToggleFeature,
			}),
			createElement(AiResponseDelayPanel, {
				state: aiResponseDelayState,
				onRefresh: onRefreshAiResponseDelay,
				onSave: onSaveAiResponseDelay,
			})
		),
		createElement(StoreBrandPanel, {
			state: shopBrandSyncState,
			onRefresh: onRefreshShopBrandSync,
			onSync: onSyncShopBrand,
		}),
		createElement(StoreAssistantContext, {
			storeProfile: createElement(StoreProfileAccordion, {
				state,
				onRefresh,
				onChoose,
				onToggleMapping,
				onSave,
			}),
			merchantKnowledge: createElement(MerchantKnowledgePanel, {
				state: knowledgeState,
				onRefresh: onRefreshKnowledge,
				onAction: onKnowledgeAction,
				featurePreference: createElement(FeaturePreferencesPanel, {
					state: featurePreferencesState,
					featureKey: 'merchant_knowledge',
					onRefresh: onRefreshFeatures,
					onToggle: async (featureId, enabled) => {
						const saved = await onToggleFeature?.(
							featureId,
							enabled
						);
						if (saved?.status === 'SAVED') {
							await onRefreshKnowledge?.();
						}
					},
				}),
			}),
		})
	);
}
