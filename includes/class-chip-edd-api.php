<?php
/**
 * CHIP API client for Easy Digital Downloads.
 *
 * @package CHIP_For_EDD
 */

namespace CHIP\EDD;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'EDD_CHIP_ROOT_URL' ) ) {
	define( 'EDD_CHIP_ROOT_URL', 'https://gate.chip-in.asia/api' );
}

/**
 * Thin client for the CHIP Collect API.
 */
class Chip_EDD_API {

	/**
	 * Merchant secret key.
	 *
	 * @var string
	 */
	public $secret_key;

	/**
	 * Merchant brand id.
	 *
	 * @var string
	 */
	public $brand_id;

	/**
	 * Constructor.
	 *
	 * @param string $secret_key Merchant secret key.
	 * @param string $brand_id   Merchant brand id.
	 */
	public function __construct( $secret_key, $brand_id ) {
		$this->secret_key = (string) $secret_key;
		$this->brand_id   = (string) $brand_id;
	}

	/**
	 * Create a purchase.
	 *
	 * @param array $params Purchase payload.
	 * @return array|null
	 */
	public function create_payment( $params ) {
		return $this->call( 'POST', '/purchases/?time=' . time(), $params );
	}

	/**
	 * Call a CHIP API endpoint.
	 *
	 * @param string $method HTTP method.
	 * @param string $route  API route.
	 * @param array  $params Request payload.
	 * @return array|null
	 */
	private function call( $method, $route, $params = array() ) {
		$body = empty( $params ) ? '' : wp_json_encode( $params );

		$response = $this->request(
			$method,
			sprintf( '%s/v1%s', EDD_CHIP_ROOT_URL, $route ),
			$body,
			array(
				'Content-type'  => 'application/json',
				'Authorization' => 'Bearer ' . $this->secret_key,
			)
		);

		if ( '' === $response ) {
			return null;
		}

		$result = json_decode( $response, true );

		if ( ! is_array( $result ) || ! empty( $result['errors'] ) ) {
			return null;
		}

		return $result;
	}

	/**
	 * Perform a verified HTTP request to the CHIP API.
	 *
	 * @param string $method  HTTP method.
	 * @param string $url     Request URL.
	 * @param string $body    Encoded request body.
	 * @param array  $headers Request headers.
	 * @return string Response body, or empty string on transport/HTTP failure.
	 */
	private function request( $method, $url, $body = '', $headers = array() ) {
		$args = array(
			'method'    => $method,
			'sslverify' => ! defined( 'WC_CHIP_SSLVERIFY_FALSE' ),
			'headers'   => $headers,
			'timeout'   => 10,
		);

		if ( '' !== $body ) {
			$args['body'] = $body;
		}

		$wp_request = wp_remote_request( $url, $args );

		if ( is_wp_error( $wp_request ) ) {
			return '';
		}

		$code = (int) wp_remote_retrieve_response_code( $wp_request );

		if ( $code < 200 || $code >= 300 ) {
			return '';
		}

		return (string) wp_remote_retrieve_body( $wp_request );
	}

	/**
	 * Get a purchase by id.
	 *
	 * @param string $payment_id CHIP purchase id.
	 * @return array|null
	 */
	public function get_payment( $payment_id ) {
		return $this->call( 'GET', '/purchases/' . rawurlencode( (string) $payment_id ) . '/?time=' . time() );
	}

	/**
	 * Get the account public key used for webhook verification.
	 *
	 * @return string|null
	 */
	public function public_key() {
		return $this->call( 'GET', '/public_key/' );
	}

	/**
	 * Get the payment methods available for a brand at a given currency/amount.
	 *
	 * @param string $currency Currency code.
	 * @param string $language Language code.
	 * @param int    $amount   Amount in cents.
	 * @return array|null
	 */
	public function payment_methods( $currency, $language, $amount ) {
		$query = 'brand_id=' . rawurlencode( $this->brand_id )
			. '&currency=' . rawurlencode( (string) $currency )
			. '&language=' . rawurlencode( (string) $language )
			. '&amount=' . rawurlencode( (string) $amount );

		return $this->call( 'GET', '/payment_methods/?' . $query );
	}
}
