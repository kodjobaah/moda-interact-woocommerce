<?php

namespace ModaInteract\WooCommerce\Api;

defined( 'ABSPATH' ) || exit;

/** Validate the exact API-013 v1 read DTOs before exposing customer data to WordPress. */
final class RecoveryDetailResponseValidator {
	private const STATUS = array( 'DETECTED', 'MESSAGE_SENT', 'ENGAGED', 'COMPLETED', 'EXPIRED', 'CANCELLED' );
	private const DIRECTION = array( 'INBOUND', 'OUTBOUND' );
	private const SENDER = array( 'CUSTOMER', 'AGENT', 'AUTOMATION', 'HUMAN' );
	private const MESSAGE_STATUS = array( 'PENDING', 'SENT', 'DELIVERED', 'READ', 'FAILED' );
	private const TYPE = array( 'TEXT', 'AUDIO', 'UNSUPPORTED' );
	private const TRANSCRIPTION = array( 'NOT_REQUIRED', 'PENDING', 'COMPLETED', 'REJECTED', 'FAILED' );

	private static function exact( mixed $value, array $fields ): bool {
		if ( ! is_array( $value ) || array_is_list( $value ) ) return false;
		$actual = array_keys( $value );
		sort( $actual );
		sort( $fields );
		return $actual === $fields;
	}

