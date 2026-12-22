import { execFileSync, spawnSync } from 'node:child_process';
import { existsSync, readFileSync, readdirSync, writeFileSync } from 'node:fs';
import { resolve } from 'node:path';

const root = resolve(import.meta.dirname, '..');
const archive = 'moda-interact.zip';
const versionPattern = /^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)$/;
const usage = [
	'Usage: node scripts/release.mjs <patch|minor|major|X.Y.Z> ["Release notes"]',
	'       node scripts/release.mjs --resume',
	'Builds moda-interact.zip, pushes the release commit and tag, and publishes the ZIP on GitHub.',
].join('\n');

function capture(command, args, encoding = 'utf8') {
	return execFileSync(command, args, {
		cwd: root,
		encoding,
		maxBuffer: 32 * 1024 * 1024,
	});
}

function run(command, args) {
	execFileSync(command, args, { cwd: root, stdio: 'inherit' });
}

function git(...args) {
	return capture('git', args).trim();
}

function read(path) {
	return readFileSync(resolve(root, path), 'utf8');
}

function repositoryName(url) {
	const match = url.match(
		/^(?:https:\/\/github\.com\/|git@github\.com:|ssh:\/\/git@github\.com\/)([\w.-]+\/[\w.-]+?)(?:\.git)?\/?$/
	);
	if (!match) {
		throw new Error('The origin remote must point to a GitHub repository.');
	}
	return match[1];
}

function releaseVersion(current, target) {
	const parts = current.split('.').map(Number);
	const increments = ['major', 'minor', 'patch'];
	const index = increments.indexOf(target);
	if (index !== -1) {
		return parts
			.map((part, position) =>
				position < index ? part : position === index ? part + 1 : 0
			)
			.join('.');
	}

	if (versionPattern.test(target)) {
		const difference = target
			.split('.')
			.map((part, position) => Number(part) - parts[position])
			.find((part) => part !== 0);
		if (difference > 0) {
			return target;
		}
	}
	throw new Error('Choose patch, minor, major, or a higher X.Y.Z version.');
}

function assertReleaseInputsClean() {
	const tracked = git('status', '--short', '--untracked-files=no');
	const untracked = git(
		'ls-files',
		'--others',
		'--exclude-standard',
		'--',
		'assets',
		'includes',
		'languages',
		'scripts',
		'src',
		':(exclude)scripts/release.mjs'
	);
	if (tracked || untracked) {
		throw new Error(
			'Commit the plugin changes you want to release first.\n' +
				[tracked, untracked].filter(Boolean).join('\n')
		);
	}
}

function replaceHeader(file, contents, pattern, version) {
	if (!pattern.test(contents)) {
		throw new Error(`Expected version header is missing from ${file}.`);
	}
	return contents.replace(
		pattern,
		(_, prefix, suffix) => prefix + version + suffix
	);
}

function prepareVersionFiles(current, version, notes) {
	const translations = readdirSync(resolve(root, 'languages'))
		.filter((file) => /^moda-interact(?:-[\w-]+)?\.pot?$/.test(file))
		.map((file) => `languages/${file}`);
	const paths = [
		'package.json',
		'package-lock.json',
		'moda-interact.php',
		'readme.txt',
		'CHANGELOG.md',
		...translations,
	];
	const originals = new Map(paths.map((file) => [file, read(file)]));
	const previous = current.replaceAll('.', '\\.');
	const plugin = replaceHeader(
		'moda-interact.php',
		originals.get('moda-interact.php'),
		new RegExp(`^([ \\t]*\\* Version: )${previous}([ \\t]*)$`, 'm'),
		version
	);
	const readme = replaceHeader(
		'readme.txt',
		originals.get('readme.txt'),
		new RegExp(`^(Stable tag: )${previous}([ \\t]*)$`, 'm'),
		version
	);
	const changelog = originals.get('CHANGELOG.md');
	if (
		!/^== Changelog ==$/m.test(readme) ||
		!/^# Changelog$/m.test(changelog)
	) {
		throw new Error('Expected changelog headings are missing.');
	}
	const updates = new Map([
		['moda-interact.php', plugin],
		[
			'readme.txt',
			readme.replace(
				/^== Changelog ==$/m,
				() => `== Changelog ==\n\n= ${version} =\n* ${notes}`
			),
		],
		[
			'CHANGELOG.md',
			changelog.replace(
				/^# Changelog$/m,
				() => `# Changelog\n\n## ${version}\n\n- ${notes}`
			),
		],
		...translations.map((file) => [
			file,
			replaceHeader(
				file,
				originals.get(file),
				/^("Project-Id-Version: Moda Interact )[\d.]+(\\n")$/m,
				version
			),
		]),
	]);
	return { paths, originals, updates };
}

function remoteTag(ref) {
	return git('ls-remote', '--refs', '--tags', 'origin', ref).split(
		/\s+/,
		1
	)[0];
}

function githubRelease(repo, tag) {
	const result = spawnSync(
		'gh',
		[
			'release',
			'view',
			tag,
			'--repo',
			repo,
			'--json',
			'isDraft,assets,url',
		],
		{
			cwd: root,
			encoding: 'utf8',
		}
	);
	if (result.error) throw result.error;
	if (result.status === 0) return JSON.parse(result.stdout);
	if (/^release not found$/i.test(result.stderr.trim())) return null;
	throw new Error(
		result.stderr.trim() || `Could not read GitHub release ${tag}.`
	);
}

