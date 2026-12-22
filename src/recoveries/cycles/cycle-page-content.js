import { createElement, Fragment } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { DetailSectionState } from '../detail/states/detail-section-state';

export function CyclePageContent({ page, emptyMessage, children }) {
	if (page.state !== 'READY' || !page.data.items.length) {
		return createElement(
			Fragment,
			null,
			createElement(DetailSectionState, {
				state: page.state === 'READY' ? 'EMPTY' : page.state,
				emptyMessage,
			}),
			page.state === 'ERROR' &&
				createElement(
					'button',
					{
						type: 'button',
						className: 'button',
						onClick: page.retry,
					},
					__('Retry', 'moda-interact')
				)
		);
	}
	return createElement(
		Fragment,
		null,
		children,
		(page.data.previousCursor || page.data.nextCursor) &&
			createElement(
				'div',
				{ className: 'moda-recovery-detail__paging' },
				createElement(
					'button',
					{
						type: 'button',
						className: 'button',
						disabled: !page.data.previousCursor,
						onClick: () => page.go(page.data.previousCursor),
					},
					__('Previous', 'moda-interact')
				),
				createElement(
					'button',
					{
						type: 'button',
						className: 'button',
						disabled: !page.data.nextCursor,
						onClick: () => page.go(page.data.nextCursor),
					},
					__('Next', 'moda-interact')
				)
			)
	);
}
