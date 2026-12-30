import { hasValidCancellationReason } from '../../api/recoveries-contract';
import { safeRecoveryMessageUrl } from './recovery-message-url';

const ID = /^[A-Za-z0-9_-]{1,191}$/;
const CURSOR = /^[A-Za-z0-9_-]{1,1024}$/;
const ISO = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/;
const DECIMAL = /^-?\d{1,40}(?:\.\d{1,30})?$/;
const STATUS = [
	'DETECTED',
	'MESSAGE_SENT',
	'ENGAGED',
	'COMPLETED',
	'EXPIRED',
	'CANCELLED',
];
const DIRECTION = ['INBOUND', 'OUTBOUND'];
const SENDER = ['CUSTOMER', 'AGENT', 'AUTOMATION', 'HUMAN'];
const DELIVERY = ['PENDING', 'SENT', 'DELIVERED', 'READ', 'FAILED'];
const CONTENT = ['TEXT', 'AUDIO', 'UNSUPPORTED'];
const MODERATION = [
	'PENDING',
	'ALLOW',
	'BLOCK',
	'REVIEW_REQUIRED',
	'RETRYABLE_ERROR',
];
const MODERATION_REASON = [
	null,
	'moderation_blocked',
	'moderation_review_required',
	'moderation_empty_input',
	'moderation_unavailable',
];
const TRANSCRIPTION = [
	'NOT_REQUIRED',
	'PENDING',
	'COMPLETED',
	'REJECTED',
	'FAILED',
];

export function validRecoveryId(value) {
	return typeof value === 'string' && ID.test(value);
}

export function validCursor(value) {
	return typeof value === 'string' && CURSOR.test(value);
}

function object(value, fields) {
	return (
		value !== null &&
		typeof value === 'object' &&
		!Array.isArray(value) &&
		Object.keys(value).sort().join(',') === [...fields].sort().join(',')
	);
}

function time(value) {
	return (
		typeof value === 'string' &&
		ISO.test(value) &&
		Number.isFinite(Date.parse(value)) &&
		new Date(value).toISOString() === value
	);
}

function nullableTime(value) {
	return value === null || time(value);
}

function text(value, max) {
	return value === null || (typeof value === 'string' && value.length <= max);
}

function valueDto(value) {
	return (
		object(value, ['amount', 'currency', 'incomplete']) &&
		(value.amount === null ||
			(typeof value.amount === 'string' && DECIMAL.test(value.amount))) &&
		(value.currency === null ||
			(typeof value.currency === 'string' &&
				/^[A-Z]{3}$/.test(value.currency))) &&
		value.incomplete === (value.amount === null || value.currency === null)
	);
}

function money(value) {
	return (
		object(value, ['amount', 'currency']) &&
		(value.amount === null ||
			(typeof value.amount === 'string' && DECIMAL.test(value.amount))) &&
		(value.currency === null ||
			(typeof value.currency === 'string' &&
				/^[A-Z]{3}$/.test(value.currency)))
	);
}

function basket(value) {
	return (
		object(value, ['items', 'recoveryTotal', 'unavailableReason']) &&
		money(value.recoveryTotal) &&
		[
			null,
			'missing_snapshot',
			'invalid_snapshot',
			'oversized_snapshot',
			'partial_snapshot',
		].includes(value.unavailableReason) &&
		Array.isArray(value.items) &&
		value.items.length <= 50 &&
		value.items.every(
			(item) =>
				object(item, [
					'title',
					'variantTitle',
					'quantity',
					'unitPrice',
					'lineTotal',
					'imageUrl',
				]) &&
				text(item.title, 255) &&
				text(item.variantTitle, 255) &&
				(item.quantity === null ||
					(Number.isSafeInteger(item.quantity) &&
						item.quantity > 0 &&
						item.quantity <= 1000000)) &&
				(item.unitPrice === null || money(item.unitPrice)) &&
				(item.lineTotal === null || money(item.lineTotal)) &&
				(item.imageUrl === null ||
					(typeof item.imageUrl === 'string' &&
						item.imageUrl.length <= 1024 &&
						/^https:\/\/[^\s/?#]+(?:[/?#][^\s]*)?$/.test(
							item.imageUrl
						)))
		)
	);
}

