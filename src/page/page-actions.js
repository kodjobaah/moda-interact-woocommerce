// Map page events onto the existing domain controllers without transport in React.
export function createPageActions(sessionRef, setActiveSurface) {
	const controllers = () => sessionRef.current?.controllers;
	return {
		connect: () => controllers()?.connection.connect(),
		retryConnection: () => controllers()?.connection.refresh(),
		refreshReadAccess: () => controllers()?.readAccess.refresh(),
		startReadAccess: () => controllers()?.readAccess.start(),
		revokeReadAccess: () => controllers()?.readAccess.revoke(),
		refreshMerchant: () => controllers()?.merchant.refresh(),
		syncStoreContext: () => controllers()?.sync.sync(),
		refreshBilling: () => controllers()?.billing.refresh(),
		loadPlans: () => controllers()?.billing.loadPlans(),
		selectPlan: (plan) => controllers()?.billing.createOrSwitch(plan),
		cancelPlan: () => controllers()?.billing.cancel(),
		purchaseRecoveryCredits: (usageEventId) =>
			controllers()?.billing.purchaseRecoveryCredits(usageEventId),
		recoveryCreditCheckout: (purchaseId, action) =>
			controllers()?.billing.recoveryCreditCheckout(purchaseId, action),
		setBillingView: (view) => controllers()?.billing.setView(view),
		refreshCategory: () => controllers()?.category.refresh(),
		refreshRecoverySummary: () => controllers()?.recoverySummary.refresh(),
		refreshRecoveryPolicy: () => controllers()?.recoveryPolicy.refresh(),
		refreshAiResponseDelay: () => controllers()?.aiResponseDelay.refresh(),
		refreshFeaturePreferences: () =>
			controllers()?.featurePreferences.refresh(),
		refreshMerchantKnowledge: () =>
			controllers()?.merchantKnowledge.refresh(),
		refreshShopBrandSync: () => controllers()?.shopBrandSync.refresh(),
		syncShopBrand: () => controllers()?.shopBrandSync.sync(),
		merchantKnowledgeAction: (action, payload) =>
			controllers()?.merchantKnowledge.perform(action, payload),
		toggleFeaturePreference: (id, enabled) =>
			controllers()?.featurePreferences.save(id, enabled),
		saveRecoveryPolicy: (draft) =>
			controllers()?.recoveryPolicy.save(draft),
		saveAiResponseDelay: (draft) =>
			controllers()?.aiResponseDelay.save(draft),
		chooseCategory: (categoryId) =>
			controllers()?.category.chooseCategory(categoryId),
		toggleMapping: (mappingId) =>
			controllers()?.category.toggleMapping(mappingId),
		saveCategory: () => controllers()?.category.save(),
		selectSurface: (surface) => {
			setActiveSurface(surface);
			controllers()?.billing.setActive(surface === 'BILLING');
			controllers()?.recoverySummary.setActive(surface === 'RECOVERY');
			controllers()?.recoveryPolicy.setActive(surface === 'RECOVERY');
			controllers()?.aiResponseDelay.setActive(surface === 'RECOVERY');
			controllers()?.featurePreferences.setActive(surface === 'RECOVERY');
			controllers()?.merchantKnowledge.setActive(surface === 'RECOVERY');
			controllers()?.shopBrandSync.setActive(surface === 'RECOVERY');
			if (surface === 'RECOVERY') {
				controllers()?.category.refresh();
			}
		},
	};
}
