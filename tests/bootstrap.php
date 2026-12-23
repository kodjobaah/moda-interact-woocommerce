<?php

use ModaInteract\WooCommerce\Plugin;

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
$GLOBALS['moda_interact_test_hooks'] = array();
$GLOBALS['moda_interact_test_filters'] = array();
$GLOBALS['moda_interact_registered_pages'] = array();
$GLOBALS['moda_interact_native_menu'] = array();
$GLOBALS['moda_interact_native_submenus'] = array();
$GLOBALS['moda_interact_is_admin'] = true;
$GLOBALS['moda_interact_can_activate_plugins'] = true;
$GLOBALS['moda_interact_current_screen_id'] = 'woocommerce_page_wc-admin';
$GLOBALS['moda_interact_registered_scripts'] = array();
$GLOBALS['moda_interact_registered_styles'] = array();
$GLOBALS['moda_interact_inline_scripts'] = array();
$GLOBALS['moda_interact_enqueued_scripts'] = array();
$GLOBALS['moda_interact_enqueued_styles'] = array();
$GLOBALS['moda_interact_external_requests'] = array();
$GLOBALS['moda_interact_deleted_options'] = array();
$GLOBALS['moda_interact_options'] = array();
$GLOBALS['moda_interact_option_autoload'] = array();
$GLOBALS['moda_interact_transients'] = array();
$GLOBALS['moda_interact_scheduled_events'] = array();
$GLOBALS['moda_interact_registered_rest_routes'] = array();
$GLOBALS['moda_interact_home_url'] = 'https://merchant.example';
$GLOBALS['moda_interact_store_locale'] = 'en_GB';
$GLOBALS['moda_interact_base_location'] = array( 'country' => 'GB', 'state' => '' );
$GLOBALS['moda_interact_can_manage_woocommerce'] = true;
$GLOBALS['moda_interact_valid_rest_nonce'] = true;
$GLOBALS['moda_interact_fail_option_writes'] = false;
$GLOBALS['wpdb'] = new ModaInteractTestWpdb();
define( 'WC_VERSION', '11.1.2' );

final class ModaInteractTestWpdb {
	public string $options = 'wp_options';

	public function prepare( string $query, mixed ...$args ): array {
		if ( str_contains( $query, '%i' ) && $this->options !== array_shift( $args ) ) {
			throw new InvalidArgumentException( 'Unexpected options table.' );
		}
		return array( 'query' => $query, 'args' => $args );
	}

	public function get_var( array $prepared ): mixed {
		$option_name = $prepared['args'][0] ?? null;
		if ( ! is_string( $option_name ) || ! array_key_exists( $option_name, $GLOBALS['moda_interact_options'] ) ) return null;
		return serialize( $GLOBALS['moda_interact_options'][ $option_name ] );
	}

	public function query( array $prepared ): int|false {
		if ( $GLOBALS['moda_interact_fail_option_writes'] ) return false;
		if ( is_callable( $GLOBALS['moda_interact_before_status_cas'] ?? null ) ) {
			$interleave = $GLOBALS['moda_interact_before_status_cas'];
			unset( $GLOBALS['moda_interact_before_status_cas'] );
			$interleave();
		}
		$args = $prepared['args'];
		$new_raw = $args[0] ?? null;
		$option_name = $args[1] ?? null;
		$expected_raw = $args[2] ?? null;
		if ( ! is_string( $new_raw ) || ! is_string( $option_name ) || ! is_string( $expected_raw ) ||
			! array_key_exists( $option_name, $GLOBALS['moda_interact_options'] ) ||
			serialize( $GLOBALS['moda_interact_options'][ $option_name ] ) !== $expected_raw ) return 0;
		$value = @unserialize( $new_raw, array( 'allowed_classes' => false ) );
		if ( false === $value && 'b:0;' !== $new_raw ) return false;
		$GLOBALS['moda_interact_options'][ $option_name ] = $value;
		return 1;
	}
}

