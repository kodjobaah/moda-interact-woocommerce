import { createElement } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { SupportMessageCard } from './support-message-card';

export function SupportThread({
	state,
	onRefresh,
	onPage,
	canRead,
	onView,
	onArchive,
	onTranslate,
}) {
	const { status, items, page, totalPages, view, archiveStatus } = state;
	const archived = view === 'archived';
	const updates = archived || view === 'updates';
	const heading = archived
		? __('Archived updates', 'moda-interact')
		: updates
			? __('System updates', 'moda-interact')
			: __('Support thread', 'moda-interact');
	let notice = null;
	if (status === 'UNAVAILABLE') {
		notice = __(
			'Support messages are not yet available for WooCommerce.',
			'moda-interact'
		);
	} else if (status === 'DENIED') {
		notice = __(
			'You do not have permission to view support messages.',
			'moda-interact'
		);
	} else if (status === 'LOADING') {
		notice = __('Loading…', 'moda-interact');
	} else if (status === 'ERROR') {
		notice = __('Support messages could not be loaded.', 'moda-interact');
	} else if (status === 'READY' && items.length === 0) {
		notice = archived
			? __('No archived updates yet.', 'moda-interact')
			: updates
				? __('No active system updates.', 'moda-interact')
				: __('No messages yet.', 'moda-interact');
	}
	return createElement(
		'section',
		{
			className: 'moda-support__panel',
			'aria-labelledby': 'moda-support-thread',
		},
		createElement(
			'div',
			{ className: 'moda-support__section-title' },
			createElement('h2', { id: 'moda-support-thread' }, heading),
			createElement(
				'button',
				{
					type: 'button',
					className: 'button-link moda-support__refresh',
					onClick: onRefresh,
					disabled: !canRead || status === 'LOADING',
				},
				__('Refresh', 'moda-interact')
			)
		),
		updates && canRead
			? createElement(
					'div',
					{ className: 'moda-support__actions' },
					createElement(
						'button',
						{
							type: 'button',
							className: 'button',
							onClick: () =>
								onView(archived ? 'updates' : 'archived'),
						},
						archived
							? __('Back to system updates', 'moda-interact')
							: __('Archived updates', 'moda-interact')
					),
					!archived &&
						onArchive &&
						status === 'READY' &&
						items.length > 0
						? createElement(
								'button',
								{
									type: 'button',
									className: 'button',
									onClick: onArchive,
									disabled: archiveStatus === 'ARCHIVING',
								},
								__('Archive read updates', 'moda-interact')
							)
						: null
				)
			: null,
		view === 'updates' && archiveStatus === 'ERROR'
			? createElement(
					'p',
					{ role: 'alert' },
					__(
						'Could not archive updates. Please try again.',
						'moda-interact'
					)
				)
			: null,
		notice
			? createElement(
					'p',
					{
						role: ['ERROR', 'DENIED'].includes(status)
							? 'alert'
							: 'status',
					},
					notice
				)
			: null,
		status === 'ERROR' && canRead
			? createElement(
					'button',
					{ className: 'button', type: 'button', onClick: onRefresh },
					__('Retry', 'moda-interact')
				)
			: null,
		status === 'READY' && items.length
			? createElement(
					'ol',
					{ className: 'moda-support__thread' },
					...items.map((message) =>
						createElement(SupportMessageCard, {
							key: message.id,
							message,
							onTranslate,
						})
					)
				)
			: null,
		status === 'READY' && totalPages > 1
			? createElement(
					'nav',
					{
						className: 'moda-support__pager',
						'aria-label': __('Support pages', 'moda-interact'),
					},
					createElement(
						'button',
						{
							type: 'button',
							className: 'button-link',
							disabled: page <= 1,
							onClick: () => onPage(page - 1),
						},
						updates
							? __('Newer', 'moda-interact')
							: __('Previous', 'moda-interact')
					),
					createElement(
						'span',
						null,
						sprintf(
							/* translators: 1: current page, 2: total number of support pages. */
							__('Page %1$s of %2$s', 'moda-interact'),
							page,
							totalPages
						)
					),
					createElement(
						'button',
						{
							type: 'button',
							className: 'button-link',
							disabled: page >= totalPages,
							onClick: () => onPage(page + 1),
						},
						updates
							? __('Older', 'moda-interact')
							: __('Next', 'moda-interact')
					)
				)
			: null
	);
}
