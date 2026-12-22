import { describe, it, expect, vi } from 'vitest';
import { createElement } from '@wordpress/element';
import { createRequire } from 'node:module';
import { ConversationMessage } from '../../src/recoveries/detail/conversation/conversation-message';
import delivery from '../fixtures/recovery-delivery.json';
import { createRecoveryDetailClient } from '../../src/recoveries/detail/api/recovery-detail-client';
import { parseRecoveryDetailResponse } from '../../src/recoveries/detail/api/recovery-detail-contract';
import { RecoveryDetailController } from '../../src/recoveries/detail/recovery-detail-controller';
import { recoveryConversationHref } from '../../src/recoveries/detail/detail-navigation';
import { ConversationPanel } from '../../src/recoveries/detail/conversation/conversation-panel';
import { CheckoutCycleCard } from '../../src/recoveries/cycles/checkout-cycle-card';
import { RecoveryRow } from '../../src/recoveries/list/recovery-row';
import {
	detailSummaryDisplay,
	detailMessagesDisplay,
	detailRelatedDisplay,
} from '../../src/recoveries/detail/recovery-detail-presentation';

const wordpressRequire = createRequire(
	createRequire(import.meta.url).resolve('@wordpress/element')
);
const { renderToStaticMarkup } = wordpressRequire('react-dom/server');

const summary = {
	schemaVersion: 1,
	id: 'rec_1',
	status: 'COMPLETED',
	timeZone: 'Europe/London',
	value: { amount: '89.99', currency: 'GBP', incomplete: false },
	customer: {
		firstName: 'Ada',
		lastName: 'Lovelace',
		email: 'ada@example.invalid',
	},
	hasConversation: true,
	basket: {
		items: [
			{
				title: 'Book',
				variantTitle: null,
				quantity: 2,
				unitPrice: { amount: '20.00', currency: 'GBP' },
				lineTotal: null,
				imageUrl: null,
			},
		],
		recoveryTotal: { amount: '89.99', currency: 'GBP' },
		unavailableReason: null,
	},
	conversation: {
		id: 'conv_1',
		controlMode: 'AI',
		controlRevision: 1,
		lastInboundAt: null,
		windowExpiresAt: null,
		followUp: { sequence2Used: false, initiatedBy: null },
	},
	humanMessagingAllowed: true,
	humanMessagingStatus: 'ACTIVE',
	milestones: {
		detectedAt: '2026-10-09T12:00:00.000Z',
		messageSentAt: '2026-10-09T13:00:00.000Z',
		engagedAt: null,
		completedAt: '2026-10-09T14:00:00.000Z',
		expiredAt: null,
	},
};
const message = {
	id: 'msg_1',
	createdAt: '2026-10-09T13:00:00.000Z',
	direction: 'OUTBOUND',
	sender: 'AGENT',
	moderationStatus: 'ALLOW',
	moderationReasonCode: null,
	content: {
		type: 'TEXT',
		text: 'Hi, see https://example.test',
		transcriptionStatus: null,
	},
	delivery: {
		status: 'DELIVERED',
		sentAt: '2026-10-09T13:00:00.000Z',
		deliveredAt: '2026-10-09T13:00:02.000Z',
		readAt: null,
	},
};
const messages = {
	schemaVersion: 1,
	previousCursor: null,
	nextCursor: 'next_m1',
	items: [message],
};