function maybe_serialize( mixed $value ): string {
	return is_array( $value ) || is_object( $value ) ? serialize( $value ) : (string) $value;
}

function maybe_unserialize( mixed $value ): mixed {
	if ( ! is_string( $value ) ) return $value;
	$unserialized = @unserialize( $value, array( 'allowed_classes' => false ) );
	return false === $unserialized && 'b:0;' !== $value ? $value : $unserialized;
}

function wp_cache_delete( $key, $group = '' ): bool {
	$GLOBALS['moda_interact_cache_deletes'][] = array( $key, $group );
	return true;
}

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['moda_interact_test_hooks'][ $hook ][] = $callback;
}

// Capture WP filter registration before production code and all test files load.
// Do not define a second add_filter() stub in a single test file: PHPUnit's
// suite discovery order must not decide which recorder receives the callback.
if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
		$GLOBALS['moda_interact_test_filters'][ $hook ][] = $callback;
		return true;
	}
}

function register_activation_hook( $file, $callback ) {
	$GLOBALS['moda_interact_activation_callback'] = $callback;
}

function register_deactivation_hook( $file, $callback ) {
	$GLOBALS['moda_interact_deactivation_callback'] = $callback;
}

function load_plugin_textdomain( $domain, $deprecated = false, $plugin_rel_path = false ) {
	$GLOBALS['moda_interact_loaded_textdomain'] = $domain;
}

function plugin_basename( $file ) {
	return basename( dirname( $file ) ) . '/' . basename( $file );
}

function is_admin() {
	return $GLOBALS['moda_interact_is_admin'];
}

function current_user_can( $capability ) {
	if ( 'manage_woocommerce' === $capability ) {
		return $GLOBALS['moda_interact_can_manage_woocommerce'];
	}
	return 'activate_plugins' === $capability && $GLOBALS['moda_interact_can_activate_plugins'];
}

function wp_verify_nonce( $nonce, $action ) {
	if ( isset( $GLOBALS['moda_interact_nonces'][ $action ] ) ) {
		return $GLOBALS['moda_interact_nonces'][ $action ] === $nonce ? 1 : false;
	}
	if ( is_string( $action ) && str_starts_with( $action, 'moda_interact_outreach_coupon_choice_v1:' ) ) {
		return hash_equals( 'choice-nonce-' . substr( hash( 'sha256', $action ), 0, 16 ), (string) $nonce ) ? 1 : false;
	}
	if ( 'wc_store_api' === $action && 'fixture_store_nonce' === $nonce ) return 1;
	if ( isset( $GLOBALS['arch046_nonce_action'] ) ) {
		return $action === $GLOBALS['arch046_nonce_action'] && $nonce === 'arch046-fixture-nonce' ? 1 : false;
	}
	return 'wp_rest' === $action && 'fixture_rest_nonce' === $nonce && $GLOBALS['moda_interact_valid_rest_nonce'] ? 1 : false;
}

function wp_create_nonce( $action ) {
	if ( isset( $GLOBALS['moda_interact_nonces'][ $action ] ) ) return $GLOBALS['moda_interact_nonces'][ $action ];
	if ( is_string( $action ) && str_starts_with( $action, 'moda_interact_outreach_coupon_choice_v1:' ) ) {
		return 'choice-nonce-' . substr( hash( 'sha256', $action ), 0, 16 );
	}
	return 'wp_rest' === $action ? 'fixture_rest_nonce' : false;
}

function wc_get_notices() { return $GLOBALS['moda_interact_test_wc_notices'] ?? array(); }
function wc_set_notices( $notices ) { $GLOBALS['moda_interact_test_wc_notices'] = $notices; }

function get_current_user_id() { return $GLOBALS['arch046_current_user_id'] ?? 0; }

function get_user_locale() {
	return $GLOBALS['moda_interact_user_locale'] ?? 'en_US';
}