function publish(repo, tag, notes) {
	const release = githubRelease(repo, tag);
	const zip = release?.assets.find((asset) => asset.name === archive);
	if (!release) {
		const args = [
			'release',
			'create',
			tag,
			archive,
			'--repo',
			repo,
			'--verify-tag',
			'--title',
			`Moda Interact ${tag}`,
			'--generate-notes',
		];
		if (notes) args.push('--notes', notes);
		run('gh', args);
	} else if (release.isDraft) {
		if (!zip) {
			run('gh', ['release', 'upload', tag, archive, '--repo', repo]);
		} else {
			const uploaded = capture(
				'gh',
				[
					'release',
					'download',
					tag,
					'--repo',
					repo,
					'--pattern',
					archive,
					'--output',
					'-',
				],
				null
			);
			if (!uploaded.equals(readFileSync(resolve(root, archive)))) {
				throw new Error(
					`Draft ${tag} already contains a different ${archive}. Review it on GitHub.`
				);
			}
		}
		run('gh', ['release', 'edit', tag, '--repo', repo, '--draft=false']);
	} else if (!zip) {
		throw new Error(
			`Published release ${tag} is missing ${archive}. Review it on GitHub.`
		);
	}
	console.log(
		`Install ZIP: https://github.com/${repo}/releases/download/${tag}/${archive}`
	);
}

function release(target, notes) {
	assertReleaseInputsClean();
	const branch = git('symbolic-ref', '--short', 'HEAD');
	const repo = repositoryName(git('remote', 'get-url', 'origin'));
	if (repositoryName(git('remote', 'get-url', '--push', 'origin')) !== repo) {
		throw new Error('Origin must fetch and push to the same repository.');
	}
	run('gh', ['auth', 'status', '--hostname', 'github.com']);
	const current = JSON.parse(read('package.json')).version;
	if (!versionPattern.test(current))
		throw new Error(`Unsupported package version: ${current}`);
	const resume = target === '--resume';
	const version = resume ? current : releaseVersion(current, target);
	const tag = `v${version}`;
	const tagRef = `refs/tags/${tag}`;
	const pushedTag = remoteTag(tagRef);
	const head = git('rev-parse', 'HEAD');

	if (!resume) {
		if (pushedTag || git('tag', '--list', tag)) {
			throw new Error(
				`Tag ${tag} already exists. Choose the next version.`
			);
		}
		run('git', [
			'push',
			'--dry-run',
			'origin',
			`HEAD:refs/heads/${branch}`,
		]);
		const changelogNotes =
			notes ||
			`See the [GitHub release notes](https://github.com/${repo}/releases/tag/${tag}).`;
		const { paths, originals, updates } = prepareVersionFiles(
			current,
			version,
			changelogNotes
		);

		try {
			run('npm', [
				'version',
				version,
				'--no-git-tag-version',
				'--ignore-scripts',
			]);
			for (const [file, text] of updates)
				writeFileSync(resolve(root, file), text);
			if (!existsSync(resolve(root, 'node_modules/.bin/wp-scripts'))) {
				run('npm', ['ci']);
			}
			run('npm', ['run', 'package:production']);
			run('git', ['diff', '--check', 'HEAD', '--', ...paths]);
			run('git', [
				'commit',
				'--only',
				'-m',
				`Release Moda Interact ${tag}`,
				'--',
				...paths,
			]);
		} catch (error) {
			if (git('rev-parse', 'HEAD') === head) {
				for (const [file, text] of originals)
					writeFileSync(resolve(root, file), text);
			}
			throw error;
		}
		run('git', ['tag', '-a', tag, '-m', `Moda Interact ${tag}`]);
	}

	if (git('rev-parse', `${tagRef}^{commit}`) !== git('rev-parse', 'HEAD')) {
		throw new Error(`Check out the release commit at ${tag} to resume.`);
	}
	const archivedPlugin = capture('unzip', [
		'-p',
		archive,
		'moda-interact/moda-interact.php',
	]);
	const archivedVersion = archivedPlugin.match(
		/^[ \t]*\* Version: ([\d.]+)[ \t]*$/m
	)?.[1];
	if (archivedVersion !== version) {
		throw new Error(
			`Run npm run package:production to rebuild ${archive} for ${tag}.`
		);
	}
	const localTag = git('rev-parse', tagRef);
	if (pushedTag && pushedTag !== localTag) {
		throw new Error(`The local and remote ${tag} tags differ.`);
	}
	try {
		if (!pushedTag) {
			run('git', [
				'push',
				'--atomic',
				'origin',
				`HEAD:refs/heads/${branch}`,
				`${tagRef}:${tagRef}`,
			]);
		}
		publish(repo, tag, notes);
	} catch (error) {
		console.error(
			`After resolving the issue, run: node scripts/release.mjs --resume`
		);
		throw error;
	}
}

const [target, notes = '', ...extra] = process.argv.slice(2);
if (target === '--help' || !target) {
	console.log(usage);
	process.exitCode = target ? 0 : 1;
} else {
	try {
		if (extra.length) throw new Error(usage);
		release(target, notes.trim().replace(/\s+/g, ' '));
	} catch (error) {
		console.error(error.message);
		process.exitCode = 1;
	}
}
