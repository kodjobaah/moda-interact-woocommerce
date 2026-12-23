<?php

namespace ModaInteract\WooCommerce\Admin;

defined( 'ABSPATH' ) || exit;

use ModaInteract\WooCommerce\Checkout\CheckoutActivityPublisher;

final class CheckoutActivityReplay {
	private const ACTION = 'moda_interact_replay_checkout_activity';
	private const CAPABILITY = 'manage_woocommerce';
	private const RESULT = 'moda_checkout_replay';

	private bool $show_form = false;

	public function __construct( private readonly CheckoutActivityPublisher $publisher ) {}

	public function register(): void {
		add_filter( 'action_scheduler_list_table_column_args', array( $this, 'render_button' ), 10, 2 );
		add_action( 'admin_footer', array( $this, 'render_form' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'submit' ) );
		add_action( 'admin_notices', array( $this, 'render_result' ) );
	}

	public function render_button( string $html, array $row ): string {
		$id = self::action_id( $row['ID'] ?? null );
		if ( false === $id ||
			( $row['hook'] ?? null ) !== CheckoutActivityPublisher::ACTION ||
			( $row['group'] ?? null ) !== CheckoutActivityPublisher::GROUP ||
			( $row['status_name'] ?? null ) !== 'failed' ||
			( $row['args']['event']['eventType'] ?? null ) !== 'CHECKOUT_UPDATED' ||
			! current_user_can( self::CAPABILITY ) ) {
			return $html;
		}

		$this->show_form = true;
		return $html . sprintf(
			'<button class="button button-small" type="submit" form="%1$s" name="checkout_action_id" value="%2$d">%3$s</button>',
			esc_attr( self::ACTION ),
			$id,
			esc_html__( 'Replay checkout publication', 'moda-interact' )
		);
	}

	public function render_form(): void {
		if ( ! $this->show_form ) return;

		// The Scheduled Actions table already has a form. Associate its buttons
		// with this footer form so each submits only the selected action ID.
		echo '<form id="' . esc_attr( self::ACTION ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" hidden>';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
		wp_nonce_field( self::ACTION );
		echo '</form>';
	}

	public function submit(): void {
		if ( 'POST' !== sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) || ! current_user_can( self::CAPABILITY ) ) {
			wp_die( '', '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::ACTION );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- action_id() strictly validates a positive integer without rewriting input.
		$id = self::action_id( wp_unslash( $_POST['checkout_action_id'] ?? null ) );
		$queued = false !== $id && $this->publisher->replayFailedCheckout( $id );
		$return_url = wp_get_referer() ?: admin_url( 'admin.php?page=wc-status&tab=action-scheduler&status=failed' );
		wp_safe_redirect( add_query_arg( self::RESULT, $queued ? 'queued' : 'failed', $return_url ), 303 );
		exit;
	}

	public function render_result(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only notice with an exact status allowlist below.
		$result = wp_unslash( $_GET[ self::RESULT ] ?? null );
		if ( ! in_array( $result, array( 'queued', 'failed' ), true ) || ! current_user_can( self::CAPABILITY ) ) return;

		$queued = 'queued' === $result;
		printf(
			'<div class="notice %1$s is-dismissible"><p>%2$s</p></div>',
			$queued ? 'notice-success' : 'notice-error',
			$queued
				? esc_html__( 'Checkout replay queued.', 'moda-interact' )
				: esc_html__( 'Checkout replay could not be queued.', 'moda-interact' )
		);
	}

	private static function action_id( mixed $value ): int|false {
		if ( ! is_int( $value ) && ! is_string( $value ) ) return false;
		return filter_var( $value, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
	}
}
