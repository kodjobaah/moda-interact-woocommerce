import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { runInNewContext } from 'node:vm';

const repo = fileURLToPath(new URL('../../../', import.meta.url));
const source = readFileSync(
	join(repo, 'assets/js/checkout-consent-blocks-status.js'),
	'utf8'
);
const choiceSource = readFileSync(
	join(repo, 'assets/js/checkout-consent-choice.js'),
	'utf8'
);
const checkoutScope = 'a'.repeat(32);

function fixture({
	phone = '+447400123456',
	granted = false,
	restoredOptIn = false,
	activeSelectionId,
	storage = new Map(),
	choiceScope = checkoutScope,
	failWrite = false,
	failStatus = false,
	writeDelay = 0,
	ackDelay = 0,
	ackEphemeral = false,
	failWriteReason = 'store_api_expected_phone_unparseable',
	failTransport = false,
	debugEnabled = false,
	noChoiceAck = false,
	noWithdrawAck = false,
	fastTimeout = false,
	needsNeutral = false,
	holdValidationFor,
	checkoutChoiceSync = false,
	verifiedPrefill = false,
	holdPrefill = false,
} = {}) {
	const cart = { billingAddress: { country: 'GB', phone }, extensions: {} };
	const phoneSelector = '#billing-phone, input[name="billing_phone"]';
	const billingInput = {
		value: phone,
		matches: (selector) => selector === phoneSelector,
	};
	let savedPhone = phone;
	const writes = [];
	const events = {};
	const subscriptions = [];
	const messages = [];
	const billingRetries = new Map();
	let heldValidation;
	const prefillId = 'moda-prefill-' + 'a'.repeat(32);
	const input = {
		checked: false,
		disabled: false,
		setAttribute() {},
		matches: (selector) =>
			selector === 'input[data-moda-consent-control="1"]',
		closest: () => null,
	};
	const document = {
		readyState: 'complete',
		documentElement: {},
		querySelector: (selector) =>
			selector === phoneSelector ? billingInput : input,
		addEventListener: (name, callback) => (events[name] = callback),
	};
	const win = {
		document,
		modaWooCheckoutConsentConfig: {
			optIn: 'Consent text',
			restoredOptIn,
			choiceScope,
			...(checkoutChoiceSync
				? { checkoutChoiceVersion: 'woo.checkout-consent.v1' }
				: {}),
		},
		sessionStorage: {
			getItem: (key) =>
				key === 'modaWooConsentDebug'
					? debugEnabled
						? '1'
						: null
					: (storage.get(key) ?? null),
			setItem: (key, value) => storage.set(key, value),
		},
		MutationObserver: class {
			observe() {}
		},
		setTimeout(callback, ms) {
			if (ms >= 4000 && fastTimeout) {
				return setTimeout(callback, 15);
			}
			if ([400, 800, 1600, 3200, 6400].includes(ms)) {
				const timer = Symbol();
				billingRetries.set(timer, callback);
				return timer;
			}
			return setTimeout(callback, ms === 450 ? 0 : ms);
		},
		clearTimeout(timer) {
			if (!billingRetries.delete(timer)) clearTimeout(timer);
		},
		wp: {
			data: {
				select: () => ({ getCartData: () => cart }),
				subscribe: (callback) => {
					subscriptions.push(callback);
					return () => {
						const index = subscriptions.indexOf(callback);
						if (index !== -1) {
							subscriptions.splice(index, 1);
						}
					};
				},
			},
		},
		wc: {
			blocksCheckout: {
				extensionCartUpdate: async ({
					namespace,
					overwriteDirtyCustomerData,
					data,
				}) => {
					assert.equal(namespace, 'moda-interact-consent');
					assert.equal(overwriteDirtyCustomerData, false);
					writes.push(data);
					if (data.action === 'choice' && failTransport) {
						const error = new Error(
							'proof=private-capability cookie=private-session'
						);
						error.code = 'woocommerce_api_unavailable';
						error.data = { status: 503 };
						throw error;
					}
					if (data.action !== 'status' && writeDelay > 0) {
						await new Promise((resolve) =>
							setTimeout(resolve, writeDelay)
						);
					}
					const resetRequired =
						needsNeutral && data.action === 'choice';
					const validating = ['validate', 'prefill'].includes(
						data.action
					);
					const invalidPhone =
						validating && !/^\+\d{12}$/.test(data.expectedPhone);
					const billingMismatch =
						['choice', 'sync', 'validate', 'prefill'].includes(
							data.action
						) &&
						data.expectedPhone !==
							savedPhone.replace(/[() .-]/g, '');
					const neutral = needsNeutral && data.action === 'withdraw';
					if (neutral) {
						needsNeutral = false;
					}
					if (
						(data.action === 'choice' ||
							(data.action === 'sync' &&
								data.checked &&
								data.selectionId)) &&
						!failWrite &&
						!resetRequired &&
						!billingMismatch
					) {
						granted = true;
					}
					if (
						(data.action === 'withdraw' ||
							(data.action === 'sync' && data.explicitUncheck)) &&
						!failWrite &&
						!billingMismatch
					) {
						granted = false;
					}
					let status = 'checked';
					if (validating) {
						status =
							invalidPhone || billingMismatch
								? 'unverified'
								: 'valid';
					} else if (data.action !== 'status') {
						status =
							failWrite || resetRequired || billingMismatch
								? 'unverified'
								: 'recorded';
					}
					if (neutral) {
						status = 'neutral';
					}
					if (data.action === 'choice' && noChoiceAck) {
						return;
					}
					if (data.action === 'withdraw' && noWithdrawAck) {
						return;
					}
					const response = {
						requestId: data.requestId,
						status,
						activeSelectionId:
							data.action === 'prefill' &&
							status === 'valid' &&
							verifiedPrefill
								? prefillId
								: data.action === 'status' &&
									  granted &&
									  !failStatus
									? activeSelectionId
									: undefined,
						confirmed:
							data.action === 'prefill'
								? status === 'valid' && verifiedPrefill
								: data.action === 'status'
									? granted && !failStatus
									: false,
						reason: invalidPhone
							? 'store_api_expected_phone_unparseable'
							: resetRequired
								? 'capture_observe_neutral_selection_required'
								: billingMismatch
									? 'store_api_billing_phone_mismatch'
									: failWrite && data.action !== 'status'
										? failWriteReason
										: '',
					};
					const deliver = () => {
						cart.extensions['moda-interact-consent'] = response;
						for (const callback of [...subscriptions]) {
							callback();
						}
						if (ackEphemeral) {
							// Woo's ordinary checkout refresh may immediately overwrite
							// the cart extension slot with a requestId-less idle value.
							cart.extensions['moda-interact-consent'] = {
								requestId: '',
								status: 'idle',
								confirmed: false,
								reason: '',
							};
							for (const callback of [...subscriptions]) {
								callback();
							}
						}
					};
					if (
						(data.action === 'prefill' && holdPrefill) ||
						(data.action === 'validate' &&
							data.expectedPhone === holdValidationFor)
					) {
						heldValidation = deliver;
					} else if (ackDelay) {
						setTimeout(deliver, ackDelay);
					} else {
						deliver();
					}
				},
			},
		},
		console: { info: (...args) => messages.push(args) },
	};
	runInNewContext(choiceSource + source, { window: win });
	async function settle() {
		await new Promise((resolve) => setTimeout(resolve, 30));
		await new Promise((resolve) => setImmediate(resolve));
	}
	function clickImmediate() {
		input.checked = !input.checked; // Browser performs the toggle first.
		const desired = input.checked;
		events.change({ isTrusted: true, target: input });
		assert.equal(
			input.checked,
			desired,
			'Network work cannot revert a shopper click'
		);
		assert.equal(
			input.disabled,
			false,
			'Requests cannot disable consent selection'
		);
	}
	async function click() {
		clickImmediate();
		await settle();
	}
	return {
		input,
		writes,
		messages,
		settle,
		click,
		clickImmediate,
		setPhone(value, { saved = true } = {}) {
			billingInput.value = value;
			cart.billingAddress.phone = value;
			if (saved) savedPhone = value;
			subscriptions.forEach((s) => s());
		},
		typePhone(value = billingInput.value) {
			billingInput.value = value;
			events.input({ isTrusted: true, target: billingInput });
		},
		savePhone(value = billingInput.value) {
			savedPhone = value;
		},
		runBillingRetries() {
			const retries = [...billingRetries.values()];
			billingRetries.clear();
			for (const callback of retries) callback();
		},
		rerenderNative() {
			input.checked = false;
			subscriptions.forEach((s) => s());
		},
		setFailWrite(value) {
			failWrite = value;
		},
		setFailStatus(value) {
			failStatus = value;
		},
		setFailTransport(value) {
			failTransport = value;
		},
		releaseValidation() {
			heldValidation();
		},
		get granted() {
			return granted;
		},
	};
}

