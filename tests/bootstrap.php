<?php
/**
 * PHPUnit bootstrap for the CHIP for EDD plugin.
 *
 * @package CHIP_For_EDD
 */

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'MINUTE_IN_SECONDS', 60 );

$GLOBALS['edd_test_options']  = array();
$GLOBALS['edd_test_payments'] = array();
$GLOBALS['edd_test_logs']     = array();
$GLOBALS['edd_test_http']     = array();

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		private $code;
		private $message;

		public function __construct( $code = '', $message = '' ) {
			$this->code    = $code;
			$this->message = $message;
		}

		public function get_error_code() {
			return $this->code;
		}

		public function get_error_message() {
			return $this->message;
		}
	}
}

function plugin_dir_path( $file ) {
	return dirname( $file ) . '/';
}

function plugin_basename( $file ) {
	return basename( $file );
}

function trailingslashit( $value ) {
	return rtrim( $value, '/\\' ) . '/';
}

function add_action( $tag, $callback, $priority = 10, $args = 1 ) {}
function add_filter( $tag, $callback, $priority = 10, $args = 1 ) {}
function apply_filters( $tag, $value ) { return $value; }
function __( $text, $domain = null ) { return $text; }
function esc_html__( $text, $domain = null ) { return $text; }
function esc_url( $url ) { return $url; }
function esc_html( $text ) { return $text; }
function esc_url_raw( $url, $protocols = null ) { return $url; }
function sanitize_text_field( $value ) { return trim( (string) $value ); }
function sanitize_key( $value ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $value ) ); }
function wp_unslash( $value ) { return $value; }
function absint( $value ) { return abs( (int) $value ); }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function wp_json_encode( $value ) { return json_encode( $value ); }
function get_transient( $key ) { return false; }
function set_transient( $key, $value, $expiration = 0 ) { return true; }
function add_query_arg( $args, $url ) { return $url . '?' . http_build_query( $args ); }
function trailingslashit_home() { return 'https://example.test/'; }
function home_url( $path = '' ) { return 'https://example.test/' . ltrim( $path, '/' ); }
function admin_url( $path = '' ) { return 'https://example.test/wp-admin/' . ltrim( $path, '/' ); }
function get_permalink( $id ) { return 'https://example.test/p/' . absint( $id ); }
function is_admin() { return false; }

function edd_is_gateway_active( $gateway ) { return true; }
function edd_is_gateway_setup( $gateway ) { return true; }
function edd_get_chosen_gateway() { return 'chip'; }
function edd_get_option( $key, $default = '' ) {
	return array_key_exists( $key, $GLOBALS['edd_test_options'] ) ? $GLOBALS['edd_test_options'][ $key ] : $default;
}
function edd_update_option( $key, $value ) {
	$GLOBALS['edd_test_options'][ $key ] = $value;
	return true;
}
function edd_get_payment_status( $id ) {
	return isset( $GLOBALS['edd_test_payments'][ $id ]['status'] ) ? $GLOBALS['edd_test_payments'][ $id ]['status'] : false;
}
function edd_get_order( $id ) {
	if ( ! isset( $GLOBALS['edd_test_payments'][ $id ] ) ) {
		return false;
	}
	return (object) array_merge( array( 'id' => $id ), $GLOBALS['edd_test_payments'][ $id ] );
}
function edd_can_view_receipt( $order ) {
	return ! empty( $GLOBALS['edd_test_can_view_receipt'] );
}
function edd_get_payment_transaction_id( $id ) {
	return isset( $GLOBALS['edd_test_payments'][ $id ]['transaction_id'] ) ? $GLOBALS['edd_test_payments'][ $id ]['transaction_id'] : '';
}
function edd_get_payment_gateway( $id ) {
	return isset( $GLOBALS['edd_test_payments'][ $id ]['gateway'] ) ? $GLOBALS['edd_test_payments'][ $id ]['gateway'] : '';
}
function edd_get_payment_amount( $id ) {
	return isset( $GLOBALS['edd_test_payments'][ $id ]['total'] ) ? $GLOBALS['edd_test_payments'][ $id ]['total'] : 0.0;
}
function edd_get_payment_currency_code( $id ) {
	return isset( $GLOBALS['edd_test_payments'][ $id ]['currency'] ) ? $GLOBALS['edd_test_payments'][ $id ]['currency'] : '';
}
function edd_set_payment_transaction_id( $id, $transaction_id, $total = null ) {
	$GLOBALS['edd_test_payments'][ $id ]['transaction_id'] = $transaction_id;
}
function edd_update_payment_status( $id, $status ) {
	$GLOBALS['edd_test_payments'][ $id ]['status'] = $status;
}
function edd_debug_log( $message ) { $GLOBALS['edd_test_logs'][] = $message; }
function edd_set_error( $code, $message ) {}
function edd_send_back_to_checkout( $query = '' ) {}
function edd_die( $message = '', $title = '', $status = 500 ) {
	throw new RuntimeException( 'edd_die:' . $status . ':' . $message );
}
function edd_redirect( $url ) {
	throw new RuntimeException( 'edd_redirect:' . $url );
}
function edd_empty_cart() {}
function edd_get_receipt_page_uri( $id ) { return 'https://example.test/receipt/' . absint( $id ); }
function edd_get_currency() { return 'MYR'; }
function edd_get_timezone_id() { return 'Asia/Kuala_Lumpur'; }
function edd_insert_payment( $payment ) { return 42; }
function edd_get_errors() { return array(); }
function edd_get_option_failure_page() { return 0; }

function wp_remote_request( $url, $args = array() ) {
	$GLOBALS['edd_test_http'][] = array(
		'url'  => $url,
		'args' => $args,
	);

	if ( isset( $GLOBALS['edd_test_http_response'] ) ) {
		return $GLOBALS['edd_test_http_response'];
	}

	return array(
		'body'     => '{}',
		'response' => array( 'code' => 200 ),
	);
}
function wp_remote_retrieve_body( $response ) {
	return is_array( $response ) && isset( $response['body'] ) ? $response['body'] : '';
}
function wp_remote_retrieve_response_code( $response ) {
	return is_array( $response ) && isset( $response['response']['code'] ) ? $response['response']['code'] : 0;
}
function is_wp_error( $value ) {
	return $value instanceof WP_Error;
}

require_once dirname( __DIR__ ) . '/chip-for-edd.php';
