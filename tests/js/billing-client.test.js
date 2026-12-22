import { describe, expect, it, vi } from 'vitest';
import {
	BILLING_PATH,
	BILLING_PLANS_PATH,
	BILLING_TOP_UP_PURCHASE_PATH,
	createBillingClient,
	isWooConfirmationUrl,
	parseBillingPlans,
	parseBillingPresentation,
} from '../../src/billing-client';

function billing() {
	return {
		schemaVersion: 1,
		experienceState: 'ACTIVE',
		surfaces: {
			usageHistoryAllowed: true,
			purchaseHistoryAllowed: true,
			managePlansAllowed: true,
			cancelSubscriptionAllowed: false,
		},
		currentPlan: {
			merchantPricingPlanId: 'free_1',
			displayName: 'Free',
			planKind: 'FREE',
			recurringAmountMinor: 0,
			currency: 'USD',
			billingPeriod: 'EVERY_30_DAYS',
			currentPeriodEnd: null,
			cancelAtPeriodEnd: false,
			cancellationEffectiveAt: null,
		},
		pendingPlan: null,
		pendingCancellation: null,
		capacity: {
			paidIncluded: null,
			freeLifetime: {
				granted: 3,
				committed: 0,
				reserved: 0,
				remaining: 3,
			},
			promotional: {
				granted: 0,
				committed: 0,
				reserved: 0,
				remaining: 0,
			},
			purchased: {
				granted: 0,
				committed: 0,
				reserved: 0,
				refunding: 0,
				available: 0,
			},
		},
		topUps: {
			configured: false,
			purchaseEligible: false,
			offers: [],
			latestPurchase: null,
			unresolvedPurchases: [],
		},
	};
}

function planCatalogue() {
	return {
		schemaVersion: 1,
		resolvedLocale: 'en-GB',
		plans: [
			{
				merchantPricingPlanId: 'paid_1',
				displayName: 'Growth',
				planKind: 'PAID_METERED',
				cataloguePosition: 1,
				featured: true,
				localizedDescription: 'For growing shops.',
				includedRecoveryCredits: 100,
				allowancePeriod: 'EVERY_30_DAYS',
				billingPeriod: 'EVERY_30_DAYS',
				recurringAmountMinor: 1200,
				currency: 'USD',
				highlights: [],
			},
		],
	};
}