it('shows the latest cycle in the checkout row and reads each earlier cycle and conversation by its own id', async () => {
	const earlier = {
		id: 'rec_previous',
		status: 'CANCELLED',
		cancellationReason: 'CHECKOUT_RESUMED',
		detectedAt: summary.milestones.detectedAt,
		cycle: 1,
		value: summary.value,
		basket: summary.basket,
	};
	const request = vi.fn().mockResolvedValueOnce({
		schemaVersion: 1,
		previousCursor: null,
		nextCursor: null,
		items: [earlier],
	}).mockResolvedValueOnce(messages);
	const client = createRecoveryDetailClient(request);
	const history = await client.cycles('rec_latest', null);
	const markup = renderToStaticMarkup(createElement(CheckoutCycleCard, {
		item: history.items[0], timeZone: summary.timeZone,
	}));
	expect(markup).toContain('Recovery cycle 1');
	expect(markup).toContain('Checkout resumed');
	expect(markup).toContain('Book');
	expect(markup).toContain('Conversation');
	expect(await client.messages(earlier.id, { window: 'latest' })).toEqual(messages);
	expect(request.mock.calls.map(([options]) => options.path)).toEqual([
		'/moda-interact/v1/merchant/recoveries/rec_latest/cycles',
		'/moda-interact/v1/merchant/recoveries/rec_previous/messages?window=latest',
	]);
	const row = renderToStaticMarkup(createElement(RecoveryRow, {
		item: { id: 'rec_latest', cycle: 2, customerName: 'Ada', status: 'MESSAGE_SENT' },
	}));
	expect(row).toContain('Recovery cycle 2');
	expect(row).toContain('Earlier cycles');
	expect(row).not.toContain('Book');
});
const related = {
	schemaVersion: 1,
	previousCursor: null,
	nextCursor: 'next_r1',
	items: [
		{
			id: 'rec_2',
			status: 'COMPLETED',
			detectedAt: '2026-10-02T12:00:00.000Z',
			value: { amount: '49.99', currency: 'GBP', incomplete: false },
		},
	],
};

async function settle() {
	for (let i = 0; i < 10; i++) {
		await Promise.resolve();
	}
}

