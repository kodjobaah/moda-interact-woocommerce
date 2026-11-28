import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { parseRecoveryDeliveryResponse } from '../../src/recoveries/detail/api/recovery-delivery-contract.js';

const valid = JSON.parse(readFileSync(new URL('../fixtures/recovery-delivery.json', import.meta.url), 'utf8'));
const check = (value) => parseRecoveryDeliveryResponse(value, 'rec_1');

test('delivery v1 accepts an owned, bounded cooldown and compensation projection', () => {
	assert.equal(check(valid), valid);
});

const cases = {
	'foreign recovery': (x) => x.recoveryId = 'foreign',
	'unknown schema': (x) => x.schemaVersion = 2,
	'raw provider error': (x) => x.initial.history[0].providerError = 'private',
	'raw sender ID': (x) => x.initial.history[0].senderId = 'private',
	'forged restoration': (x) => x.initial.history[0].credit.compensatedAt = null,
	'unknown credit state': (x) => x.initial.history[0].credit.state = 'OTHER',
	'invalid date': (x) => x.initial.recordedNotBeforeAt = '2026-02-30T11:22:39.000Z',
	'cooldown missing bound': (x) => x.initial.recordedNotBeforeAt = null,
	'false retry count': (x) => x.initial.additionalAttemptsRecorded = 2,
	'false retry marker': (x) => x.initial.history[0].retry = true,
	'wrong current sequence': (x) => x.initial.currentSequence = 2,
	'oversized history': (x) => x.initial.history = Array(101).fill(x.initial.history[0]),
	'unknown failure category': (x) => x.initial.history[0].failureReason = '131049',
	'conflicting slot with budget': (x) => Object.assign(x.initial, { state: 'CONFLICT', currentSequence: null, retryStatus: 'OUTCOME_UNKNOWN', recordedNotBeforeAt: null }),
	'cross-slot duplicate sequence': (x) => {
		const retry = { ...x.initial.history[0], sequence: 3, retry: true };
		x.initial.history.push(retry);
		Object.assign(x.initial, { currentSequence: 3, additionalAttemptsRecorded: 1 });
		Object.assign(x.followUp, { state: 'CURRENT', currentSequence: 3, additionalAttemptsRecorded: 1, history: [{ ...retry, sequence: 2, retry: false }, retry] });
	},
};
for (const [label, change] of Object.entries(cases)) {
	test(`delivery rejects ${label}`, () => {
		const bad = structuredClone(valid);
		change(bad);
		assert.throws(() => check(bad), /remote_response_invalid/);
	});
}

test('malformed recovery ID cannot pass even when the returned ID matches', () => {
	for (const id of ['a/b', 'rec_1\n', 'x'.repeat(192), 'a%2Fb']) {
		assert.throws(() => parseRecoveryDeliveryResponse({ ...valid, recoveryId: id }, id), /remote_response_invalid/);
	}
});
