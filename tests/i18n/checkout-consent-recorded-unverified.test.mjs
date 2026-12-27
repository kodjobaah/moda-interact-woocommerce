import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

const repo = fileURLToPath(new URL('../../', import.meta.url));
const script = readFileSync(
	join(repo, 'assets/js/checkout-consent-blocks-status.js'),
	'utf8'
);

test('the server status cannot set or clear the shopper’s checkbox choice', () => {
	assert.match(script, /verified = result\.confirmed === true/);
	assert.match(script, /verified = status\.confirmed === true/);
	assert.match(script, /field\.checked = selectionId !== null/);
	assert.doesNotMatch(script, /restoredOptIn/);
});

test('the checkbox listener requires a trusted browser change', () => {
	assert.match(script, /event\.isTrusted !== true/);
	assert.match(script, /doc\.addEventListener\('change', onChange, true\)/);
	assert.doesNotMatch(script, /event\.preventDefault\(\)/);
	assert.doesNotMatch(script, /confirm\(/);
});