test('a verified grant alone cannot check the native field', async () => {
	const app = fixture({ granted: true });
	await app.settle();
	assert.equal(app.input.checked, false);
	assert.deepEqual(
		app.writes.map((w) => w.action),
		['status']
	);
	await app.click();
	assert.equal(app.input.checked, true);
	assert.equal(
		app.writes.filter(({ action }) => action === 'choice').length,
		1
	);
	await app.click();
	assert.equal(app.input.checked, false);
	assert.equal(app.writes.at(-1).action, 'withdraw');
	assert.equal(app.granted, false);
});

test('one checkout sync carries default false, two validated edits, and a deliberate withdrawal', async () => {
	const storage = new Map();
	const app = fixture({ checkoutChoiceSync: true, granted: true, storage });
	await app.settle();
	assert.equal(app.input.checked, false);
	assert.equal(
		app.granted,
		true,
		'An untouched unchecked box does not withdraw existing consent'
	);
	assert.deepEqual(
		app.writes.map(({ action }) => action),
		['prefill', 'sync']
	);

	await app.click();
	const reopened = fixture({
		checkoutChoiceSync: true,
		granted: app.granted,
		storage,
	});
	await reopened.settle();
	assert.equal(reopened.input.checked, true);
	for (const phone of ['+447400123457', '+447400123458']) {
		reopened.typePhone(phone);
		reopened.savePhone();
		await reopened.settle();
		assert.equal(reopened.input.checked, true);
	}
	await reopened.click();
	assert.equal(reopened.granted, false);
	const actions = [...app.writes, ...reopened.writes];
	const synced = actions.filter(({ action }) => action === 'sync');
	assert.deepEqual(
		synced.map(({ expectedPhone, checked, explicitUncheck }) => [
			expectedPhone,
			checked,
			explicitUncheck,
		]),
		[
			['+447400123456', false, false],
			['+447400123456', true, false],
			['+447400123456', true, false],
			['+447400123457', true, false],
			['+447400123458', true, false],
			['+447400123458', false, true],
		]
	);
	assert.equal(synced[1].selectionId, synced[3].selectionId);
	assert.equal(synced[1].selectionId, synced[4].selectionId);
	assert.ok(
		actions.every(({ action }) =>
			['status', 'validate', 'prefill', 'sync'].includes(action)
		)
	);
});

