import { describe, expect, it, vi } from 'vitest';
import dto from '../fixtures/recovery-delivery.json';
import { createRecoveryDetailClient } from '../../src/recoveries/detail/api/recovery-detail-client';
import { RecoveryDetailController } from '../../src/recoveries/detail/recovery-detail-controller';
import { RecoveryDeliveryPanel } from '../../src/recoveries/detail/context/recovery-delivery-panel';
import { CheckoutContextPanel } from '../../src/recoveries/detail/context/checkout-context-panel';

function flatten(node) {
	if (Array.isArray(node)) return node.flatMap(flatten);
	if (node == null || typeof node === 'boolean') return [];
	if (typeof node.type === 'function') return flatten(node.type(node.props));
	return [node, ...flatten(node.props?.children)];
}
function render(data = dto, status = 'READY') {
	const onRefresh = vi.fn();
	const nodes = flatten(RecoveryDeliveryPanel({ status, data, timeZone: 'Europe/London', onRefresh }));
	return { onRefresh, text: nodes.filter((node) => typeof node === 'string').join(' '), buttons: nodes.filter((node) => node.type === 'button'), nodes };
}

async function settle() {
	for (let i = 0; i < 10; i++) await Promise.resolve();
}

const summary = { id: 'rec_1', timeZone: 'Europe/London' };
const page = { items: [], nextCursor: null, previousCursor: null };
function harness(delivery, summaryRead = async () => summary) {
	return new RecoveryDetailController('rec_1', {
		summary: vi.fn(summaryRead),
		messages: vi.fn(async () => page),
		related: vi.fn(async () => page),
		delivery: vi.fn(delivery),
	});
}

describe('read-only WooCommerce recovery delivery', () => {
	it('reads only the scoped GET endpoint and rejects foreign evidence and malformed IDs', async () => {
		const request = vi.fn(async () => dto);
		const client = createRecoveryDetailClient(request);
		const signal = new AbortController().signal;
		expect(await client.delivery('rec_1', signal)).toEqual(dto);
		expect(request).toHaveBeenCalledWith({ path: '/moda-interact/v1/merchant/recoveries/rec_1/delivery', method: 'GET', signal });
		await expect(client.delivery('a/b')).rejects.toThrow('invalid_request');
		await expect(client.delivery('rec_1\n')).rejects.toThrow('invalid_request');
		expect(request).toHaveBeenCalledTimes(1);
		await expect(client.delivery('foreign')).rejects.toThrow('remote_unavailable');
	});

	it('does not read delivery before a successful summary and isolates delivery failures', async () => {
		const failed = harness(async () => { throw Error('private'); });
		failed.setActive(true);
		await settle();
		expect(failed.state.summary.status).toBe('READY');
		expect(failed.state.messages.status).toBe('READY');
		expect(failed.state.related.status).toBe('READY');
		expect(failed.state.delivery).toEqual({ status: 'ERROR', data: null, error: 'unavailable' });
		const missing = harness(async () => dto, async () => { throw Error('not_found'); });
		missing.setActive(true);
		await settle();
		expect(missing.client.delivery).not.toHaveBeenCalled();
		failed.setActive(false);
		missing.setActive(false);
	});

	it('discards stale delivery reads on refresh and unmount', async () => {
		let resolveOld;
		const old = new Promise((resolve) => { resolveOld = resolve; });
		const controller = harness(async () => dto);
		controller.client.delivery.mockImplementationOnce(() => old);
		controller.setActive(true);
		await settle();
		const oldSignal = controller.client.delivery.mock.calls[0][1];
		await controller.loadDelivery();
		expect(oldSignal.aborted).toBe(true);
		resolveOld({ stale: true });
		await settle();
		expect(controller.state.delivery.data).toEqual(dto);
		let resolveLate;
		controller.client.delivery.mockImplementationOnce(() => new Promise((resolve) => { resolveLate = resolve; }));
		const pending = controller.loadDelivery();
		controller.setActive(false);
		resolveLate(dto);
		await pending;
		expect(controller.state.delivery.status).toBe('IDLE');
	});

	it('renders both slots, billing evidence and only a refresh button', () => {
		const view = render();
		expect(view.text).toContain('WhatsApp temporarily restricted marketing delivery.');
		expect(view.text).toContain('Credit restored to spendable capacity');
		expect(view.text).toContain('Recorded earliest reconsideration');
		expect(view.text).toContain('No delivery attempts recorded.');
		expect(view.text).toContain('Recorded dates are not guaranteed send times.');
		expect(view.text).not.toContain('131049');
		expect(view.buttons).toHaveLength(1);
		expect(view.buttons[0].props.type).toBe('button');
		view.buttons[0].props.onClick();
		expect(view.onRefresh).toHaveBeenCalledTimes(1);
		expect(view.nodes.some((node) => node.type === 'form')).toBe(false);
	});

	it.each(['HELD_FOR_REFUND', 'HISTORICAL_ONLY', 'UNKNOWN'])('does not claim spendable credit for %s', (state) => {
		const data = structuredClone(dto);
		data.initial.history[0].credit = { state, compensatedAt: state === 'UNKNOWN' ? null : dto.initial.history[0].credit.compensatedAt };
		expect(render(data).text).not.toContain('Credit restored to spendable capacity');
	});

	it('hides conflicting histories and failed reads, with refresh disabled while loading', () => {
		const data = structuredClone(dto);
		Object.assign(data.initial, { state: 'CONFLICT', currentSequence: null, retryStatus: 'OUTCOME_UNKNOWN', recordedNotBeforeAt: null, additionalAttemptsRecorded: null, additionalAttemptsRemaining: null });
		expect(render(data).text).not.toContain('Credit restored to spendable capacity');
		expect(render(data).text).toContain('Delivery not confirmed');
		expect(render(dto, 'ERROR').text).not.toContain('Credit restored to spendable capacity');
		expect(render(dto, 'LOADING').buttons[0].props.disabled).toBe(true);
	});

	it('inserts the delivery card without replacing the existing sidebar cards', () => {
		const view = CheckoutContextPanel({ delivery: { status: 'READY', data: dto, timeZone: 'Europe/London' } });
		expect(view.props.children).toHaveLength(4);
		expect(view.props.children[2].type).toBe(RecoveryDeliveryPanel);
	});
});

it('explains an initial preparation denial without showing an unused retry budget', async () => {
	const denied = structuredClone(dto);
	Object.assign(denied.initial, { retryStatus: 'NONE', recordedNotBeforeAt: null });
	Object.assign(denied.initial.history[0], {
		attemptStatus: 'PENDING',
		deliveryState: 'NO_RECORDED_SUBMISSION',
		sentAt: null,
		failedAt: null,
		failureReason: 'RECOVERY_ACCESS_UNAVAILABLE',
		credit: { state: 'NOT_RECORDED', compensatedAt: null },
	});
	const client = createRecoveryDetailClient(vi.fn(async () => denied));
	const data = await client.delivery('rec_1');
	const { text } = render(data);
	expect(text).toContain('Checkout Recovery was unavailable for this store');
	expect(text).toContain('No retry pending');
	expect(text).not.toContain('Remaining retry budget');
});
