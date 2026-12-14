import { createElement } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { KnowledgeSourceList } from './knowledge-source-list';
import { KnowledgeAddForms } from './knowledge-forms';
import { sourceCapacity } from './knowledge-display';

function knowledgeErrorMessage(status) {
	switch (status) {
		case 'UNAVAILABLE':
			return __(
				'This section is not yet available for WooCommerce.',
				'moda-interact'
			);
		case 'DENIED':
			return __(
				'You do not have permission to manage knowledge sources.',
				'moda-interact'
			);
		case 'SAVED_NEEDS_REFRESH':
			return __(
				'The changes were saved, but the knowledge sources could not be refreshed. Retry to load the latest list.',
				'moda-interact'
			);
		case 'VERIFY_REQUIRED':
			return __(
				'We could not confirm whether your knowledge source changes were saved. Refresh the list before trying again.',
				'moda-interact'
			);
		case 'CONFLICT':
			return __(
				'Knowledge sources changed elsewhere. Refresh to review them.',
				'moda-interact'
			);
		default:
			return __(
				'Knowledge sources could not be loaded. Try again later.',
				'moda-interact'
			);
	}
}

// The panel is embedded inside Recovery Settings > Store & assistant context.
export function MerchantKnowledgePanel({
	state = { status: 'IDLE', data: null },
	onRefresh = () => {},
	onAction = () => {},
	featurePreference,
}) {
	const { status, data } = state;
	const busy = status === 'LOADING' || status === 'SAVING';
	const ready = !!data && ['READY', 'LOADING', 'SAVING'].includes(status);
	const entitled = ready && data.planEntitled === true;
	const { configured, limit } = sourceCapacity(data);
	const count =
		Number.isSafeInteger(configured) && Number.isSafeInteger(limit)
			? sprintf(
					/* translators: 1: configured sources; 2: permitted sources. */
					__('%1$s of %2$s sources configured', 'moda-interact'),
					String(configured),
					String(limit)
				)
			: null;
	const permissions =
		!busy && ready && !state.needsRefresh ? (data?.permissions ?? {}) : {};
	return createElement(
		'details',
		{
			id: 'merchant-knowledge',
			className: 'moda-knowledge',
			'aria-labelledby': 'merchant-knowledge-title',
			'aria-busy': busy,
		},
		createElement(
			'summary',
			{ className: 'moda-knowledge__heading' },
			createElement(
				'strong',
				{ id: 'merchant-knowledge-title' },
				__('Merchant Knowledge', 'moda-interact')
			),
			entitled && count ? createElement('small', null, count) : null
		),
		createElement(
			'div',
			{ className: 'moda-knowledge__body' },
			featurePreference,
			entitled && data.merchantEnabled === false
				? createElement(
						'p',
						{ className: 'moda-knowledge__notice', role: 'status' },
						__(
							'Ingestion and retrieval are disabled until Merchant Knowledge is enabled. Configured sources are retained.',
							'moda-interact'
						)
					)
				: null,
			entitled && count
				? createElement(
						'div',
						{ className: 'moda-knowledge__capacity-row' },
						createElement(
							'p',
							{
								className: 'moda-knowledge__capacity',
								role: 'status',
							},
							count
						),
						!state.needsRefresh
							? createElement(
									'button',
									{
										type: 'button',
										className:
											'button moda-knowledge__manual-refresh',
										disabled: busy,
										onClick: onRefresh,
									},
									__('Refresh', 'moda-interact')
								)
							: null
					)
				: null,
			ready && !entitled
				? createElement(
						'p',
						{ role: 'status' },
						__(
							'Merchant Knowledge configuration is unavailable on the current plan.',
							'moda-interact'
						)
					)
				: null,
			busy
				? createElement(
						'p',
						{ role: 'status' },
						status === 'LOADING' || state.phase === 'HASHING'
							? __('Loading…', 'moda-interact')
							: __('Saving…', 'moda-interact')
					)
				: null,
			state.error
				? createElement(
						'p',
						{
							role: 'alert',
							className: 'moda-knowledge__status-error',
						},
						knowledgeErrorMessage(state.error)
					)
				: null,
			busy && ['upload', 'replaceSource'].includes(state.activeAction)
				? createElement(
						'button',
						{
							type: 'button',
							className: 'button',
							onClick: () => onAction('cancelUpload'),
						},
						__('Cancel upload', 'moda-interact')
					)
				: null,
			!ready && !busy
				? createElement(
						'p',
						{
							role: ['UNAVAILABLE', 'IDLE'].includes(status)
								? 'status'
								: 'alert',
						},
						status === 'IDLE'
							? __('Loading…', 'moda-interact')
							: knowledgeErrorMessage(status)
					)
				: null,
			entitled || status === 'UNAVAILABLE'
				? createElement(KnowledgeAddForms, {
						data: data ? { ...data, permissions } : {},
						busy,
						preserveUnavailable: status === 'UNAVAILABLE',
						onAction,
					})
				: null,
			entitled || status === 'UNAVAILABLE'
				? createElement(KnowledgeSourceList, {
						data: data ?? {},
						sources: entitled ? (data.sources ?? []) : [],
						permissions,
						busy,
						unavailable: status === 'UNAVAILABLE',
						onAction,
					})
				: null,
			state.needsRefresh ||
				['ERROR', 'CONFLICT', 'DENIED', 'UNAVAILABLE'].includes(status)
				? createElement(
						'button',
						{
							type: 'button',
							className: 'button',
							onClick: onRefresh,
						},
						__('Retry', 'moda-interact')
					)
				: null
		)
	);
}