function home_url( $path = '/' ) {
	return rtrim( $GLOBALS['moda_interact_home_url'], '/' ) . ( '/' === $path ? '' : '/' . ltrim( $path, '/' ) );
}

function rest_url( $path = '' ) {
	if ( isset( $GLOBALS['moda_interact_rest_url'] ) ) {
		return $GLOBALS['moda_interact_rest_url'];
	}
	return rtrim( home_url( '/' ), '/' ) . '/wp-json/' . ltrim( $path, '/' );
}

function register_rest_route( $namespace, $route, $args ) {
	$GLOBALS['moda_interact_registered_rest_routes'][ $namespace . $route ] = $args;
	return true;
}

// Record checkout AJAX replies without terminating PHPUnit. Production WordPress
// wp_send_json() emits the actual HTTP response and exits normally.
if ( ! function_exists( 'wp_send_json' ) ) {
	function wp_send_json( $response, $status_code = null ) {
		$GLOBALS['arch046_last_ajax_json'] = array( 'body' => $response, 'code' => $status_code );
	}
}

function __return_true() {
	return true;
}

function get_current_screen() {
	return (object) array( 'id' => $GLOBALS['moda_interact_current_screen_id'] );
}

function __( $text, $domain = 'default' ) {
	return $text;
}

function esc_html__( $text, $domain = 'default' ) {
	return $text;
}

function esc_html( $text ) {
	return $text;
}

function esc_attr( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
}

function esc_url( $url ) {
	return htmlspecialchars( (string) $url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
}

function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component );
}