test('a verified prefill follows two validated phone edits and only a click withdraws', async () => {
	const storage = new Map();
	const app = fixture({
		checkoutChoiceSync: true,
		verifiedPrefill: true,
		granted: true,
		storage,
	});
	await app.settle();
	assert.equal(app.input.checked, true);
	for (const phone of ['+447400123457', '+447400123458']) {
		app.typePhone(phone);
		app.savePhone();
		await app.settle();
		assert.equal(app.input.checked, true);
	}
	await app.click();
	const snapshots = app.writes.filter(({ action }) => action === 'sync');
	assert.deepEqual(
		snapshots.map(({ expectedPhone, checked, explicitUncheck }) => [
			expectedPhone,
			checked,
			explicitUncheck,
		]),
		[
			['+447400123456', true, false],
			['+447400123457', true, false],
			['+447400123458', true, false],
			['+447400123458', false, true],
		]
	);
	assert.ok(
		!snapshots[0].selectionId,
		'Prefilling alone does not record a new grant'
	);
	assert.match(snapshots[1].selectionId, /^moda-prefill-/);
	assert.equal(snapshots[1].selectionId, snapshots[2].selectionId);
	const reopened = fixture({
		checkoutChoiceSync: true,
		verifiedPrefill: true,
		storage,
	});
	await reopened.settle();
	assert.equal(
		reopened.input.checked,
		false,
		'A saved uncheck takes precedence over prefilling'
	);
	assert.ok(!reopened.writes.some(({ action }) => action === 'prefill'));
});

