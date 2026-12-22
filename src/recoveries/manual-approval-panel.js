import apiFetch from '@wordpress/api-fetch';
import {
	createElement,
	Fragment,
	useEffect,
	useState,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { CheckoutCycleHistory } from './cycles/checkout-cycle-history';
import { checkoutCycleLabel } from './cycles/checkout-cycle-card';

const path = '/moda-interact/v1/merchant/recoveries/manual-approval';

export function sendRecoveryApproval(recoveryIds) {
	return apiFetch({ path, method: 'POST', data: { recoveryIds } });
}

function checkoutAmount(item) {
	if (item.amount === null || !item.currency) {
		return __('Unavailable', 'moda-interact');
	}
	try {
		return new Intl.NumberFormat(undefined, {
			style: 'currency',
			currency: item.currency,
		}).format(item.amount);
	} catch {
		return __('Unavailable', 'moda-interact');
	}
}

export function ApprovalCustomer({ customer }) {
	return createElement(
		Fragment,
		null,
		createElement(
			'strong',
			{ className: 'moda-recoveries__approval-customer', dir: 'auto' },
			customer?.displayName || __('Guest', 'moda-interact')
		),
		customer?.email &&
			createElement(
				'span',
				{ className: 'moda-recoveries__approval-contact', dir: 'auto' },
				customer.email
			),
		customer?.phone &&
			createElement(
				'span',
				{ className: 'moda-recoveries__approval-contact', dir: 'ltr' },
				customer.phone
			)
	);
}

export function ManualApprovalPanel({ refreshVersion = 0, timeZone = null } = {}) {
	const [page, setPage] = useState(1);
	const [result, setResult] = useState(null);
	const [selected, setSelected] = useState([]);
	const [saving, setSaving] = useState(false);
	const [loading, setLoading] = useState(true);
	const [revision, setRevision] = useState(0);
	const [notice, setNotice] = useState(null);
	const [loadFailed, setLoadFailed] = useState(false);

	const busy = loading || saving;
	const refresh = () => setRevision((current) => current + 1);

	useEffect(() => {
		const abort = new AbortController();
		setLoading(true);
		setLoadFailed(false);
		apiFetch({ path: path + '?page=' + page, signal: abort.signal })
			.then((data) => {
				if (abort.signal.aborted) return;
				setResult(data);
				setSelected((prior) =>
					prior.filter((id) =>
						data.items.some((item) => item.id === id)
					)
				);
			})
			.catch(() => {
				if (abort.signal.aborted) return;
				setResult(null);
				setLoadFailed(true);
			})
			.finally(() => {
				if (!abort.signal.aborted) setLoading(false);
			});
		return () => abort.abort();
	}, [page, revision, refreshVersion]);

	async function save(action) {
		if (busy) return;
		setSaving(true);
		setNotice(null);
		try {
			await action();
			setNotice(true);
		} catch {
			setNotice(false);
		} finally {
			setLoading(true);
			refresh();
			setSaving(false);
		}
	}

	function changePage(targetPage) {
		setLoading(true);
		setSelected([]);
		setPage(targetPage);
	}

	return createElement(
		'section',
		{
			className: 'moda-recoveries__panel moda-recoveries__approvals',
			'aria-labelledby': 'moda-recoveries-approvals-heading',
			'aria-busy': busy,
		},
		createElement(
			'div',
			{
				className:
					'moda-recoveries__results-heading moda-recoveries__approval-heading',
			},
			createElement(
				'div',
				null,
				createElement(
					'h2',
					{ id: 'moda-recoveries-approvals-heading' },
					__('Awaiting approval', 'moda-interact')
				),
				createElement(
					'p',
					null,
					__(
						'Choose which checkouts to contact. Each approval allows only the first message.',
						'moda-interact'
					)
				)
			),
			result &&
				createElement(
					'button',
					{
						type: 'button',
						className: 'button',
						disabled: busy,
						onClick: () =>
							save(() =>
								apiFetch({
									path,
									method: 'PUT',
									data: { enabled: !result.enabled },
								})
							),
					},
					result.enabled
						? __('Allow automatic outreach', 'moda-interact')
						: __('Require approval before sending', 'moda-interact')
				)
		),
		notice !== null &&
			createElement(
				'p',
				{
					className: 'moda-recoveries__approval-notice',
					role: notice ? 'status' : 'alert',
				},
				notice
					? __('Saved.', 'moda-interact')
					: __(
							'The change could not be saved. Refresh and try again.',
							'moda-interact'
						)
			),
		loadFailed &&
			createElement(
				'div',
				{ className: 'moda-recoveries__state' },
				createElement(
					'p',
					{ role: 'alert' },
					__('Recoveries could not be loaded.', 'moda-interact')
				),
				createElement(
					'button',
					{
						type: 'button',
						className: 'button',
						onClick: refresh,
					},
					__('Retry', 'moda-interact')
				)
			),
		loading &&
			!result &&
			createElement('div', {
				className: 'moda-recoveries__skeleton',
				'aria-hidden': true,
			}),
		result?.items.length === 0 &&
			createElement(
				'div',
				{ className: 'moda-recoveries__state' },
				createElement(
					'p',
					null,
					__('No checkouts are awaiting approval.', 'moda-interact')
				)
			),
		result?.items.length > 0 &&
			createElement(
				'ul',
				{ className: 'moda-recoveries__rows' },
				result.items.map((item) =>
					createElement(
						'li',
						{
							key: item.id,
							className:
								'moda-recoveries__row moda-recoveries__approval-row',
						},
						createElement(
							'label',
							{ className: 'moda-recoveries__approval-select' },
							createElement('input', {
								type: 'checkbox',
								checked: selected.includes(item.id),
								disabled: busy,
								onChange: (event) => {
									const checked = event.target.checked;
									setSelected((prior) =>
										checked
											? [...prior, item.id]
											: prior.filter(
													(id) => id !== item.id
												)
									);
								},
							}),
							createElement(
								'span',
								{
									className:
										'moda-recoveries__approval-checkout',
								},
								createElement(ApprovalCustomer, {
									customer: item.customer,
								}),
								createElement(
									'strong',
									null,
									checkoutAmount(item)
								),
								createElement(
									'time',
									{ dateTime: item.detectedAt },
									new Date(item.detectedAt).toLocaleString()
								),
								item.titles.length > 0 &&
									createElement(
										'span',
										null,
										item.titles.join(', ')
									),
								Number.isSafeInteger(item.cycle) && item.cycle > 0 &&
									createElement('span', null, checkoutCycleLabel(item.cycle))
							)
						),
						createElement(
							'button',
							{
								type: 'button',
								className: 'button',
								disabled: busy,
								onClick: () =>
									save(() => sendRecoveryApproval([item.id])),
							},
							__('Send recovery', 'moda-interact')
						),
						Number.isSafeInteger(item.cycle) && item.cycle > 1 &&
							createElement(CheckoutCycleHistory, { id: item.id, timeZone })
					)
				)
			),
		result &&
			(result.items.length > 0 || page > 1 || result.hasNext) &&
			createElement(
				'div',
				{
					className:
						'moda-recoveries__pagination moda-recoveries__approval-footer',
				},
				result.items.length > 0 &&
					createElement(
						'button',
						{
							type: 'button',
							className: 'button button-primary',
							disabled: busy || selected.length === 0,
							onClick: () =>
								save(() => sendRecoveryApproval(selected)),
						},
						__('Send selected recoveries', 'moda-interact')
					),
				(page > 1 || result.hasNext) &&
					createElement(
						'div',
						{ className: 'moda-recoveries__approval-paging' },
						createElement(
							'button',
							{
								type: 'button',
								className: 'button',
								disabled: busy || page === 1,
								onClick: () => changePage(page - 1),
							},
							__('Previous', 'moda-interact')
						),
						createElement(
							'button',
							{
								type: 'button',
								className: 'button',
								disabled: busy || !result.hasNext,
								onClick: () => changePage(page + 1),
							},
							__('Next', 'moda-interact')
						)
					)
			)
	);
}