function conversation(value) {
	return (
		value === null ||
		(object(value, [
			'id',
			'controlMode',
			'controlRevision',
			'lastInboundAt',
			'windowExpiresAt',
			'followUp',
			...(value && Object.hasOwn(value, 'merchantReplyMaxLength')
				? ['merchantReplyMaxLength']
				: []),
		]) &&
			validRecoveryId(value.id) &&
			['AI', 'HUMAN'].includes(value.controlMode) &&
			Number.isSafeInteger(value.controlRevision) &&
			value.controlRevision >= 0 &&
			nullableTime(value.lastInboundAt) &&
			nullableTime(value.windowExpiresAt) &&
			(!Object.hasOwn(value, 'merchantReplyMaxLength') ||
				(Number.isSafeInteger(value.merchantReplyMaxLength) &&
					value.merchantReplyMaxLength >= 0 &&
					value.merchantReplyMaxLength <= 4000)) &&
			object(value.followUp, ['sequence2Used', 'initiatedBy']) &&
			typeof value.followUp.sequence2Used === 'boolean' &&
			[null, 'HUMAN', 'AGENT', 'AUTOMATION'].includes(
				value.followUp.initiatedBy
			))
	);
}

function summary(value) {
	if (
		!object(value, [
			'schemaVersion',
			'timeZone',
			'id',
			'status',
			'value',
			'customer',
			'hasConversation',
			'basket',
			'conversation',
			'humanMessagingAllowed',
			'humanMessagingStatus',
			'milestones',
			...(value && Object.hasOwn(value, 'cancellationReason')
				? ['cancellationReason']
				: []),
		]) ||
		!hasValidCancellationReason(value) ||
		value.schemaVersion !== 1 ||
		!validRecoveryId(value.id) ||
		!STATUS.includes(value.status) ||
		!valueDto(value.value) ||
		typeof value.timeZone !== 'string' ||
		!value.timeZone ||
		value.timeZone.length > 128 ||
		typeof value.hasConversation !== 'boolean' ||
		!basket(value.basket) ||
		!conversation(value.conversation) ||
		value.hasConversation !== (value.conversation !== null) ||
		typeof value.humanMessagingAllowed !== 'boolean' ||
		!['ACTIVE', 'SUSPENDED'].includes(value.humanMessagingStatus) ||
		value.humanMessagingAllowed !==
			(value.humanMessagingStatus === 'ACTIVE')
	) {
		return false;
	}
	const customer = value.customer;
	if (customer !== null) {
		const hasPhone = customer && Object.hasOwn(customer, 'phone');
		if (
			!object(customer, [
				'firstName',
				'lastName',
				'email',
				...(hasPhone ? ['phone'] : []),
			]) ||
			!text(customer.firstName, 80) ||
			!text(customer.lastName, 80) ||
			!text(customer.email, 320) ||
			(hasPhone &&
				customer.phone !== null &&
				(typeof customer.phone !== 'string' ||
					!/^\+[1-9][0-9]{6,14}$/.test(customer.phone)))
		) {
			return false;
		}
	}
	const m = value.milestones;
	return (
		object(m, [
			'detectedAt',
			'messageSentAt',
			'engagedAt',
			'completedAt',
			'expiredAt',
		]) &&
		time(m.detectedAt) &&
		nullableTime(m.messageSentAt) &&
		nullableTime(m.engagedAt) &&
		nullableTime(m.completedAt) &&
		nullableTime(m.expiredAt)
	);
}

function templatePreview(value) {
	return (
		object(value, [
			'headerText',
			'imageUrl',
			'body',
			'footer',
			'buttons',
		]) &&
		text(value.headerText, 32000) &&
		(value.imageUrl === null ||
			safeRecoveryMessageUrl(value.imageUrl, true)) &&
		typeof value.body === 'string' &&
		text(value.body, 32000) &&
		text(value.footer, 32000) &&
		Array.isArray(value.buttons) &&
		value.buttons.length <= 10 &&
		value.buttons.every(
			(button) =>
				object(button, ['label', 'url']) &&
				typeof button.label === 'string' &&
				text(button.label, 512) &&
				(button.url === null || safeRecoveryMessageUrl(button.url))
		)
	);
}

