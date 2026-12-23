import { createElement } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

function categoryName(value) {
	return value?.localizedDisplayName ?? __('Not selected', 'modainteract');
}

function stat(label, value) {
	return createElement(
		'div',
		{ className: 'moda-interact-recovery__profile-stat' },
		createElement('dt', null, label),
		createElement('dd', null, value)
	);
}

export function CategoryProfileSummary({ profile }) {
	return createElement(
		'div',
		{ className: 'moda-interact-recovery__profile' },
		createElement(
			'dl',
			{ className: 'moda-interact-recovery__profile-grid' },
			stat(
				__('Active category', 'modainteract'),
				categoryName(profile.activeCategory)
			),
			stat(
				__('Pending category', 'modainteract'),
				categoryName(profile.pendingCategory)
			),
			stat(
				__('Selection generation', 'modainteract'),
				String(profile.pendingSelectionGeneration)
			),
			stat(
				__('Active mapping count', 'modainteract'),
				String(profile.activeMappingIds.length)
			)
		),
		profile.pendingState === 'PENDING_PUBLICATION'
			? createElement(
					'p',
					{ className: 'moda-interact-message', role: 'status' },
					__(
						'A category change is pending publication.',
						'modainteract'
					)
				)
			: null,
		profile.pendingTemplate
			? createElement(
					'p',
					null,
					__('Pending prompt template:', 'modainteract'),
					' ',
					profile.pendingTemplate.displayName
				)
			: null
	);
}
