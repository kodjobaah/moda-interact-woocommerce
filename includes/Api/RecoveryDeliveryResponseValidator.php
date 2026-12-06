<?php

namespace ModaInteract\WooCommerce\Api;

defined( 'ABSPATH' ) || exit;

/** Strict merchant delivery v1 boundary; never relay provider or tenant identifiers. */
final class RecoveryDeliveryResponseValidator {
	private const RETRY_STATUSES = array( 'NONE', 'NOT_RECORDED', 'OUTCOME_UNKNOWN', 'RETRY_PREPARED', 'SUPERSEDED', 'CANCELLED', 'RECOVERY_CLOSED', 'CUSTOMER_RESPONDED', 'CONTACT_RESTRICTED', 'HUMAN_CONTROL', 'DO_NOT_RETRY', 'EXHAUSTED', 'CONFIGURATION_UNAVAILABLE', 'DISABLED_BY_CONFIG', 'REPAIR_REQUIRED', 'REVIEW_REQUIRED', 'COOLDOWN', 'AWAITING_REVALIDATION' );
	private const DELIVERY_STATES = array( 'NO_RECORDED_SUBMISSION', 'UNCONFIRMED', 'PROVIDER_ACCEPTED', 'DELIVERED', 'READ', 'FAILED' );
	private const ATTEMPT_STATUSES = array( 'PENDING', 'WAITING_FOR_RESPONSE', 'ENGAGED', 'NO_RESPONSE', 'CAPACITY_BLOCKED', 'CANCELLED', 'FAILED' );
	private const FAILURE_REASONS = array( 'MARKETING_RESTRICTED', 'RECIPIENT_UNDELIVERABLE', 'MARKETING_OPT_OUT', 'SERVICE_CONFIGURATION', 'TEMPORARY_SERVICE_FAILURE', 'RATE_LIMITED', 'PERMANENT_FAILURE', 'OTHER_FAILURE' );
	private const CREDIT_STATES = array( 'NOT_RECORDED', 'UNKNOWN', 'RESERVED', 'AMBIGUOUS', 'RELEASED', 'DEBIT_RECORDED', 'RESTORED_SPENDABLE', 'HELD_FOR_REFUND', 'HISTORICAL_ONLY' );

	private static function exact( mixed $value, array $fields ): bool {
		if ( ! is_array( $value ) || array_is_list( $value ) ) return false;
		$actual = array_keys( $value );
		sort( $actual );
		sort( $fields );
		return $actual === $fields;
	}

	private static function integer( mixed $value, int $min = 0 ): bool {
		return is_int( $value ) && $value >= $min && $value <= 2147483647;
	}