describe('billing local REST client', () => {
	it('accepts exact versioned presentation and plan catalogue contracts only', () => {
		expect(parseBillingPresentation(billing()).currentPlan.planKind).toBe(
			'FREE'
		);
		expect(parseBillingPlans(planCatalogue()).plans).toHaveLength(1);
		expect(() =>
			parseBillingPresentation({
				...billing(),
				providerContractId: 'leak',
			})
		).toThrow('remote_response_invalid');
		expect(() =>
			parseBillingPlans({ ...planCatalogue(), schemaVersion: 2 })
		).toThrow('remote_response_invalid');
	});

	it('allows only HTTPS confirmation URLs on exact Woo hosts', () => {
		expect(
			isWooConfirmationUrl('https://woocommerce.com/confirm/123')
		).toBe(true);
		expect(
			isWooConfirmationUrl('https://sandbox.woocommerce.com/confirm/123')
		).toBe(true);
		for (const url of [
			'http://woocommerce.com/confirm/123',
			'https://shop.woocommerce.com/confirm/123',
			'https://woocommerce.com.attacker.test/confirm/123',
			'https://user@woocommerce.com/confirm/123',
			'https://woocommerce.com/confirm/123#fragment',
		]) {
			expect(isWooConfirmationUrl(url)).toBe(false);
		}
	});

	it('uses only local REST paths and sends the exact browser command fields', async () => {
		const request = vi
			.fn()
			.mockResolvedValueOnce(billing())
			.mockResolvedValueOnce(planCatalogue())
			.mockResolvedValueOnce({
				schemaVersion: 1,
				operationId: 'operation_1',
				state: 'AWAITING_CONFIRMATION',
				confirmationUrl: 'https://woocommerce.com/confirm/1',
			});
		const client = createBillingClient(request);
		await client.getBilling();
		await client.getPlans();
		await client.createSubscription(
			'opaque_plan',
			'550e8400-e29b-41d4-a716-446655440000'
		);
		expect(request.mock.calls.map(([options]) => options.path)).toEqual([
			BILLING_PATH,
			BILLING_PLANS_PATH,
			`${BILLING_PATH}/subscription`,
		]);
		expect(request.mock.calls[2][0]).toMatchObject({
			method: 'POST',
			data: {
				merchantPricingPlanId: 'opaque_plan',
				actionId: '550e8400-e29b-41d4-a716-446655440000',
			},
		});
	});

	it('opens a configured provider checkout for plans and credit packs', async () => {
		const checkout = {
			schemaVersion: 1,
			operationId: 'operation_1',
			state: 'AWAITING_CONFIRMATION',
			confirmationUrl: 'https://wiremock.example.com/checkout/1',
			confirmationOrigin: 'https://wiremock.example.com',
		};
		const actionId = '550e8400-e29b-41d4-a716-446655440000';
		const purchase = { ...checkout, purchaseId: 'purchase_1' };
		const request = vi
			.fn()
			.mockResolvedValueOnce(checkout)
			.mockResolvedValueOnce(purchase)
			.mockResolvedValueOnce({
				...checkout,
				confirmationUrl: 'https://other.example.com/checkout/1',
			});
		const client = createBillingClient(request);
		await expect(
			client.createSubscription('plan', actionId)
		).resolves.toEqual(checkout);
		await expect(
			client.purchaseRecoveryCredits('usage_bronze', actionId)
		).resolves.toEqual(purchase);
		await expect(
			client.switchSubscription('plan', actionId)
		).rejects.toThrow('remote_response_invalid');
	});

	it('sends one opaque top-up offer and accepts only a safe exact purchase response', async () => {
		const purchase = {
			schemaVersion: 1,
			purchaseId: 'purchase_1',
			operationId: 'operation_1',
			state: 'AWAITING_CONFIRMATION',
			confirmationUrl: 'https://woocommerce.com/confirm/1',
		};
		const request = vi.fn().mockResolvedValue(purchase);
		const client = createBillingClient(request);
		expect(
			await client.purchaseRecoveryCredits(
				'usage_bronze',
				'550e8400-e29b-41d4-a716-446655440000'
			)
		).toEqual(purchase);
		expect(request).toHaveBeenCalledWith({
			path: BILLING_TOP_UP_PURCHASE_PATH,
			method: 'POST',
			data: {
				merchantPricingUsageEventId: 'usage_bronze',
				actionId: '550e8400-e29b-41d4-a716-446655440000',
			},
		});

		for (const invalid of [
			{ ...purchase, purchaseId: ' ' },
			{ ...purchase, operationId: '' },
			{ ...purchase, state: 'CONFIRMED' },
			{
				...purchase,
				confirmationUrl: 'https://woocommerce.com.attacker.test/',
			},
			{ ...purchase, providerContractId: 'must_not_escape' },
		]) {
			await expect(
				createBillingClient(
					vi.fn().mockResolvedValue(invalid)
				).purchaseRecoveryCredits(
					'usage_bronze',
					'550e8400-e29b-41d4-a716-446655440000'
				)
			).rejects.toThrow('remote_response_invalid');
		}
	});

	it('accepts the complete Stripe Checkout URL and confirmed purchase replays', async () => {
		const purchase = {
			schemaVersion: 1,
			purchaseId: 'purchase_1',
			operationId: 'operation_1',
			confirmationOrigin: 'https://checkout.stripe.com',
			confirmationUrl:
				'https://checkout.stripe.com/c/pay/cs_test_fixture#encoded',
		};
		const client = createBillingClient(
			vi
				.fn()
				.mockResolvedValueOnce({
					...purchase,
					state: 'AWAITING_CONFIRMATION',
				})
				.mockResolvedValueOnce({ ...purchase, state: 'CONFIRMED' })
				.mockResolvedValueOnce({
					...purchase,
					state: 'AWAITING_CONFIRMATION',
					confirmationUrl:
						'https://checkout.stripe.com.attacker.test/#encoded',
				})
		);
		const id = '550e8400-e29b-41d4-a716-446655440000';
		await expect(
			client.purchaseRecoveryCredits('usage_bronze', id)
		).resolves.toEqual({ ...purchase, state: 'AWAITING_CONFIRMATION' });
		await expect(
			client.purchaseRecoveryCredits('usage_bronze', id)
		).resolves.toEqual({ ...purchase, state: 'CONFIRMED' });
		await expect(
			client.purchaseRecoveryCredits('usage_bronze', id)
		).rejects.toThrow('remote_response_invalid');
	});

	it('reduces unknown server errors to a bounded local category', async () => {
		const client = createBillingClient(
			vi
				.fn()
				.mockRejectedValue({ error: 'provider_secret_and_raw_payload' })
		);
		await expect(client.getBilling()).rejects.toThrow('remote_unavailable');
	});
});