function wp_strip_all_tags( $text ) {
	return trim( strip_tags( preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', $text ) ) );
}

function wp_unslash( $value ) {
	if ( is_array( $value ) ) return array_map( 'wp_unslash', $value );
	return is_string( $value ) ? stripslashes( $value ) : $value;
}

function sanitize_text_field( $value ) {
	return is_scalar( $value ) ? wp_strip_all_tags( (string) $value ) : '';
}

function wc_admin_register_page( $page ) {
	$GLOBALS['moda_interact_registered_pages'][] = $page;
}

function add_menu_page( $page_title, $menu_title, $capability, $menu_slug, $callback, $icon_url = '', $position = null ) {
	if ( ! current_user_can( $capability ) ) {
		return false;
	}
	$GLOBALS['moda_interact_native_menu'][] = array(
		'page_title' => $page_title,
		'menu_title' => $menu_title,
		'capability' => $capability,
		'slug' => $menu_slug,
		'callback' => $callback,
		'icon' => $icon_url,
	);
	return 'toplevel_page_' . $menu_slug;
}

function add_submenu_page( $parent_slug, $page_title, $menu_title, $capability, $menu_slug, $callback = '', $position = null ) {
	if ( ! current_user_can( $capability ) ) {
		return false;
	}
	$GLOBALS['moda_interact_native_submenus'][] = array(
		'parent' => $parent_slug,
		'page_title' => $page_title,
		'menu_title' => $menu_title,
		'capability' => $capability,
		'slug' => $menu_slug,
		'callback' => $callback,
	);
	return $parent_slug . '_page_' . $menu_slug;
}

function plugins_url( $path, $plugin_file ) {
	return 'https://example.org/plugins' . $path;
}

function wp_register_script( $handle, $src, $dependencies, $version, $in_footer ) {
	$GLOBALS['moda_interact_registered_scripts'][] = $handle;
}

function wp_set_script_translations( $handle, $domain, $path = null ) {
	$GLOBALS['moda_interact_script_translations'][] = array( $handle, $domain, $path );
}

function wp_add_inline_script( $handle, $data, $position = 'after' ) {
	$GLOBALS['moda_interact_inline_scripts'][] = array( $handle, $data, $position );
	return true;
}

function wp_register_style( $handle, $src, $dependencies, $version ) {
	$GLOBALS['moda_interact_registered_styles'][] = $handle;
}

function wp_enqueue_script( $handle ) {
	$GLOBALS['moda_interact_enqueued_scripts'][] = $handle;
}

function wp_enqueue_style( $handle ) {
	$GLOBALS['moda_interact_enqueued_styles'][] = $handle;
}

function wp_remote_request( ...$args ) {
	$GLOBALS['moda_interact_external_requests'][] = $args;
}

function delete_option( $option ) {
	$GLOBALS['moda_interact_deleted_options'][] = $option;
	unset( $GLOBALS['moda_interact_options'][ $option ], $GLOBALS['moda_interact_option_autoload'][ $option ] );
	return true;
}

function get_locale() {
	return $GLOBALS['moda_interact_store_locale'];
}

function wc_get_base_location() {
	return $GLOBALS['moda_interact_base_location'];
}

function get_bloginfo( $key ) {
	return 'name' === $key ? get_option( 'blogname', '' ) : '';
}

function get_theme_mod( $key, $default = false ) {
	return $GLOBALS['arch049_theme_mods'][ $key ] ?? $default;
}

function get_option( $option, $default = false ) {
	return $GLOBALS['moda_interact_options'][ $option ] ?? $default;
}

function add_option( $option, $value, $deprecated = '', $autoload = null ) {
	if ( $GLOBALS['moda_interact_fail_option_writes'] ) {
		return false;
	}
	if ( array_key_exists( $option, $GLOBALS['moda_interact_options'] ) ) {
		return false;
	}
	$GLOBALS['moda_interact_options'][ $option ] = $value;
	$GLOBALS['moda_interact_option_autoload'][ $option ] = false === $autoload || 'no' === $autoload ? false : true;
	return true;
}

function update_option( $option, $value, $autoload = null ) {
	if ( $GLOBALS['moda_interact_fail_option_writes'] ) {
		return false;
	}
	if ( ! array_key_exists( $option, $GLOBALS['moda_interact_options'] ) ) {
		return add_option( $option, $value, '', $autoload );
	}
	if ( $GLOBALS['moda_interact_options'][ $option ] === $value ) {
		return false;
	}
	$GLOBALS['moda_interact_options'][ $option ] = $value;
	if ( null !== $autoload ) {
		$GLOBALS['moda_interact_option_autoload'][ $option ] = false === $autoload || 'no' === $autoload ? false : true;
	}
	return true;
}

function set_transient( $transient, $value, $expiration = 0 ) {
	$GLOBALS['moda_interact_transients'][ $transient ] = array( 'value' => $value, 'expires' => time() + (int) $expiration );
	return true;
}

function get_transient( $transient ) {
	$item = $GLOBALS['moda_interact_transients'][ $transient ] ?? null;
	if ( ! is_array( $item ) || $item['expires'] <= time() ) {
		unset( $GLOBALS['moda_interact_transients'][ $transient ] );
		return false;
	}
	return $item['value'];
}

function delete_transient( $transient ) {
	$exists = array_key_exists( $transient, $GLOBALS['moda_interact_transients'] );
	unset( $GLOBALS['moda_interact_transients'][ $transient ] );
	return $exists;
}

function wp_next_scheduled( $hook, $args = array() ) {
	return false;
}

function wp_schedule_single_event( $timestamp, $hook, $args = array() ) {
	$GLOBALS['moda_interact_scheduled_events'][] = array( $timestamp, $hook, $args );
	return true;
}

function wp_json_encode( $value, $flags = 0, $depth = 512 ) {
	return json_encode( $value, $flags, $depth );
}

function wp_remote_retrieve_response_code( $response ) {
	return $response['response']['code'] ?? 0;
}

function wp_remote_retrieve_header( $response, $header ) {
	foreach ( $response['headers'] ?? array() as $name => $value ) {
		if ( strtolower( (string) $name ) === strtolower( $header ) ) {
			return $value;
		}
	}
	return '';
}

function wp_remote_retrieve_body( $response ) {
	return $response['body'] ?? '';
}

if ( ! class_exists( 'WP_REST_Request' ) ) {
	class WP_REST_Request {
		public function __construct(
			private string $method = 'GET',
			private array $query = array(),
			private array|null $json = null,
			private array $body = array(),
			private array $headers = array( 'X-WP-Nonce' => 'fixture_rest_nonce' )
		) {
		}

		private array $url = array();
		private string $route = '/moda-interact/v1/merchant/discount-offers';
		public function set_route( string $route ): void { $this->route = $route; }
		public function get_route(): string { return $this->route; }
		public function get_body(): string { return null === $this->json ? '' : json_encode( $this->json ); }
		public function set_url_params( array $url ): void { $this->url = $url; }
		public function get_url_params(): array { return $this->url; }
		public function get_query_params(): array { return $this->query; }
		public function get_json_params(): ?array { return $this->json; }
		public function get_body_params(): array { return $this->body; }
		private array $files = array();
		public function set_file_params( array $files ): void { $this->files = $files; }
		public function get_file_params(): array { return $this->files; }
		public function get_method(): string { return $this->method; }
		public function set_header( string $name, string $value ): void { $this->headers[ $name ] = $value; }
		public function get_header( $name ): ?string {
			foreach ( $this->headers as $key => $value ) { if ( strtolower( $key ) === strtolower( $name ) ) return $value; }
			return null;
		}
	}
}

if ( ! class_exists( 'WP_REST_Response' ) ) {
	class WP_REST_Response {
		private array $headers = array();
		public function __construct( private mixed $data = null, private int $status = 200 ) {}
		public function get_data(): mixed { return $this->data; }
		public function get_status(): int { return $this->status; }
		public function header( string $name, string $value ): void { $this->headers[ $name ] = $value; }
		public function get_headers(): array { return $this->headers; }
	}
}

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public function __construct( private string $code = '', private string $message = '', private array $data = array() ) {}
		public function get_error_code(): string { return $this->code; }
		public function get_error_message(): string { return $this->message; }
		public function get_error_data(): array { return $this->data; }
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $value ) { return $value instanceof WP_Error; }
}