	private static function dateOrNull( mixed $value ): bool {
		if ( null === $value ) return true;
		if ( ! is_string( $value ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/D', $value ) ) return false;
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i:s.v\Z', $value, new \DateTimeZone( 'UTC' ) );
		return false !== $date && $date->format( 'Y-m-d\TH:i:s.v\Z' ) === $value;
	}

	private static function credit( mixed $value ): bool {
		return self::exact( $value, array( 'state', 'compensatedAt' ) ) &&
			in_array( $value['state'], self::CREDIT_STATES, true ) && self::dateOrNull( $value['compensatedAt'] ) &&
			( in_array( $value['state'], array( 'RESTORED_SPENDABLE', 'HELD_FOR_REFUND', 'HISTORICAL_ONLY' ), true ) === ( null !== $value['compensatedAt'] ) );
	}

	private static function attempt( mixed $value ): bool {
		if ( ! self::exact( $value, array( 'sequence', 'retry', 'initiatedBy', 'attemptStatus', 'deliveryState', 'sentAt', 'deliveredAt', 'readAt', 'failedAt', 'failureReason', 'credit' ) ) ||
			! self::integer( $value['sequence'], 1 ) || $value['retry'] !== ( $value['sequence'] >= 3 ) ||
			! in_array( $value['initiatedBy'], array( null, 'HUMAN', 'AGENT', 'AUTOMATION' ), true ) ||
			! in_array( $value['attemptStatus'], self::ATTEMPT_STATUSES, true ) || ! in_array( $value['deliveryState'], self::DELIVERY_STATES, true ) ||
			! self::credit( $value['credit'] ) ) return false;
		foreach ( array( 'sentAt', 'deliveredAt', 'readAt', 'failedAt' ) as $key ) {
			if ( ! self::dateOrNull( $value[ $key ] ) ) return false;
		}
		if ( 'FAILED' === $value['deliveryState'] ) {
			return in_array( $value['failureReason'], self::FAILURE_REASONS, true );
		}
		return null === $value['failureReason'] ||
			( 'NO_RECORDED_SUBMISSION' === $value['deliveryState'] && in_array( $value['failureReason'], array( 'RECOVERY_ACCESS_UNAVAILABLE', 'RECOVERY_SETTING_DISABLED' ), true ) );
	}

	private static function slot( mixed $value, int $original ): bool {
		if ( ! self::exact( $value, array( 'state', 'currentSequence', 'retryStatus', 'recordedNotBeforeAt', 'additionalAttemptsRecorded', 'additionalAttemptsRemaining', 'history' ) ) ||
			! in_array( $value['state'], array( 'MISSING', 'CURRENT', 'CONFLICT' ), true ) ||
			! in_array( $value['retryStatus'], self::RETRY_STATUSES, true ) || ! self::dateOrNull( $value['recordedNotBeforeAt'] ) ||
			( null !== $value['additionalAttemptsRecorded'] && ! self::integer( $value['additionalAttemptsRecorded'] ) ) ||
			( null !== $value['additionalAttemptsRemaining'] && ! self::integer( $value['additionalAttemptsRemaining'] ) ) ||
			! is_array( $value['history'] ) || ! array_is_list( $value['history'] ) || count( $value['history'] ) > 100 ) return false;
		$due = in_array( $value['retryStatus'], array( 'COOLDOWN', 'AWAITING_REVALIDATION' ), true );
		if ( $due !== ( null !== $value['recordedNotBeforeAt'] ) ) return false;
		$previous = 0;
		$retries = 0;
		$current_failed = false;
		foreach ( $value['history'] as $item ) {
			if ( ! self::attempt( $item ) || $item['sequence'] <= $previous ) return false;
			$previous = $item['sequence'];
			if ( $item['retry'] ) ++$retries;
			if ( $value['currentSequence'] === $previous && 'FAILED' === $item['deliveryState'] ) $current_failed = true;
		}
		if ( $due && ( 'CURRENT' !== $value['state'] || ! $current_failed ) ) return false;
		if ( 'CONFLICT' === $value['state'] ) return null === $value['currentSequence'] && 'OUTCOME_UNKNOWN' === $value['retryStatus'] &&
			null === $value['additionalAttemptsRecorded'] && null === $value['additionalAttemptsRemaining'];
		if ( $value['additionalAttemptsRecorded'] !== $retries ) return false;
		if ( 'MISSING' === $value['state'] ) return null === $value['currentSequence'] && array() === $value['history'] && 'NONE' === $value['retryStatus'];
		return ( $value['history'][0]['sequence'] ?? null ) === $original && $value['currentSequence'] === $previous;
	}

	public static function isValid( mixed $value, string $id ): bool {
		if ( ! self::exact( $value, array( 'schemaVersion', 'recoveryId', 'initial', 'followUp' ) ) ||
			1 !== $value['schemaVersion'] || ! preg_match( '/^[A-Za-z0-9_-]{1,191}$/D', $id ) || $value['recoveryId'] !== $id ||
			! self::slot( $value['initial'], 1 ) || ! self::slot( $value['followUp'], 2 ) ) return false;
		$sequences = array_column( array_merge( $value['initial']['history'], $value['followUp']['history'] ), 'sequence' );
		return count( $sequences ) <= 100 && count( array_unique( $sequences ) ) === count( $sequences );
	}
}
