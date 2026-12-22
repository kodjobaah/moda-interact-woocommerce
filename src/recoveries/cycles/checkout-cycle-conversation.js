import { createElement, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { ConversationMessage } from '../detail/conversation/conversation-message';
import { detailMessagesDisplay } from '../detail/recovery-detail-presentation';
import { CyclePageContent } from './cycle-page-content';
import { cycleDetailClient, useCyclePage } from './use-cycle-page';

function ConversationPage({ id, timeZone }) {
	const page = useCyclePage(cycleDetailClient.messages, id, {
		window: 'latest',
	});
	const messages = detailMessagesDisplay(page.data?.items ?? [], timeZone);
	return createElement(
		CyclePageContent,
		{
			page,
			emptyMessage: __('No conversation recorded.', 'moda-interact'),
		},
		createElement(
			'ol',
			{ className: 'moda-recovery-detail__messages' },
			...messages.map((message) =>
				createElement(ConversationMessage, { key: message.id, message })
			)
		)
	);
}

export function CheckoutCycleConversation({ id, timeZone }) {
	const [open, setOpen] = useState(false);
	return createElement(
		'details',
		{ onToggle: (event) => setOpen(event.currentTarget.open) },
		createElement('summary', null, __('Conversation', 'moda-interact')),
		open && createElement(ConversationPage, { id, timeZone })
	);
}
