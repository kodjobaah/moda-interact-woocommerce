import apiFetch from '@wordpress/api-fetch';
import {
	SUPPORT_PATH,
	parseArchiveReceipt,
	validSupportView,
	parseSupportPage,
	parseComposeReceipt,
	parseReadReceipt,
	validMessageId,
	validSupportPageRequest,
	validSupportSend,
} from './support-contract';

/** Public, bounded failure reasons; never surface provider error text or credentials. */
export function supportTransportError(error) {
	let status = error?.statusCode;
	if (typeof error?.status === 'number') {
		status = error.status;
	}
	if (typeof error?.data?.status === 'number') {
		status = error.data.status;
	}
	const code =
		error?.code ??
		(typeof error?.status === 'string' ? error.status : null) ??
		(typeof error?.data?.status === 'string' ? error.data.status : null) ??
		error?.message;
	let reason = 'remote_unavailable';
	if (code === 'SUPPORT_UNAVAILABLE') {
		reason = 'send_unavailable';
	} else if (
		status === 401 ||
		[
			'RECONNECT_REQUIRED',
			'SITE_URL_CHANGED',
			'LOCAL_STATE_INVALID',
		].includes(code)
	) {
		reason = 'connection_unavailable';
	} else if (status === 403 || code === 'FORBIDDEN') {
		reason = 'forbidden';
	} else if (code === 'ACTION_CONFLICT') {
		reason = 'idempotency_conflict';
	} else if (code === 'INVALID_REQUEST' || code === 'invalid_request') {
		reason = 'invalid_request';
	} else if (code === 'remote_response_invalid') {
		reason = 'remote_response_invalid';
	}
	const safeError = new Error(reason);
	safeError.code = reason;
	return safeError;
}

/** WordPress apiFetch supplies the REST nonce; no hosted credentials enter JavaScript. */
export function createSupportClient(request = apiFetch) {
	return Object.freeze({
		capabilities: Object.freeze({
			read: true,
			send: true,
			markRead: true,
			archive: true,
		}),
		async list({ page = 1, pageSize = 25, view }, signal) {
			if (
				!validSupportPageRequest(page, pageSize) ||
				(view !== undefined && !validSupportView(view))
			) {
				throw new Error('invalid_request');
			}
			try {
				const params = new URLSearchParams({
					page: String(page),
					pageSize: String(pageSize),
				});
				if (view) params.set('view', view);
				return parseSupportPage(
					await request({
						path: `${SUPPORT_PATH}?${params}`,
						method: 'GET',
						signal,
					}),
					page,
					pageSize
				);
			} catch (error) {
				throw supportTransportError(error);
			}
		},
		async send(body, actionId, signal) {
			if (!validSupportSend(body, actionId)) {
				throw new Error('invalid_request');
			}
			try {
				return parseComposeReceipt(
					await request({
						path: SUPPORT_PATH,
						method: 'POST',
						data: { body, actionId },
						signal,
					})
				);
			} catch (error) {
				throw supportTransportError(error);
			}
		},
		async archiveReadUpdates(signal) {
			try {
				return parseArchiveReceipt(
					await request({
						path: SUPPORT_PATH + '/archive-read',
						method: 'POST',
						signal,
					})
				);
			} catch (error) {
				throw supportTransportError(error);
			}
		},
		async translate(messageId, targetLanguage) {
			if (
				!validMessageId(messageId) ||
				!/^[a-z]{2,3}(?:-[A-Za-z]{2,4})?$/.test(targetLanguage)
			) {
				throw new Error('invalid_request');
			}
			try {
				const params = new URLSearchParams({ targetLanguage });
				const result = await request({
					path: `${SUPPORT_PATH}/${encodeURIComponent(messageId)}/translation?${params}`,
					method: 'POST',
				});
				if (
					result?.schemaVersion !== 1 ||
					result.messageId !== messageId ||
					typeof result.text !== 'string' ||
					typeof result.translated !== 'boolean'
				) {
					throw new Error('remote_response_invalid');
				}
				return result;
			} catch (error) {
				throw supportTransportError(error);
			}
		},
		async markRead(messageId, signal) {
			if (!validMessageId(messageId)) {
				throw new Error('invalid_request');
			}
			try {
				return parseReadReceipt(
					await request({
						path: `${SUPPORT_PATH}/${encodeURIComponent(messageId)}/read`,
						method: 'POST',
						signal,
					}),
					messageId
				);
			} catch (error) {
				throw supportTransportError(error);
			}
		},
	});
}
