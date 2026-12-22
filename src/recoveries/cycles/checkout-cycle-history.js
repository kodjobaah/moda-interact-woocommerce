import { createElement, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { CheckoutCycleCard } from './checkout-cycle-card';
import { CyclePageContent } from './cycle-page-content';
import { cycleDetailClient, useCyclePage } from './use-cycle-page';

function EarlierCyclePage({ id, timeZone }) {
	const page = useCyclePage(cycleDetailClient.cycles, id);
	return createElement(
		CyclePageContent,
		{
			page,
			emptyMessage: __('No earlier recovery cycles.', 'moda-interact'),
		},
		createElement(
			'ul',
			{ className: 'moda-recoveries__cycles' },
			...(page.data?.items ?? []).map((item) =>
				createElement(CheckoutCycleCard, {
					key: item.id,
					item,
					timeZone,
				})
			)
		)
	);
}

export function CheckoutCycleHistory({ id, timeZone }) {
	const [open, setOpen] = useState(false);
	return createElement(
		'details',
		{
			className: 'moda-recoveries__cycle-history',
			onToggle: (event) => {
				if (event.target === event.currentTarget)
					setOpen(event.currentTarget.open);
			},
		},
		createElement('summary', null, __('Earlier cycles', 'moda-interact')),
		open && createElement(EarlierCyclePage, { id, timeZone })
	);
}