	private static function nullableText( mixed $value, int $limit ): bool {
		if ( null === $value ) return true;
		if ( ! is_string( $value ) || ! preg_match( '//u', $value ) ) return false;
		return function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) <= $limit : preg_match_all( '/./us', $value ) <= $limit;
	}

	private static function timestamp( mixed $value ): bool {
		if ( ! is_string( $value ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/D', $value ) ) return false;
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i:s.v\Z', $value, new \DateTimeZone( 'UTC' ) );
		return false !== $date && $date->format( 'Y-m-d\TH:i:s.v\Z' ) === $value;
	}

	private static function nullableTimestamp( mixed $value ): bool {
		return null === $value || self::timestamp( $value );
	}

	private static function identity( mixed $value ): bool {
		return is_string( $value ) && preg_match( '/^[A-Za-z0-9_-]{1,191}$/D', $value );
	}

	private static function value( mixed $value ): bool {
		return self::exact( $value, array( 'amount', 'currency', 'incomplete' ) ) &&
			( null === $value['amount'] || ( is_string( $value['amount'] ) && preg_match( '/^-?\d{1,40}(?:\.\d{1,30})?$/D', $value['amount'] ) ) ) &&
			( null === $value['currency'] || ( is_string( $value['currency'] ) && preg_match( '/^[A-Z]{3}$/D', $value['currency'] ) ) ) &&
			is_bool( $value['incomplete'] ) &&
			$value['incomplete'] === ( null === $value['amount'] || null === $value['currency'] );
	}

	/** PHP only relays persisted basket data; missing item amounts are legitimate. */
	private static function money( mixed $money ): bool {
		return self::exact( $money, array( 'amount', 'currency' ) ) &&
			( null === $money['amount'] || ( is_string( $money['amount'] ) && preg_match( '/^-?\d{1,40}(?:\.\d{1,30})?$/D', $money['amount'] ) ) ) &&
			( null === $money['currency'] || ( is_string( $money['currency'] ) && preg_match( '/^[A-Z]{3}$/D', $money['currency'] ) ) );
	}

	private static function basket( mixed $basket ): bool {
		if ( ! self::exact( $basket, array( 'items', 'recoveryTotal', 'unavailableReason' ) ) ||
			! self::money( $basket['recoveryTotal'] ) || ! is_array( $basket['items'] ) ||
			! array_is_list( $basket['items'] ) || count( $basket['items'] ) > 50 ||
			! in_array( $basket['unavailableReason'], array( null, 'missing_snapshot', 'invalid_snapshot', 'oversized_snapshot', 'partial_snapshot' ), true ) ) return false;
		foreach ( $basket['items'] as $item ) {
			if ( ! self::exact( $item, array( 'title', 'variantTitle', 'quantity', 'unitPrice', 'lineTotal', 'imageUrl' ) ) ||
				! self::nullableText( $item['title'], 255 ) || ! self::nullableText( $item['variantTitle'], 255 ) ||
				( null !== $item['quantity'] && ( ! is_int( $item['quantity'] ) || $item['quantity'] < 1 || $item['quantity'] > 1000000 ) ) ||
				( null !== $item['unitPrice'] && ! self::money( $item['unitPrice'] ) ) ||
				( null !== $item['lineTotal'] && ! self::money( $item['lineTotal'] ) ) ||
				( null !== $item['imageUrl'] && ( ! is_string( $item['imageUrl'] ) || strlen( $item['imageUrl'] ) > 1024 ||
					! preg_match( '#^https://[^\s/?\#]+(?:[/?\#][^\s]*)?$#D', $item['imageUrl'] ) ) ) ) return false;
		}
		return true;
	}

	private static function conversation( mixed $conversation ): bool {
		if ( null === $conversation ) return true;
		$fields = array( 'id', 'controlMode', 'controlRevision', 'lastInboundAt', 'windowExpiresAt', 'followUp' );
		if ( is_array( $conversation ) && array_key_exists( 'merchantReplyMaxLength', $conversation ) ) {
			$limit = $conversation['merchantReplyMaxLength'];
			if ( ! is_int( $limit ) || $limit < 0 || $limit > 4000 ) return false;
			$fields[] = 'merchantReplyMaxLength';
		}
		if ( ! self::exact( $conversation, $fields ) ||
			! self::identity( $conversation['id'] ) ||
			! in_array( $conversation['controlMode'], array( 'AI', 'HUMAN' ), true ) ||
			! is_int( $conversation['controlRevision'] ) || $conversation['controlRevision'] < 0 ||
			! self::nullableTimestamp( $conversation['lastInboundAt'] ) ||
			! self::nullableTimestamp( $conversation['windowExpiresAt'] ) ||
			! self::exact( $conversation['followUp'], array( 'sequence2Used', 'initiatedBy' ) ) ) return false;
		return is_bool( $conversation['followUp']['sequence2Used'] ) &&
			in_array( $conversation['followUp']['initiatedBy'], array( null, 'HUMAN', 'AGENT', 'AUTOMATION' ), true );
	}

	public static function isSummary( mixed $data ): bool {
		$fields = array( 'schemaVersion', 'timeZone', 'id', 'status', 'value', 'customer', 'hasConversation', 'basket', 'conversation', 'humanMessagingAllowed', 'humanMessagingStatus', 'milestones' );
		if ( is_array( $data ) && array_key_exists( 'nativeCheckoutKey', $data ) ) {
			if ( ! is_array( $data['customer'] ?? null ) || ! is_string( $data['nativeCheckoutKey'] ) ||
				! preg_match( '/^[A-Za-z0-9][A-Za-z0-9._:~-]{0,127}$/D', $data['nativeCheckoutKey'] ) ) return false;
			$fields[] = 'nativeCheckoutKey';
		}
		if ( is_array( $data ) && array_key_exists( 'cancellationReason', $data ) ) {
			if ( ! RecoveryListResponseValidator::hasValidCancellationReason( $data ) ) return false;
			$fields[] = 'cancellationReason';
		}
		if ( ! self::exact( $data, $fields ) ||
			1 !== $data['schemaVersion'] || ! self::identity( $data['id'] ) ||
			! in_array( $data['status'], self::STATUS, true ) || ! self::value( $data['value'] ) ||
			! is_string( $data['timeZone'] ) || '' === $data['timeZone'] || strlen( $data['timeZone'] ) > 128 ||
			! is_bool( $data['hasConversation'] ) || ! self::basket( $data['basket'] ) ||
			! self::conversation( $data['conversation'] ) ||
			$data['hasConversation'] !== ( null !== $data['conversation'] ) ||
			! is_bool( $data['humanMessagingAllowed'] ) ||
			! in_array( $data['humanMessagingStatus'], array( 'ACTIVE', 'SUSPENDED' ), true ) ||
			$data['humanMessagingAllowed'] !== ( 'ACTIVE' === $data['humanMessagingStatus'] ) ) return false;
		$customer = $data['customer'];
		if ( null !== $customer ) {
			$fields = array( 'firstName', 'lastName', 'email' );
			if ( is_array( $customer ) && array_key_exists( 'phone', $customer ) ) {
				$fields[] = 'phone';
				$phone = $customer['phone'];
				if ( null !== $phone && ( ! is_string( $phone ) || ! preg_match( '/^\+[1-9][0-9]{6,14}$/D', $phone ) ) ) return false;
			}
			if ( ! self::exact( $customer, $fields ) || ! self::nullableText( $customer['firstName'], 80 ) ||
				! self::nullableText( $customer['lastName'], 80 ) || ! self::nullableText( $customer['email'], 320 ) ) return false;
		}
		$m = $data['milestones'];
		return self::exact( $m, array( 'detectedAt', 'messageSentAt', 'engagedAt', 'completedAt', 'expiredAt' ) ) &&
			self::timestamp( $m['detectedAt'] ) && self::nullableTimestamp( $m['messageSentAt'] ) &&
			self::nullableTimestamp( $m['engagedAt'] ) && self::nullableTimestamp( $m['completedAt'] ) &&
			self::nullableTimestamp( $m['expiredAt'] );
	}

	private static function previewUrl( mixed $value, bool $image = false ): bool {
		if ( null === $value ) return true;
		if ( ! is_string( $value ) || strlen( $value ) > 16384 || preg_match( '/[\x00-\x20\x7f]/', $value ) || str_contains( $value, '\\' ) ) return false;
		$parts = wp_parse_url( $value );
		return is_array( $parts ) && ! empty( $parts['host'] ) && ! isset( $parts['user'] ) && ! isset( $parts['pass'] ) &&
			in_array( strtolower( $parts['scheme'] ?? '' ), $image ? array( 'https' ) : array( 'https', 'http' ), true );
	}

	private static function templatePreview( mixed $value ): bool {
		if ( ! self::exact( $value, array( 'headerText', 'imageUrl', 'body', 'footer', 'buttons' ) ) ||
			! self::nullableText( $value['headerText'], 32000 ) || ! self::previewUrl( $value['imageUrl'], true ) ||
			! is_string( $value['body'] ) || ! self::nullableText( $value['body'], 32000 ) ||
			! self::nullableText( $value['footer'], 32000 ) ||
			! is_array( $value['buttons'] ) || ! array_is_list( $value['buttons'] ) || count( $value['buttons'] ) > 10 ) return false;
		foreach ( $value['buttons'] as $button ) {
			if ( ! self::exact( $button, array( 'label', 'url' ) ) || ! is_string( $button['label'] ) ||
				! self::nullableText( $button['label'], 512 ) || ! self::previewUrl( $button['url'] ) ) return false;
		}
		return true;
	}

	private static function deliveryParts( mixed $parts ): bool {
		if ( ! is_array( $parts ) || ! array_is_list( $parts ) || empty( $parts ) ) return false;
		foreach ( $parts as $index => $part ) {
			if ( ! self::exact( $part, array( 'ordinal', 'state', 'body', 'imageUrl', 'hasImage', 'sentAt', 'deliveredAt', 'readAt' ) ) ||
				$index !== $part['ordinal'] ||
				! in_array( $part['state'], array( 'PREPARED', 'ADMITTED', 'ACKNOWLEDGED', 'DELIVERED', 'READ', 'FAILED', 'UNKNOWN', 'CANCELLED' ), true ) ||
				! self::nullableText( $part['body'], 32000 ) || ! is_bool( $part['hasImage'] ) ||
				( null !== $part['imageUrl'] && ( ! $part['hasImage'] || ! self::previewUrl( $part['imageUrl'], true ) ) ) ||
				! self::nullableTimestamp( $part['sentAt'] ) || ! self::nullableTimestamp( $part['deliveredAt'] ) ||
				! self::nullableTimestamp( $part['readAt'] ) ) return false;
		}
		return true;
	}

	private static function messageContent( array $content, mixed $direction ): bool {
		$fields = array( 'type', 'text', 'transcriptionStatus' );
		foreach ( array( 'template', 'imageUrl', 'parts' ) as $key ) {
			if ( array_key_exists( $key, $content ) ) {
				if ( 'OUTBOUND' !== $direction ) return false;
				$fields[] = $key;
			}
		}
		return self::exact( $content, $fields ) &&
			( ! array_key_exists( 'template', $content ) || self::templatePreview( $content['template'] ) ) &&
			( ! array_key_exists( 'imageUrl', $content ) || ( is_string( $content['imageUrl'] ) && self::previewUrl( $content['imageUrl'], true ) ) ) &&
			( ! array_key_exists( 'parts', $content ) || self::deliveryParts( $content['parts'] ) );
	}

	private static function message( mixed $item ): bool {
		if ( ! self::exact( $item, array( 'id', 'createdAt', 'direction', 'sender', 'content', 'delivery', 'moderationStatus', 'moderationReasonCode' ) ) ||
			! self::identity( $item['id'] ) || ! self::timestamp( $item['createdAt'] ) ||
			( null !== $item['direction'] && ! in_array( $item['direction'], self::DIRECTION, true ) ) ||
			( null !== $item['sender'] && ! in_array( $item['sender'], self::SENDER, true ) ) ||
			! is_array( $item['content'] ) ||
			! self::messageContent( $item['content'], $item['direction'] ) ||
			! in_array( $item['content']['type'], self::TYPE, true ) ||
			! self::nullableText( $item['content']['text'], 32000 ) ||
			! in_array( $item['moderationStatus'], array( 'PENDING', 'ALLOW', 'BLOCK', 'REVIEW_REQUIRED', 'RETRYABLE_ERROR' ), true ) ||
			! in_array( $item['moderationReasonCode'], array( null, 'moderation_blocked', 'moderation_review_required', 'moderation_empty_input', 'moderation_unavailable' ), true ) ||
			( null !== $item['content']['transcriptionStatus'] && ! in_array( $item['content']['transcriptionStatus'], self::TRANSCRIPTION, true ) ) ) return false;
		$d = $item['delivery'];
		return null === $d || ( self::exact( $d, array( 'status', 'sentAt', 'deliveredAt', 'readAt' ) ) &&
			( null === $d['status'] || in_array( $d['status'], self::MESSAGE_STATUS, true ) ) &&
			self::nullableTimestamp( $d['sentAt'] ) && self::nullableTimestamp( $d['deliveredAt'] ) &&
			self::nullableTimestamp( $d['readAt'] ) );
	}

	private static function related( mixed $item, bool $cycle ): bool {
		$fields = array( 'id', 'status', 'detectedAt', 'value' );
		if ( $cycle ) {
			$fields[] = 'cycle';
			$fields[] = 'basket';
			if ( is_array( $item ) && array_key_exists( 'cancellationReason', $item ) ) {
				$fields[] = 'cancellationReason';
			}
		}
		return self::exact( $item, $fields ) &&
			( ! $cycle || (
				is_int( $item['cycle'] ) && $item['cycle'] >= 1 && $item['cycle'] <= 2147483647 &&
				self::basket( $item['basket'] ) && RecoveryListResponseValidator::hasValidCancellationReason( $item )
			) ) &&
			self::identity( $item['id'] ) && in_array( $item['status'], self::STATUS, true ) &&
			self::timestamp( $item['detectedAt'] ) && self::value( $item['value'] );
	}

	public static function isPage( mixed $data, string $section ): bool {
		$limit = 'messages' === $section ? 50 : ( in_array( $section, array( 'related', 'cycles' ), true ) ? 5 : 0 );
		if ( 0 === $limit || ! self::exact( $data, array( 'schemaVersion', 'items', 'previousCursor', 'nextCursor' ) ) ||
			1 !== $data['schemaVersion'] || ! is_array( $data['items'] ) || ! array_is_list( $data['items'] ) || count( $data['items'] ) > $limit ) return false;
		foreach ( array( 'previousCursor', 'nextCursor' ) as $key ) {
			if ( null !== $data[ $key ] && ( ! is_string( $data[ $key ] ) || ! preg_match( '/^[A-Za-z0-9_-]{1,1024}$/D', $data[ $key ] ) ) ) return false;
		}
		foreach ( $data['items'] as $item ) {
			if ( 'messages' === $section ? ! self::message( $item ) : ! self::related( $item, 'cycles' === $section ) ) return false;
		}
		return true;
	}
}
