import { createElement } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { USAGE_KINDS } from './usage-history-controller';
import { CREDIT_FILTERS } from './usage-history-client';
import { usageChargeLabel } from './usage-history-results';
import { usageFormatters } from './usage-history-format';

const PERIOD_VIEW = [
	['all', __('Lifetime usage', 'moda-interact')],
	['current', __('Current usage', 'moda-interact')],
	['past', __('Past paid usage', 'moda-interact')],
];

export function UsageHistoryToolbar({ history, locale }) {
	const { state } = history;
	const { formatDate } = usageFormatters(locale);
	const busy = state.status === 'LOADING';
	const past = state.view === 'past';
	const periods = state.data?.periodPage?.items ?? [];
	// The API automatically selects the first historical period when periodId is empty.
	// Reflect that selection instead of presenting an empty placeholder.
	const effectivePeriodId =
		state.periodId || state.data?.usagePagination?.billId || '';
	const selectedPeriodId = periods.some(
		(period) => period.id === effectivePeriodId
	)
		? effectivePeriodId
		: '';
	return createElement(
		'div',
		{ className: 'moda-usage__controls' },
		createElement(
			'nav',
			{
				className: 'moda-usage__tabs',
				'aria-label': __('Usage history', 'moda-interact'),
			},
			...PERIOD_VIEW.filter(
				([view]) => state.chargeSource !== undefined || view !== 'all'
			).map(([view, label]) =>
				createElement(
					'button',
					{
						key: view,
						type: 'button',
						className: view === state.view ? 'is-active' : '',
						'aria-current':
							state.view === view ? 'page' : undefined,
						disabled: busy,
						onClick: () => history.setView(view),
					},
					label
				)
			)
		),
		createElement(
			'div',
			{
				className: past
					? 'moda-usage__filters'
					: 'moda-usage__filters moda-usage__filters--current',
			},
			past
				? createElement(
						'label',
						null,
						__('Billing period', 'moda-interact'),
						createElement(
							'select',
							{
								value: selectedPeriodId,
								disabled: busy || !periods.length,
								onChange: (event) =>
									history.setPeriod(event.target.value),
							},
							createElement(
								'option',
								{ value: '' },
								__('Select a period', 'moda-interact')
							),
							...periods.map((period) =>
								createElement(
									'option',
									{
										key: period.id,
										value: period.id,
									},
									`${formatDate(period.periodStart)} — ${formatDate(period.periodEnd)}`
								)
							)
						)
					)
				: null,
			state.chargeSource !== undefined
				? createElement(
						'label',
						null,
						__('Charged against', 'moda-interact'),
						createElement(
							'select',
							{
								value: state.chargeSource,
								disabled: busy,
								onChange: (event) =>
									history.setChargeSource(event.target.value),
							},
							...CREDIT_FILTERS.map((source) =>
								createElement(
									'option',
									{ key: source, value: source },
									source === 'ALL'
										? __(
												'All credit sources',
												'moda-interact'
											)
										: usageChargeLabel(source)
								)
							)
						)
					)
				: createElement(
						'label',
						null,
						__('Event type', 'moda-interact'),
						createElement(
							'select',
							{
								value: state.kind,
								disabled: busy,
								onChange: (event) =>
									history.setKind(event.target.value),
							},
							...USAGE_KINDS.map((kind) =>
								createElement(
									'option',
									{
										key: kind,
										value: kind,
									},
									kind === 'ALL'
										? __('All events', 'moda-interact')
										: __(
												'Recovery conversation',
												'moda-interact'
											)
								)
							)
						)
					),
			createElement(
				'label',
				null,
				__('Rows per page', 'moda-interact'),
				createElement(
					'select',
					{
						value: state.pageSize,
						disabled: busy,
						onChange: (event) =>
							history.setPageSize(Number(event.target.value)),
					},
					...[10, 25, 50, 100].map((size) =>
						createElement(
							'option',
							{
								key: size,
								value: size,
							},
							String(size)
						)
					)
				)
			)
		),
		past &&
			(state.data?.periodPage?.previousCursor ||
				state.data?.periodPage?.nextCursor)
			? createElement(
					'nav',
					{
						className: 'moda-usage__period-paging',
						'aria-label': __('Billing periods', 'moda-interact'),
					},
					...[
						[
							state.data.periodPage.previousCursor,
							__('Previous', 'moda-interact'),
						],
						[
							state.data.periodPage.nextCursor,
							__('Next', 'moda-interact'),
						],
					].map(([cursor, label], index) =>
						createElement(
							'button',
							{
								key: index,
								type: 'button',
								className: 'button',
								disabled: busy || !cursor,
								onClick: () => history.setPeriodCursor(cursor),
							},
							label
						)
					)
				)
			: null
	);
}
