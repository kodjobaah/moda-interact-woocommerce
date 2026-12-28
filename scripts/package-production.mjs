import assert from 'node:assert/strict';
import { execFileSync, spawnSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import {
	existsSync,
	mkdtempSync,
	readFileSync,
	renameSync,
	rmSync,
} from 'node:fs';
import { resolve } from 'node:path';
import { verifyReleaseAssets } from './i18n/release-assets.mjs';

const repository = resolve(import.meta.dirname, '..');
const wordpressOrg = process.argv.includes('--wordpress-org');
const archiveRoot = wordpressOrg ? 'modainteract' : 'moda-interact';
const archiveName = `${archiveRoot}.zip`;
const archivePath = resolve(repository, archiveName);
const productionOrigin = 'https://api.modainteract.com';

function capture(program, args) {
	return execFileSync(program, args, {
		cwd: repository,
		encoding: 'utf8',
		maxBuffer: 16 * 1024 * 1024,
	});
}

function run(program, args) {
	const result = spawnSync(program, args, {
		cwd: repository,
		stdio: 'inherit',
	});
	if (result.error) {
		throw result.error;
	}
	if (result.status !== 0) {
		throw new Error(
			`${program} ${args.join(' ')} exited with ${result.status}`
		);
	}
}

function createArchive() {
	if (!wordpressOrg) {
		run('wp-scripts', ['plugin-zip']);
		return;
	}

	// wp-scripts always writes the npm package's ZIP filename.
	const npmArchive = resolve(repository, 'moda-interact.zip');
	const staging = mkdtempSync(resolve(repository, '.wordpress-package-'));
	const savedArchive = resolve(staging, 'moda-interact.zip');
	try {
		if (existsSync(npmArchive)) {
			renameSync(npmArchive, savedArchive);
		}
		run('wp-scripts', ['plugin-zip', `--root-folder=${archiveRoot}`]);
		renameSync(npmArchive, archivePath);
	} finally {
		if (existsSync(savedArchive)) {
			renameSync(savedArchive, npmArchive);
		}
		rmSync(staging, { recursive: true });
	}
}

function trackedSnapshot() {
	return createHash('sha256')
		.update(capture('git', ['diff', '--binary', 'HEAD', '--']))
		.digest('hex');
}

function readArchiveFile(path) {
	return capture('unzip', ['-p', archivePath, `${archiveRoot}/${path}`]);
}

function readArchiveBytes(path) {
	return execFileSync('unzip', ['-p', archivePath, path], {
		cwd: repository,
	});
}

function assertNoPattern(contents, pattern, description) {
	assert.doesNotMatch(contents, pattern, description);
}

function verifyPackage() {
	const packageJson = JSON.parse(
		readFileSync(resolve(repository, 'package.json'), 'utf8')
	);
	const packageLock = JSON.parse(
		readFileSync(resolve(repository, 'package-lock.json'), 'utf8')
	);
	const plugin = readFileSync(
		resolve(repository, 'moda-interact.php'),
		'utf8'
	);
	assert.match(plugin, /^ \* Text Domain: modainteract$/m);
	const changelog = readFileSync(resolve(repository, 'CHANGELOG.md'), 'utf8');
	const version = packageJson.version;
	assert.equal(
		packageLock.packages[''].version,
		version,
		'package-lock root version must match package.json'
	);
	assert.match(
		plugin,
		new RegExp(
			`^\\s*\\* Version: ${version.replaceAll('.', '\\.')}\\s*$`,
			'm'
		)
	);
	assert.equal(
		changelog.match(/^##\s+(\S+)/m)?.[1],
		version,
		'current changelog heading must match package version'
	);

	const entries = capture('unzip', ['-Z1', archivePath])
		.trim()
		.split('\n')
		.filter(Boolean);
	assert.ok(entries.length > 0, 'production archive must not be empty');
	assert.ok(
		entries.every((entry) => entry.startsWith(`${archiveRoot}/`)),
		`archive must contain exactly the ${archiveRoot}/ root`
	);
	assert.ok(entries.includes(`${archiveRoot}/moda-interact.php`));
	for (const required of [
		`${archiveRoot}/LICENSE`,
		`${archiveRoot}/composer.json`,
		`${archiveRoot}/readme.txt`,
		`${archiveRoot}/README.md`,
		`${archiveRoot}/CHANGELOG.md`,
		`${archiveRoot}/includes/Api/ModaApiConfiguration.php`,
		`${archiveRoot}/assets/js/checkout-consent-classic.js`,
		`${archiveRoot}/assets/js/checkout-consent-blocks-status.js`,
		`${archiveRoot}/assets/js/checkout-consent-choice.js`,
		`${archiveRoot}/build/index.js`,
		`${archiveRoot}/build/index.css`,
		`${archiveRoot}/build/index.asset.php`,
		`${archiveRoot}/build/checkout-outreach-choice.js`,
		`${archiveRoot}/build/checkout-outreach-choice.asset.php`,
		`${archiveRoot}/languages/modainteract.pot`,
		`${archiveRoot}/vendor/autoload.php`,
		`${archiveRoot}/vendor/composer/autoload_psr4.php`,
		`${archiveRoot}/vendor/composer/installed.json`,
	]) {
		assert.ok(
			entries.includes(required),
			`required package file missing: ${required}`
		);
	}
	assert.equal(
		readArchiveFile('LICENSE'),
		readFileSync(resolve(repository, 'LICENSE'), 'utf8'),
		'the production archive must contain the complete plugin license'
	);

	// Keep the customer-facing checkout entrypoint small even though the
	// merchant admin has a larger webpack performance budget.
	const checkoutEntrypointBytes =
		readArchiveBytes(`${archiveRoot}/build/checkout-outreach-choice.js`)
			.length +
		readArchiveBytes(
			`${archiveRoot}/build/checkout-outreach-choice.asset.php`
		).length;
	assert.ok(
		checkoutEntrypointBytes <= 16 * 1024,
		`Checkout outreach entrypoint exceeds 16 KiB: ${checkoutEntrypointBytes} bytes`
	);

	const prohibitedPath =
		/(?:^|\/)(?:\.git|\.github|node_modules|src|tests|coverage|logs?|cache|__pycache__|vendor\/bin)(?:\/|$)|(?:^|\/)\.env[^/]*(?:$|\/)|\.DS_Store$|\.map$|\.wp-env[^/]*$|phpunit\.xml/i;
	assert.ok(
		!entries.some((entry) => prohibitedPath.test(entry)),
		'archive contains a prohibited development, cache, source-map or test path'
	);

	const productionPackages = JSON.parse(
		readArchiveFile('vendor/composer/installed.json')
	);
	const installedPackages = Array.isArray(productionPackages)
		? productionPackages
		: (productionPackages.packages ?? []);
	assert.ok(
		installedPackages.every(
			(entry) =>
				!/^(?:phpunit\/|sebastian\/|phar-io\/|myclabs\/deep-copy$)/.test(
					entry.name
				)
		),
		'Composer require-dev packages must not enter the archive'
	);
	assert.ok(
		!entries.some((entry) => entry.startsWith(`${archiveRoot}/vendor/bin/`)),
		'Composer vendor/bin must not enter the archive'
	);

	const release = verifyReleaseAssets({
		archiveRoot,
		entries,
		readPackagedAsset: readArchiveBytes,
		languagesDirectory: resolve(repository, 'languages'),
	});
	assert.equal(release.languages, 20);
	assert.equal(release.assets, 38);
	assert.match(
		readArchiveFile('build/index.asset.php'),
		/['"]wp-i18n['"]/,
		'bundled React asset must declare its WordPress i18n dependency'
	);
	const pot = readArchiveFile('languages/modainteract.pot');
	assert.match(pot, /X-Domain: modainteract/);
	assert.match(pot, /Moda Interact/);
	assertNoPattern(
		pot,
		/Woo Plugin Setup|psealock|woo-plugin-setup/i,
		'translation template retains scaffold identity'
	);
	assert.match(
		pot,
		/^"Report-Msgid-Bugs-To:[ \t]*\\n"$/m,
		'translation template must not invent a support destination'
	);
	assertNoPattern(
		pot,
		/ARCH-\d+-[A-Z0-9-]+/,
		'translation template contains an internal architecture task identifier'
	);

	const readme = readArchiveFile('readme.txt');
	assert.equal(
		readme.match(/^Stable tag:[ \t]*(\S+)$/m)?.[1],
		version,
		'readme stable tag must match package version'
	);
	assert.match(readme, /== External services ==/);
	assert.match(readme, /https:\/\/api\.modainteract\.com/);
	assert.match(readme, /site URL/i);
	assert.match(readme, /installation identity/i);
	assertNoPattern(
		readme,
		/(?:privacy|terms)(?:-of-service)?\s*(?:URL|link)|(?:billing|recovery|coupon|messaging)\s+(?:is available|is supported|is included|features are available)/i,
		'readme invents a legal-policy URL or advertises an unimplemented capability'
	);

	const runtimePaths = entries.filter(
		(entry) =>
			entry.startsWith(`${archiveRoot}/includes/`) ||
			entry.startsWith(`${archiveRoot}/assets/js/`) ||
			entry === `${archiveRoot}/moda-interact.php` ||
			(entry.startsWith(`${archiveRoot}/build/`) &&
				/\.(?:js|css)$/.test(entry))
	);
	const runtime = runtimePaths.map((path) => [
		path,
		capture('unzip', ['-p', archivePath, path]),
	]);
	const runtimePhp = runtime.filter(([path]) => path.endsWith('.php'));
	const runtimeJavaScript = runtime.filter(([path]) => path.endsWith('.js'));
	const runtimeText = runtime.map(([, contents]) => contents).join('\n');
	assert.equal(
		runtimePhp
			.filter(([, contents]) => contents.includes(productionOrigin))
			.map(([path]) => path)
			.join(','),
		`${archiveRoot}/includes/Api/ModaApiConfiguration.php`,
		'production API origin must be owned by the PHP API configuration only'
	);
	assert.match(
		readArchiveFile('includes/Api/ModaApiConfiguration.php'),
		/https:\/\/api\.modainteract\.com/
	);
	assertNoPattern(
		runtimeText,
		/api-test\.modainteract\.com|https?:\/\/(?:localhost|127\.0\.0\.1|host\.docker\.internal)(?::\d+)?/i,
		'runtime contains a test or local API origin'
	);
	assertNoPattern(
		runtime
			.filter(([path]) => path.endsWith('.js'))
			.map(([, contents]) => contents)
			.join('\n'),
		/api\.modainteract\.com|api-test\.modainteract\.com|bootstrapSecret|installationCredential|Bearer\s+[A-Za-z0-9_-]{20,}/i,
		'browser runtime contains a Moda endpoint or credential material'
	);
	assertNoPattern(
		runtimeText,
		/-----BEGIN (?:RSA |EC |OPENSSH )?PRIVATE KEY-----|GOCSPX-[A-Za-z0-9_-]{16,}|gh[pousr]_[A-Za-z0-9]{20,}|sk_(?:live|test)_[A-Za-z0-9]{12,}/,
		'runtime contains a recognized secret or private key'
	);
	assertNoPattern(
		runtimeText,
		/https?:\/\/[^\s"'`)]+\.(?:js|css|woff2?|ttf|eot)(?:[?#][^\s"'`)]*)?/i,
		'runtime references a remotely hosted executable asset'
	);
	assert.ok(runtimePhp.length > 0 && runtimeJavaScript.length > 0);

	capture('unzip', ['-tq', archivePath]);
	return { entries, version, release };
}

const trackedBefore = trackedSnapshot();
run('npm', ['run', 'build']);
run('npm', ['run', 'i18n:verify:20']);
run('composer', [
	'install',
	'--no-dev',
	'--no-interaction',
	'--classmap-authoritative',
]);
createArchive();
const { entries, version, release } = verifyPackage();
assert.equal(
	trackedSnapshot(),
	trackedBefore,
	'production packaging changed tracked repository files'
);
const digest = createHash('sha256')
	.update(readFileSync(archivePath))
	.digest('hex');
process.stdout.write(
	`WOO-014 release manifest: ${release.messages} messages; ${release.languages}/20 languages; ${release.assets} compiled assets; ${release.manifest.map((entry) => `${entry.locale}:${entry.sourceMessages}`).join(' ')}.\n`
);
process.stdout.write(
	`Production package verified: ${archiveName} (${version}, ${entries.length} entries, SHA-256 ${digest}).\n`
);