test('a delayed prefill cannot overwrite recent checkbox clicks', async () => {
	const app = fixture({
		checkoutChoiceSync: true,
		verifiedPrefill: true,
		holdPrefill: true,
	});
	await app.settle();
	await app.click();
	await app.click();
	app.releaseValidation();
	await app.settle();
	assert.equal(app.input.checked, false);
	assert.ok(
		!app.writes.some(({ selectionId }) =>
			selectionId?.startsWith('moda-prefill-')
		)
	);
});

test('the historical recovery record cannot check the field or publish permission', async () => {
	const f = fixture({ restoredOptIn: true, granted: false });
	await f.settle();
	assert.equal(f.input.checked, false);
	assert.ok(f.writes.every(({ action }) => action === 'status'));
	f.setPhone('+447400123457');
	await f.settle();
	assert.equal(f.input.checked, false);
	assert.ok(f.writes.every(({ action }) => action === 'status'));
});

test('a cart round trip preserves an explicit check whose grant was unconfirmed', async () => {
	const storage = new Map();
	const firstPage = fixture({ storage, failWrite: true });
	await firstPage.settle();
	await firstPage.click();
	assert.equal(firstPage.input.checked, true);
	assert.equal(firstPage.granted, false);
	const original = firstPage.writes.find(({ action }) => action === 'choice');

	// Returning from the updated cart mounts a new page with the same Woo scope.
	const app = fixture({ storage, failStatus: true });
	await app.settle();
	assert.equal(app.input.checked, true);
	assert.deepEqual(
		app.writes.map(({ action }) => action),
		['status']
	);

	app.setPhone('+447400123457');
	await app.settle();
	assert.equal(app.input.checked, true);
	const choice = app.writes.find(({ action }) => action === 'choice');
	assert.equal(choice?.expectedPhone, '+447400123457');
	assert.equal(choice?.selectionId, original.selectionId);
	assert.equal(app.granted, true);

	await app.click();
	const reopened = fixture({
		storage,
		granted: true,
		activeSelectionId: original.selectionId,
	});
	await reopened.settle();
	assert.equal(reopened.input.checked, false);
	reopened.setPhone('+447400123458');
	await reopened.settle();
	assert.ok(reopened.writes.every(({ action }) => action === 'status'));

	// Even an outstanding checked choice only belongs to its original checkout.
	await reopened.click();
	const other = fixture({
		storage,
		choiceScope: 'b'.repeat(32),
		granted: true,
	});
	await other.settle();
	assert.equal(other.input.checked, false);

	const missingPhone = fixture({ storage, phone: '' });
	await missingPhone.settle();
	assert.equal(missingPhone.input.checked, true);
	missingPhone.typePhone();
	missingPhone.setPhone('+447400123459');
	await missingPhone.settle();
	assert.equal(
		missingPhone.writes.find(({ action }) => action === 'choice')
			?.expectedPhone,
		'+447400123459'
	);
});