describe('ARCH-035 API-013 WordPress detail integration', () => {
	it('keeps a stable conversation anchor available while its data loads', () => {
		const panel = ConversationPanel({ state: 'LOADING' });
		expect(panel.type).toBe('section');
		expect(panel.props.id).toBe('recovery-conversation');
		expect(panel.props['aria-labelledby']).toBe(
			'moda-recovery-conversation-title'
		);
		expect(recoveryConversationHref('checkout_123')).toBe(
			'admin.php?page=moda-interact-recoveries&recoveryId=checkout_123#recovery-conversation'
		);
		expect(recoveryConversationHref('../other')).toBeNull();
	});

	it('performs privileged WordPress REST reads with section-scoped cursor pagination', async () => {
		const request = vi.fn(async ({ path }) => {
			if (path.endsWith('/messages?cursor=next_m1')) {
				return {
					...messages,
					nextCursor: null,
					previousCursor: 'prev_m2',
				};
			}
			if (path.includes('/messages')) {
				return messages;
			}
			if (path.includes('/related')) {
				return related;
			}
			return summary;
		});
		const client = createRecoveryDetailClient(request);
		expect(await client.summary('rec_1')).toEqual(summary);
		await client.messages('rec_1', { cursor: 'next_m1' });
		await client.related('rec_1', { cursor: 'next_r1' });
		expect(request.mock.calls.map(([args]) => args.path)).toEqual([
			'/moda-interact/v1/merchant/recoveries/rec_1',
			'/moda-interact/v1/merchant/recoveries/rec_1/messages?cursor=next_m1',
			'/moda-interact/v1/merchant/recoveries/rec_1/related?cursor=next_r1',
		]);
		expect(
			request.mock.calls.every(([args]) => args.method === 'GET')
		).toBe(true);
		await expect(
			client.messages('rec_1', { cursor: '../other' })
		).rejects.toThrow('invalid_request');
		await expect(
			client.related('rec_1', { window: 'latest' })
		).rejects.toThrow('invalid_request');
		await expect(client.summary('wrong/id')).rejects.toThrow(
			'invalid_request'
		);
		expect(request).toHaveBeenCalledTimes(3);
	});

	it('rejects extra customer/provider fields, oversized pages and foreign summary identities', async () => {
		expect(() =>
			parseRecoveryDetailResponse('summary', {
				...summary,
				accessToken: 'secret',
			})
		).toThrow();
		expect(() =>
			parseRecoveryDetailResponse('messages', {
				...messages,
				items: [{ ...message, shopId: 'another-shop' }],
			})
		).toThrow();
		expect(() =>
			parseRecoveryDetailResponse('related', {
				...related,
				items: Array(6).fill(related.items[0]),
			})
		).toThrow();
		const client = createRecoveryDetailClient(async () => ({
			...summary,
			id: 'foreign_id',
		}));
		await expect(client.summary('rec_1')).rejects.toThrow(
			'remote_unavailable'
		);
	});

	it('formats summary/message/related read models without inventing monetary values or timestamps', () => {
		const display = detailSummaryDisplay(summary, 'en-GB');
		expect(display.customerName).toBe('Ada Lovelace');
		expect(display.checkoutValue).toMatch(/£89\.99/);
		expect(display.milestones.started).toBeTruthy();
		expect(display.milestones.engaged).toBeNull();
		expect(
			detailSummaryDisplay({
				...summary,
				value: { amount: null, currency: 'GBP', incomplete: true },
			}).checkoutValue
		).toBeNull();
		const shown = detailMessagesDisplay(
			[message],
			'Europe/London',
			'en-GB'
		)[0];
		expect(shown.sender).toBe('assistant');
		expect(shown.direction).toBe('outbound');
		expect(shown.deliveryStatus).toBe('Delivered');
		expect(
			detailRelatedDisplay(related.items, 'Europe/London')[0]
				.checkoutValue
		).toMatch(/£49\.99/);
	});

	it('loads summary first, then independently paginates conversation and related recoveries', async () => {
		const client = {
			summary: vi.fn(async () => summary),
			delivery: vi.fn(async () => delivery),
			messages: vi.fn(async (_id, navigation) =>
				navigation?.cursor
					? {
							...messages,
							previousCursor: 'prev_m2',
							nextCursor: null,
						}
					: messages
			),
			related: vi.fn(async (_id, navigation) =>
				navigation?.cursor
					? {
							...related,
							previousCursor: 'prev_r2',
							nextCursor: null,
						}
					: related
			),
		};
		const controller = new RecoveryDetailController('rec_1', client);
		controller.setActive(true);
		await settle();
		expect(controller.state.summary.status).toBe('READY');
		expect(controller.state.messages.status).toBe('READY');
		expect(controller.state.related.status).toBe('READY');
		expect(controller.state.delivery.data).toEqual(delivery);
		await controller.goMessages('next');
		expect(client.messages).toHaveBeenLastCalledWith(
			'rec_1',
			{ cursor: 'next_m1' },
			expect.anything()
		);
		expect(controller.state.related.data).toBe(related);
		await controller.goRelated('next');
		expect(client.related).toHaveBeenLastCalledWith(
			'rec_1',
			{ cursor: 'next_r1' },
			expect.anything()
		);
		expect(controller.state.messages.data.previousCursor).toBe('prev_m2');
		await controller.jumpLatest();
		expect(client.messages).toHaveBeenLastCalledWith(
			'rec_1',
			{ window: 'latest' },
			expect.anything()
		);
		controller.setActive(false);
	});

	it('drops stale cancelled responses on unmount or when a later cursor request wins', async () => {
		let resolveFirst;
		const first = new Promise((resolve) => {
			resolveFirst = resolve;
		});
		const client = {
			summary: vi.fn(async () => summary),
			delivery: vi.fn(async () => delivery),
			messages: vi.fn((_id, nav) =>
				nav?.window === 'latest' ? Promise.resolve(messages) : first
			),
			related: vi.fn(async () => related),
		};
		const controller = new RecoveryDetailController('rec_1', client);
		controller.setActive(true);
		await settle();
		await controller.loadMessages({ window: 'latest' });
		resolveFirst({ ...messages, items: [] });
		await settle();
		expect(controller.state.messages.data.items).toHaveLength(1);
		controller.setActive(false);
		expect(controller.state.messages.status).toBe('IDLE');
	});

	it('rejects unknown recovery identifiers without any network read', () => {
		const client = {
			summary: vi.fn(),
			messages: vi.fn(),
			related: vi.fn(),
		};
		const controller = new RecoveryDetailController(null, client);
		controller.setActive(true);
		expect(controller.state.summary.status).toBe('NOT_FOUND');
		expect(client.summary).not.toHaveBeenCalled();
	});
});

