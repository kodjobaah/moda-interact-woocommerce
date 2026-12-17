import assert from 'node:assert/strict';
import {
	cpSync,
	mkdtempSync,
	mkdirSync,
	readFileSync,
	rmSync,
	writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { test } from 'node:test';
import {
	sourceMessages,
	verifyTranslationSources,
} from '../../scripts/i18n/verify-source.mjs';

const repository = resolve(import.meta.dirname, '../..');

test('WOO-014 source template covers all current PHP and React literals', () => {
	assert.ok(verifyTranslationSources().sourceMessages > 0);
});

test('WOO-014 recognizes new literal labels but rejects unreviewed dynamic calls', () => {
	assert.deepEqual(
		sourceMessages("__('A new notice', 'moda-interact')", 'example.js'),
		['A new notice']
	);
	assert.throws(
		() => sourceMessages("__(dynamicValue, 'moda-interact')", 'example.js'),
		/unsupported gettext call/
	);
});

test('WOO-014 rejects a PHP-only POT reference for a label also used in JavaScript', () => {
	const directory = mkdtempSync(join(tmpdir(), 'moda-woo014-script-'));
	try {
		for (const name of ['includes', 'languages', 'src']) {
			mkdirSync(join(directory, name));
		}
		writeFileSync(
			join(directory, 'moda-interact.php'),
			'<?php\n/*\n * Description: Test plugin\n */\n'
		);
		const gettextCall = "__('Recoveries', 'moda-interact');";
		writeFileSync(
			join(directory, 'includes/menu.php'),
			'<?php\n' + gettextCall
		);
		writeFileSync(join(directory, 'src/page.js'), gettextCall);
		const pot = join(directory, 'languages/moda-interact.pot');
		const entries =
			'msgid "Recoveries"\nmsgstr ""\n\nmsgid "Test plugin"\nmsgstr ""\n';
		const phpReference = '#: includes/menu.php:2\n';
		writeFileSync(pot, phpReference + entries);
		assert.throws(
			() => verifyTranslationSources({ root: directory }),
			/POT is missing JavaScript references/
		);

		writeFileSync(pot, phpReference + '#: src/page.js:1\n' + entries);
		assert.equal(
			verifyTranslationSources({ root: directory }).sourceMessages,
			2
		);
	} finally {
		rmSync(directory, { recursive: true, force: true });
	}
});

test('WOO-014 release gate fails when a new UI button lacks a POT entry', () => {
	const directory = mkdtempSync(join(tmpdir(), 'moda-woo014-source-'));
	try {
		cpSync(join(repository, 'src'), join(directory, 'src'), {
			recursive: true,
		});
		cpSync(join(repository, 'includes'), join(directory, 'includes'), {
			recursive: true,
		});
		mkdirSync(join(directory, 'languages'));
		cpSync(
			join(repository, 'languages/moda-interact.pot'),
			join(directory, 'languages/moda-interact.pot')
		);
		cpSync(
			join(repository, 'moda-interact.php'),
			join(directory, 'moda-interact.php')
		);
		const entry = join(directory, 'src/page.js');
		writeFileSync(
			entry,
			`${readFileSync(entry, 'utf8')}\n__('New translation-required button', 'moda-interact');\n`
		);
		assert.throws(
			() => verifyTranslationSources({ root: directory }),
			/POT differs from PHP\/React gettext literals/
		);
	} finally {
		rmSync(directory, { recursive: true, force: true });
	}
});