test('no grant starts unchecked; deliberate click publishes one choice and verifies status', async () => {
	const app = fixture();
	await app.settle();
	assert.equal(app.input.checked, false);
	await app.click();
	assert.equal(app.input.checked, true);
	assert.deepEqual(
		app.writes.map((w) => w.action),
		['status', 'choice', 'status']
	);
	assert.equal(app.granted, true);
	assert.deepEqual(
		app.messages,
		[],
		'No technical messages on the storefront'
	);
});

test('failed GRANT keeps the clicked checkbox checked without recording consent', async () => {
	const app = fixture({ failWrite: true });
	await app.settle();
	await app.click();
	assert.equal(app.granted, false, 'Backend status quo remains ungranted');
	assert.equal(
		app.input.checked,
		true,
		'UI does not revert after failed GRANT'
	);
	assert.equal(app.input.disabled, false);
	assert.equal(app.writes.filter((w) => w.action === 'choice').length, 1);
});

test('failed REVOKE keeps the checkbox unchecked but preserves backend grant and retry identity', async () => {
	const app = fixture();
	await app.settle();
	await app.click();
	app.setFailWrite(true);
	await app.click();
	assert.equal(
		app.input.checked,
		false,
		'UI follows uncheck despite backend failure'
	);
	assert.equal(
		app.granted,
		true,
		'The failed REVOKE does not remove the grant'
	);
	const id = app.writes.at(-1).requestId;
	await app.click();
	assert.equal(app.input.checked, true);
	assert.equal(
		app.writes.at(-1).requestId,
		id,
		'Checking again cannot duplicate an existing GRANT'
	);
	app.setFailWrite(false);
	await app.click();
	assert.equal(app.writes.at(-1).requestId, id);
	assert.equal(app.input.checked, false);
	assert.equal(app.granted, false);
});

test('status outage and phone changes never publish consent automatically', async () => {
	const app = fixture({ granted: true, failStatus: true });
	await app.settle();
	assert.equal(app.input.checked, false);
	app.setPhone('+447400123457');
	await app.settle();
	assert.equal(app.input.checked, false);
	assert.equal(
		app.writes.every((w) => w.action === 'status'),
		true
	);
});

test('a pre-phone click applies to the first billing phone and survives re-rendering', async () => {
	const app = fixture({ phone: '' });
	await app.settle();
	await app.click();
	assert.equal(
		app.input.checked,
		true,
		'The explicit pre-phone choice is visible'
	);
	assert.equal(app.writes.length, 0);
	app.setPhone('+447400123456');
	await app.settle();
	assert.equal(
		app.input.checked,
		true,
		'Typing the initial phone cannot undo the click'
	);
	assert.equal(app.granted, true);
	assert.equal(app.writes.filter((w) => w.action === 'choice').length, 1);
	app.rerenderNative();
	await app.settle();
	assert.equal(
		app.input.checked,
		true,
		'Native Woo checkout re-render preserves selection'
	);
	await app.click();
	assert.equal(app.input.checked, false);
	assert.equal(app.granted, false);
	app.setPhone('+447400123457');
	await app.settle();
	assert.equal(app.writes.filter((w) => w.action === 'choice').length, 1);
});

test('the same explicit choice follows a corrected phone, without duplicate formatting writes', async () => {
	const app = fixture({ phone: '' });
	await app.settle();
	await app.click();
	app.setPhone('+447400123456');
	await app.settle();
	assert.equal(app.input.checked, true);
	app.setPhone('+44 (7400) 123-456');
	await app.settle();
	assert.equal(
		app.input.checked,
		true,
		'Formatting the same phone keeps the check'
	);
	app.setPhone('+447400123457');
	await app.settle();
	assert.equal(
		app.input.checked,
		true,
		'Changing the phone keeps the deliberate selection'
	);
	const choices = app.writes.filter((w) => w.action === 'choice');
	assert.deepEqual(
		choices.map((w) => w.expectedPhone),
		['+447400123456', '+447400123457']
	);
	assert.ok(choices[0].selectionId);
	assert.equal(choices[1].selectionId, choices[0].selectionId);
	assert.notEqual(choices[1].requestId, choices[0].requestId);
});