it('shows the shop logo on text-only outbound replies in the conversation', () => {
	const brand = {
		name: 'Moda Fashion',
		logoUrl: 'https://media.example.com/shop-logo.png',
	};
	const [reply] = detailMessagesDisplay([message], 'Europe/London');
	const render = (displayed, shopBrand = brand) =>
		renderToStaticMarkup(
			createElement(ConversationMessage, {
				message: displayed,
				brand: shopBrand,
			})
		);

	const markup = render(reply);
	expect(markup).toContain(`src="${brand.logoUrl}"`);
	expect(markup.indexOf(brand.name)).toBeLessThan(markup.indexOf('Hi, see'));
	expect(
		render({ ...reply, direction: 'inbound', sender: 'customer' })
	).not.toContain(brand.logoUrl);
	expect(
		render({ ...reply, imageUrl: 'https://media.example.com/product.png' })
	).not.toContain(brand.logoUrl);
	expect(
		render(reply, {
			...brand,
			logoUrl: 'http://media.example.com/logo.png',
		})
	).not.toContain(brand.name);
});

it('passes the recorded template preview through to the conversation and rejects unsafe media', () => {
	const template = {
		headerText: null,
		imageUrl: 'https://media.example.com/outreach-composite.jpg',
		body: 'Your Snowboard is waiting.',
		footer: 'Reply STOP to opt out.',
		buttons: [
			{ label: 'Resume', url: 'https://store.example.com/checkout' },
		],
	};
	const page = {
		...messages,
		items: [{ ...message, content: { ...message.content, template } }],
	};
	const parsed = parseRecoveryDetailResponse('messages', page);
	const displayed = detailMessagesDisplay(parsed.items, 'Europe/London')[0];
	expect(displayed.template).toEqual(template);
	const markup = renderToStaticMarkup(
		createElement(ConversationMessage, { message: displayed })
	);
	expect(markup).toContain(`src="${template.imageUrl}"`);
	expect(markup).toContain(template.body);
	expect(markup).toContain(template.footer);
	expect(markup).toContain(`href="${template.buttons[0].url}"`);
	expect(markup).not.toContain(message.content.text);
	template.imageUrl = 'javascript:alert(1)';
	expect(() => parseRecoveryDetailResponse('messages', page)).toThrow();
});

it('shows delivered WhatsApp parts in order and labels a cancelled part without displaying its content', () => {
	const imageUrl = 'https://media.example.com/snowboard.jpg';
	const delivered = {
		state: 'DELIVERED',
		sentAt: null,
		deliveredAt: message.createdAt,
		readAt: null,
	};
	const parts = [
		{
			...delivered,
			ordinal: 0,
			body: 'Snowboard photo',
			imageUrl,
			hasImage: true,
		},
		{
			...delivered,
			ordinal: 1,
			body: 'Available colours',
			imageUrl: null,
			hasImage: false,
		},
		{
			...delivered,
			ordinal: 2,
			state: 'CANCELLED',
			deliveredAt: null,
			body: 'Unsent offer',
			imageUrl: null,
			hasImage: false,
		},
	];
	const page = {
		...messages,
		items: [{ ...message, content: { ...message.content, parts } }],
	};
	const parsed = parseRecoveryDetailResponse('messages', page);
	const [displayed] = detailMessagesDisplay(parsed.items, 'Europe/London');
	const markup = renderToStaticMarkup(
		createElement(ConversationMessage, { message: displayed })
	);
	expect(markup).toContain(`src="${imageUrl}"`);
	expect(markup.indexOf('Snowboard photo')).toBeLessThan(
		markup.indexOf('Available colours')
	);
	expect(markup).toContain('Not sent');
	expect(markup).not.toContain('Unsent offer');
	parts[0].imageUrl = 'http://media.example.com/insecure.jpg';
	expect(() => parseRecoveryDetailResponse('messages', page)).toThrow();
});