class WooCommerce {}

require_once dirname( __DIR__ ) . '/vendor/autoload.php';
// Vendor's committed Composer autoloader is class-map authoritative. New checkout
// diagnostics must be loadable by PHPUnit before any runtime boot hook fires.
require_once dirname( __DIR__ ) . '/includes/Checkout/CheckoutConsentDiagnostics.php';
require_once dirname( __DIR__ ) . '/includes/Checkout/CheckoutResumeContact.php';
require_once dirname( __DIR__ ) . '/includes/Api/DiscountOffersContracts.php';
require_once dirname( __DIR__ ) . '/includes/Api/UsageHistoryResponseValidator.php';
require_once dirname( __DIR__ ) . '/includes/Rest/UsageHistoryController.php';
require_once dirname( __DIR__ ) . '/includes/Api/AiResponseDelayResponseValidator.php';
require_once dirname( __DIR__ ) . '/includes/Rest/AiResponseDelayController.php';
require_once dirname( __DIR__ ) . '/includes/Api/MerchantKnowledgeContracts.php';
require_once dirname( __DIR__ ) . '/includes/Rest/MerchantKnowledgeController.php';
require_once dirname( __DIR__ ) . '/includes/Rest/RecoveryDiscountOffersController.php';
require_once dirname( __DIR__ ) . '/moda-interact.php';
$GLOBALS['moda_interact_initial_hooks'] = $GLOBALS['moda_interact_test_hooks'];

// Share checkout predicates across test classes regardless of discovery order.
function is_checkout() {
	return ! empty( $GLOBALS['arch046_checkout_page'] ) || ! empty( $GLOBALS['arch053_checkout_page'] );
}
function is_order_received_page() {
	return ! empty( $GLOBALS['arch046_order_received'] ) || ! empty( $GLOBALS['arch053_order_received'] );
}
function is_checkout_pay_page() {
	return ! empty( $GLOBALS['arch046_order_pay'] );
}