test('validation triggers the same choice for each saved phone edit even if the cart store lags', async () => {
	const app = fixture();
	await app.settle();
	await app.click();
	const before = app.writes.find(({ action }) => action === 'choice');
	app.typePhone('+447400123457');
	await app.settle();
	assert.equal(app.input.checked, true);
	assert.equal(app.writes.at(-1).action, 'validate');
	assert.equal(
		app.writes.filter(({ action }) => action === 'choice').length,
		1
	);
	app.savePhone();
	app.runBillingRetries();
	await app.settle();
	app.typePhone('+447400123458');
	app.savePhone();
	await app.settle();
	const choices = app.writes.filter(({ action }) => action === 'choice');
	assert.deepEqual(
		choices.map((choice) => choice.expectedPhone),
		['+447400123456', '+447400123457', '+447400123458']
	);
	assert.ok(
		choices.every((choice) => choice.selectionId === before.selectionId)
	);
	assert.equal(new Set(choices.map((choice) => choice.requestId)).size, 3);
	assert.equal(
		app.writes.at(-1).action,
		'status',
		'The replacement grant was acknowledged'
	);
	assert.equal(app.input.checked, true);
});

test('invalid phone validation preserves the checked box without submitting consent', async () => {
	const app = fixture();
	await app.settle();
	await app.click();
	app.typePhone('+44');
	app.savePhone();
	await app.settle();
	app.runBillingRetries();
	assert.equal(app.writes.at(-1).action, 'validate');
	assert.equal(
		app.writes.filter(({ action }) => action === 'choice').length,
		1
	);
	assert.equal(app.input.checked, true);
});

test('a scheduled phone-change grant is cancelled when the shopper unchecks', async () => {
	const app = fixture();
	await app.settle();
	await app.click();
	app.setPhone('+447400123457', { saved: false });
	await app.settle();
	const attempted = app.writes.filter(
		({ action }) => action === 'choice'
	).length;
	assert.equal(attempted, 1);
	await app.click();
	app.savePhone();
	app.runBillingRetries();
	await app.settle();
	assert.equal(
		app.writes.filter(({ action }) => action === 'choice').length,
		attempted
	);
	assert.equal(app.input.checked, false);
});

test('a scheduled phone-change grant cannot write for an earlier number', async () => {
	const app = fixture();
	await app.settle();
	await app.click();
	app.setPhone('+447400123457', { saved: false });
	await app.settle();
	app.setPhone('+447400123458');
	await app.settle();
	app.runBillingRetries();
	await app.settle();
	assert.deepEqual(
		app.writes
			.filter(({ action }) => action === 'choice')
			.map(({ expectedPhone }) => expectedPhone),
		['+447400123456', '+447400123458']
	);
	assert.equal(app.input.checked, true);
});

test('a late successful validation cannot send consent for a replaced number', async () => {
	const app = fixture({ holdValidationFor: '+447400123457' });
	await app.settle();
	await app.click();
	app.typePhone('+447400123457');
	app.savePhone();
	await app.settle();
	assert.equal(app.writes.at(-1).action, 'validate');

	app.typePhone('+447400123458');
	app.savePhone();
	await app.settle();
	app.releaseValidation();
	await app.settle();
	assert.deepEqual(
		app.writes
			.filter(({ action }) => action === 'choice')
			.map(({ expectedPhone }) => expectedPhone),
		['+447400123456', '+447400123458']
	);
	assert.equal(app.input.checked, true);
});