function deliveryPart(part, index) {
	return (
		object(part, [
			'ordinal',
			'state',
			'body',
			'imageUrl',
			'hasImage',
			'sentAt',
			'deliveredAt',
			'readAt',
		]) &&
		part.ordinal === index &&
		[
			'PREPARED',
			'ADMITTED',
			'ACKNOWLEDGED',
			'DELIVERED',
			'READ',
			'FAILED',
			'UNKNOWN',
			'CANCELLED',
		].includes(part.state) &&
		text(part.body, 32000) &&
		typeof part.hasImage === 'boolean' &&
		(part.imageUrl === null ||
			(part.hasImage && safeRecoveryMessageUrl(part.imageUrl, true))) &&
		[part.sentAt, part.deliveredAt, part.readAt].every(nullableTime)
	);
}

function message(value) {
	const fields = ['type', 'text', 'transcriptionStatus'];
	const optional = ['template', 'imageUrl', 'parts'].filter((key) =>
		Object.hasOwn(value?.content ?? {}, key)
	);
	fields.push(...optional);
	if (
		!object(value, [
			'id',
			'createdAt',
			'direction',
			'sender',
			'content',
			'delivery',
			'moderationStatus',
			'moderationReasonCode',
		]) ||
		!validRecoveryId(value.id) ||
		!time(value.createdAt) ||
		(value.direction !== null && !DIRECTION.includes(value.direction)) ||
		(value.sender !== null && !SENDER.includes(value.sender)) ||
		!object(value.content, fields) ||
		(optional.length > 0 && value.direction !== 'OUTBOUND') ||
		(optional.includes('template') &&
			!templatePreview(value.content.template)) ||
		(optional.includes('imageUrl') &&
			!safeRecoveryMessageUrl(value.content.imageUrl, true)) ||
		(optional.includes('parts') &&
			(!Array.isArray(value.content.parts) ||
				!value.content.parts.length ||
				!value.content.parts.every(deliveryPart))) ||
		!CONTENT.includes(value.content.type) ||
		!text(value.content.text, 32000) ||
		!MODERATION.includes(value.moderationStatus) ||
		!MODERATION_REASON.includes(value.moderationReasonCode) ||
		(value.content.transcriptionStatus !== null &&
			!TRANSCRIPTION.includes(value.content.transcriptionStatus))
	) {
		return false;
	}
	const d = value.delivery;
	return (
		d === null ||
		(object(d, ['status', 'sentAt', 'deliveredAt', 'readAt']) &&
			(d.status === null || DELIVERY.includes(d.status)) &&
			nullableTime(d.sentAt) &&
			nullableTime(d.deliveredAt) &&
			nullableTime(d.readAt))
	);
}

function related(value, cycle) {
	return (
		object(value, [
			'id', 'status', 'value', 'detectedAt',
			...(cycle ? ['cycle', 'basket'] : []),
			...(cycle && value && Object.hasOwn(value, 'cancellationReason')
				? ['cancellationReason']
				: []),
		]) &&
		(!cycle ||
			(Number.isInteger(value.cycle) && value.cycle >= 1 && value.cycle <= 2147483647 &&
				basket(value.basket) && hasValidCancellationReason(value))) &&
		validRecoveryId(value.id) &&
		STATUS.includes(value.status) &&
		valueDto(value.value) &&
		time(value.detectedAt)
	);
}

export function parseRecoveryDetailResponse(section, response) {
	const valid =
		section === 'summary'
			? summary(response)
			: object(response, [
					'schemaVersion',
					'items',
					'previousCursor',
					'nextCursor',
				]) &&
				response.schemaVersion === 1 &&
				(response.previousCursor === null ||
					validCursor(response.previousCursor)) &&
				(response.nextCursor === null ||
					validCursor(response.nextCursor)) &&
				Array.isArray(response.items) &&
				response.items.length <= (section === 'messages' ? 50 : 5) &&
				response.items.every(
					section === 'messages'
						? message
						: (item) => related(item, section === 'cycles')
				);
	if (!valid || !['summary', 'messages', 'related', 'cycles'].includes(section)) {
		throw new Error('remote_response_invalid');
	}
	return response;
}
