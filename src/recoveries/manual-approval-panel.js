import apiFetch from '@wordpress/api-fetch';
import { createElement, useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

const path = '/moda-interact/v1/merchant/recoveries/manual-approval';

export function sendRecoveryApproval(recoveryIds) {
	return apiFetch({ path, method: 'POST', data: { recoveryIds } });
}

export function ManualApprovalPanel() {
	const [page, setPage] = useState(1);
	const [result, setResult] = useState(null);
	const [selected, setSelected] = useState([]);
	const [busy, setBusy] = useState(false);
	const [revision, setRevision] = useState(0);
	const [notice, setNotice] = useState(null);
	const [loadFailed, setLoadFailed] = useState(false);

	useEffect(() => {
		const abort = new AbortController();
		apiFetch({ path: path + '?page=' + page, signal: abort.signal })
			.then((data) => {
				setLoadFailed(false);
				setResult(data);
				setSelected([]);
			})
			.catch(() => {
				if (!abort.signal.aborted) {
					setResult(null);
					setLoadFailed(true);
				}
			});
		return () => abort.abort();
	}, [page, revision]);

	async function change(method, data) {
		if (busy) return;
		setBusy(true);
		try {
			await apiFetch({ path, method, data });
			setNotice(true);
		} catch {
			setNotice(false);
		} finally {
			setRevision((prior) => prior + 1);
			setBusy(false);
		}
	}

	const amount = (item) => {
		if (item.amount === null || !item.currency)
			return __('Unavailable', 'moda-interact');
		try {
			return new Intl.NumberFormat(undefined, {
				style: 'currency',
				currency: item.currency,
			}).format(item.amount);
		} catch {
			return __('Unavailable', 'moda-interact');
		}
	};

	return createElement(
		'section',
		{ 'aria-busy': busy },
		createElement('h2', null, __('Awaiting approval', 'moda-interact')),
		loadFailed && createElement(
			'p',
			{ role: 'status' },
			__('Recoveries could not be loaded.', 'moda-interact'),
			' ',
			createElement('button', {
				type: 'button',
				onClick: () => setRevision((prior) => prior + 1),
			}, __('Retry', 'moda-interact'))
		),
		notice !== null &&
			createElement(
				'p',
				{ role: 'status' },
				notice
					? __('Saved.', 'moda-interact')
					: __(
							'The change could not be saved. Refresh and try again.',
							'moda-interact'
						)
			),
		result &&
			createElement(
				'div',
				null,
				createElement(
					'button',
					{
						type: 'button',
						disabled: busy,
						onClick: () =>
							change('PUT', { enabled: !result.enabled }),
					},
					result.enabled
						? __('Allow automatic outreach', 'moda-interact')
						: __('Require approval before sending', 'moda-interact')
				),
				createElement(
					'p',
					null,
					__(
						'Choose which checkouts to contact. Each approval allows only the first message.',
						'moda-interact'
					)
				),
				result.items.length === 0 &&
					createElement(
						'p',
						null,
						__(
							'No checkouts are awaiting approval.',
							'moda-interact'
						)
					),
				createElement(
					'ul',
					null,
					result.items.map((item) =>
						createElement(
							'li',
							{ key: item.id },
							createElement(
								'label',
								null,
								createElement('input', {
									type: 'checkbox',
									checked: selected.includes(item.id),
									disabled: busy,
									onChange: (event) =>
										setSelected((prior) =>
											event.target.checked
												? [...prior, item.id]
												: prior.filter(
														(id) => id !== item.id
													)
										),
								}),
								amount(item) +
									' · ' +
									new Date(item.detectedAt).toLocaleString()
							),
							item.titles.length > 0 &&
								createElement(
									'p',
									null,
									item.titles.join(', ')
								),
							createElement(
								'button',
								{
									type: 'button',
									disabled: busy,
									onClick: () =>
										change('POST', {
											recoveryIds: [item.id],
										}),
								},
								__('Send recovery', 'moda-interact')
							)
						)
					)
				),
				result.items.length > 0 &&
					createElement(
						'button',
						{
							type: 'button',
							disabled: busy || selected.length === 0,
							onClick: () =>
								change('POST', { recoveryIds: selected }),
						},
						__('Send selected recoveries', 'moda-interact')
					),
				page > 1 &&
					createElement(
						'button',
						{
							type: 'button',
							disabled: busy,
							onClick: () => setPage(page - 1),
						},
						__('Previous', 'moda-interact')
					),
				result.hasNext &&
					createElement(
						'button',
						{
							type: 'button',
							disabled: busy,
							onClick: () => setPage(page + 1),
						},
						__('Next', 'moda-interact')
					)
			)
	);
}