test('missing native Woo runtime never throws or affects checkout', () => {
	assert.doesNotThrow(() => runInNewContext(source, { window: {} }));
	assert.doesNotThrow(() =>
		runInNewContext(source, { window: { document: {}, wp: {} } })
	);
});

test('an unavailable status request does not block new checkbox choices', async () => {
	const app = fixture({ failStatus: true });
	await app.settle();
	assert.equal(app.input.checked, false);
	await app.click();
	assert.equal(app.input.checked, true);
	assert.equal(app.input.disabled, false);
	assert.equal(
		app.granted,
		true,
		'Only an acknowledged command changes backend state'
	);
});

test('programmatic render changes never become consent operations', async () => {
	const app = fixture({ granted: true });
	await app.settle();
	assert.equal(app.input.checked, false);
	app.setPhone('+447400123457');
	await app.settle();
	assert.deepEqual(
		app.writes.map((w) => w.action),
		['status', 'status']
	);
});

test('rapid changes stay interactive and the final deliberate choice wins', async () => {
	const app = fixture({ writeDelay: 50 });
	await app.settle();
	app.clickImmediate(); // GRANT in flight.
	assert.equal(app.input.checked, true);
	app.clickImmediate(); // REVOKE queued, no disabled input.
	assert.equal(app.input.checked, false);
	app.clickImmediate(); // GRANT queued after REVOKE.
	assert.equal(app.input.checked, true);
	await new Promise((resolve) => setTimeout(resolve, 260));
	assert.equal(app.input.checked, true);
	assert.equal(app.granted, true);
	assert.deepEqual(
		app.writes.filter((w) => w.action !== 'status').map((w) => w.action),
		['choice', 'withdraw', 'choice']
	);
	assert.equal(
		new Set(
			app.writes
				.filter((w) => w.action === 'choice')
				.map((w) => w.requestId)
		).size,
		2,
		'Distinct deliberate transitions must not reuse stale GRANT request identities'
	);
	assert.deepEqual(app.messages, []);
});

test('a delayed cart-store acknowledgement is captured after the Woo promise resolves', async () => {
	const app = fixture({ ackDelay: 12 });
	await app.settle();
	await app.click();
	assert.equal(app.granted, true);
	assert.deepEqual(
		app.writes.map((w) => w.action),
		['status', 'choice', 'status']
	);
	assert.equal(app.input.checked, true);
});

test('a short-lived matching acknowledgement survives an immediate checkout idle refresh', async () => {
	const app = fixture({ ackEphemeral: true });
	await app.settle();
	await app.click();
	assert.equal(app.granted, true);
	assert.deepEqual(
		app.writes.map((w) => w.action),
		['status', 'choice', 'status']
	);
	await app.click();
	assert.equal(
		app.granted,
		false,
		'The protected withdrawal still receives its ACK'
	);
	assert.equal(app.input.checked, false);
});

test('a pre-publication rejected GRANT cannot trigger a proofless withdrawal', async () => {
	const app = fixture({
		failWrite: true,
		failWriteReason: 'store_api_expected_phone_unparseable',
	});
	await app.settle();
	await app.click();
	await app.click();
	assert.equal(app.input.checked, false);
	assert.equal(app.granted, false);
	assert.deepEqual(
		app.writes.map((w) => w.action),
		['status', 'choice']
	);
});

test('a queued uncheck after a pre-publication rejection cannot publish REVOKE', async () => {
	const app = fixture({ failWrite: true, writeDelay: 40 });
	await app.settle();
	app.clickImmediate();
	app.clickImmediate();
	await new Promise((resolve) => setTimeout(resolve, 120));
	assert.deepEqual(
		app.writes.map((w) => w.action),
		['status', 'choice']
	);
	assert.equal(app.input.checked, false);
});

