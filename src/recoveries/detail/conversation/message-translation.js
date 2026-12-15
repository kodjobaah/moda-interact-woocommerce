import { createElement, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

const languages =
	'ar cs da de el en es fi fr he hi hu id it ja ko nb nl pl pt ro ru sk sv th tr uk vi zh-CN zh-TW'.split(
		' '
	);

function supportedLocale(locale) {
	const normalized = locale?.replaceAll('_', '-').toLowerCase() ?? '';
	if (normalized.startsWith('zh'))
		return /(?:TW|HK|Hant)/i.test(normalized) ? 'zh-TW' : 'zh-CN';
	const base = normalized.split('-')[0];
	if (base === 'no') return 'nb';
	return languages.includes(base) ? base : null;
}

export function merchantTranslationLanguage() {
	return supportedLocale(globalThis.document?.documentElement.lang) ?? 'en';
}

export function isMessageInMerchantLanguage(language) {
	return supportedLocale(language) === merchantTranslationLanguage();
}

export function MessageTranslation({
	text,
	suggestedLanguage,
	translate,
	onUse,
	disabled,
}) {
	const merchantLocale = globalThis.document?.documentElement.lang || 'en';
	const [selection, select] = useState('');
	const target =
		selection ||
		supportedLocale(suggestedLanguage) ||
		merchantTranslationLanguage();
	const labels = new Intl.DisplayNames(
		[merchantLocale.replaceAll('_', '-'), 'en'],
		{ type: 'language' }
	);
	const [busy, setBusy] = useState(false);
	const [preview, setPreview] = useState(null);
	const result =
		!busy && preview?.original === text && preview.target === target
			? preview.result
			: null;
	return createElement(
		'div',
		null,
		onUse
			? createElement(
					'label',
					null,
					__('Reply language', 'moda-interact'),
					createElement(
						'select',
						{
							value: target,
							disabled: busy || disabled,
							onChange: (event) => select(event.target.value),
						},
						languages.map((tag) =>
							createElement(
								'option',
								{ key: tag, value: tag },
								labels.of(tag) ?? tag
							)
						)
					)
				)
			: null,
		createElement(
			'button',
			{
				type: 'button',
				className: 'button',
				disabled:
					busy || disabled || !text.trim() || text.length > 4000,
				onClick: async () => {
					setBusy(true);
					try {
						const translated = await translate(text, target);
						setPreview({
							original: text,
							target,
							result: translated,
						});
					} catch {
						setPreview({
							original: text,
							target,
							result: { translated: false },
						});
					} finally {
						setBusy(false);
					}
				},
			},
			busy
				? __('Translating…', 'moda-interact')
				: sprintf(
						/* translators: %s is a language name. */
						__('Translate to %s', 'moda-interact'),
						labels.of(target) ?? target
					)
		),
		result?.translated === true &&
			typeof result.text === 'string' &&
			result.text
			? createElement(
					'div',
					null,
					createElement(
						'p',
						{ dir: 'auto', role: 'status' },
						result.text
					),
					onUse
						? createElement(
								'button',
								{
									type: 'button',
									className: 'button',
									disabled,
									onClick: () => onUse(result.text),
								},
								__('Use translation', 'moda-interact')
							)
						: null
				)
			: result
				? createElement(
						'p',
						{ role: 'status' },
						__(
							'Translation unavailable. The original text is still available.',
							'moda-interact'
						)
					)
				: null
	);
}