test('an uncheck clears Woo’s pending selection and the next check is a fresh choice', async () => {
	const app = fixture({ needsNeutral: true });
	await app.settle();
	await app.click();
	assert.equal(app.granted, false);
	await app.click();
	assert.equal(app.granted, false);
	await app.click();
	assert.equal(app.granted, true);
	assert.deepEqual(
		app.writes.map((w) => w.action),
		['status', 'choice', 'withdraw', 'choice', 'status']
	);
	assert.notEqual(app.writes[1].requestId, app.writes[3].requestId);
});

test('ambiguous lost GRANT acknowledgement still invokes protected withdrawal', async () => {
	const app = fixture({
		failWrite: true,
		failWriteReason: 'capture_observe_grant_publish_unacknowledged',
	});
	await app.settle();
	await app.click();
	await app.click();
	assert.deepEqual(
		app.writes.map((w) => w.action),
		['status', 'choice', 'withdraw']
	);
});

test('development diagnostics omit private error data', async () => {
	const app = fixture({ failTransport: true, debugEnabled: true });
	await app.settle();
	await app.click();
	const failure = app.messages.find(
		([event, name]) =>
			event === '[Moda Woo Consent]' && name === 'blocks_http_rejected'
	);
	assert.ok(failure, 'Transport rejection has explicit diagnostic event');
	assert.equal(failure[2].errorCode, undefined);
	assert.equal(failure[2].httpStatus, 503);
	assert.equal(failure[2].originalMessage, undefined);
	assert.equal(failure[2].action, 'choice');
	assert.equal(JSON.stringify(failure[2]).includes('+447400123456'), false);
});

test('server rejection diagnostics omit the server reason', async () => {
	const app = fixture({
		failWrite: true,
		failWriteReason: 'capture_observe_installation_ineligible',
		debugEnabled: true,
	});
	await app.settle();
	await app.click();
	assert.ok(
		app.messages.some(
			(message) =>
				message[1] === 'blocks_http_response' &&
				message[2].status === 'unverified' &&
				message[2].reason === undefined
		)
	);
	assert.ok(
		app.messages.some(
			(message) =>
				message[1] === 'blocks_choice_failed' &&
				message[2].reason === undefined
		)
	);
});

test('a lost GRANT ACK remains ambiguous and a later explicit uncheck attempts protected withdrawal', async () => {
	const app = fixture({
		noChoiceAck: true,
		fastTimeout: true,
		debugEnabled: true,
	});
	await app.settle();
	await app.click();
	assert.equal(
		app.input.checked,
		true,
		'The shopper choice remains displayed after timeout'
	);
	assert.equal(
		app.granted,
		true,
		'The backend may have committed despite a missing acknowledgement'
	);
	assert.ok(
		app.messages.some(
			(message) =>
				message[1] === 'blocks_http_rejected' &&
				message[2].stage === 'acknowledgement' &&
				message[2].originalMessage === undefined
		)
	);
	await app.click();
	assert.equal(app.input.checked, false);
	assert.equal(
		app.granted,
		false,
		'Uncheck still attempts protected withdrawal after ambiguous GRANT'
	);
	assert.deepEqual(
		app.writes.map((w) => w.action),
		['status', 'choice', 'withdraw']
	);
	await app.click();
	assert.equal(app.writes.at(-1).action, 'choice');
	assert.notEqual(
		app.writes[1].requestId,
		app.writes.at(-1).requestId,
		'A new opt-in after withdrawal needs a fresh request ID even if the first grant timed out'
	);
});

test('a lost withdrawal acknowledgement does not suppress a deliberate new opt-in', async () => {
	const app = fixture({ noWithdrawAck: true, fastTimeout: true });
	await app.settle();
	await app.click();
	assert.equal(app.granted, true);
	await app.click();
	assert.equal(app.granted, false);
	await app.click();
	assert.equal(app.granted, true);
	assert.deepEqual(
		app.writes.map((w) => w.action),
		['status', 'choice', 'status', 'withdraw', 'choice', 'status']
	);
});
