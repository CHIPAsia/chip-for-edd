<?php
/**
 * Security-related unit tests for CHIP for EDD.
 *
 * @package CHIP_For_EDD
 */

use PHPUnit\Framework\TestCase;

/**
 * Callback signature and payload validation tests.
 */
class SecurityTest extends TestCase {

	/**
	 * Gateway under test.
	 *
	 * @var EDD_Chip_Payments
	 */
	private $gateway;

	/**
	 * RSA key pair for signature tests.
	 *
	 * @var resource|OpenSSLAsymmetricKey
	 */
	private $private_key;

	/**
	 * Public key for signature tests.
	 *
	 * @var string
	 */
	private $public_key;

	protected function setUp(): void {
		$reflection     = new ReflectionClass( 'EDD_Chip_Payments' );
		$this->gateway  = $reflection->newInstanceWithoutConstructor();
		$gateway_props  = $reflection->getProperties();
		foreach ( $gateway_props as $prop ) {
			if ( 'brand_id' === $prop->getName() ) {
				$prop->setAccessible( true );
				$prop->setValue( $this->gateway, 'brand-1' );
			}
		}

		$this->private_key = openssl_pkey_new(
			array(
				'private_key_bits' => 2048,
				'private_key_type' => OPENSSL_KEYTYPE_RSA,
			)
		);
		$details           = openssl_pkey_get_details( $this->private_key );
		$this->public_key  = $details['key'];

		$GLOBALS['edd_test_options']  = array();
		$GLOBALS['edd_test_payments'] = array(
			42 => array(
				'status'         => 'pending',
				'transaction_id' => 'pur_123',
				'gateway'        => 'chip',
				'total'          => 10.00,
				'currency'       => 'MYR',
			),
		);
	}

	private function valid_payment( array $overrides = array() ) {
		return array_merge(
			array(
				'id'        => 'pur_123',
				'reference' => '42',
				'status'    => 'paid',
				'brand_id'  => 'brand-1',
				'purchase'  => array(
					'total_override' => 1000,
					'total'          => 1000,
					'currency'       => 'MYR',
				),
			),
			$overrides
		);
	}

	public function test_signature_verification_accepts_valid_signature() {
		$content = '{"id":"pur_123","status":"paid"}';
		openssl_sign( $content, $signature, $this->private_key, OPENSSL_ALGO_SHA256 );

		$this->assertTrue(
			$this->gateway->verify_callback_signature( $content, base64_encode( $signature ), $this->public_key )
		);
	}

	public function test_signature_verification_rejects_tampered_body() {
		$content = '{"id":"pur_123","status":"paid"}';
		openssl_sign( $content, $signature, $this->private_key, OPENSSL_ALGO_SHA256 );

		$this->assertFalse(
			$this->gateway->verify_callback_signature( $content . ' ', base64_encode( $signature ), $this->public_key )
		);
	}

	public function test_signature_verification_rejects_invalid_inputs() {
		$this->assertFalse( $this->gateway->verify_callback_signature( '{}', 'not-base64$$$', $this->public_key ) );
		$this->assertFalse( $this->gateway->verify_callback_signature( '{}', base64_encode( 'sig' ), '' ) );
		$this->assertFalse( $this->gateway->verify_callback_signature( '', base64_encode( 'sig' ), $this->public_key ) );
	}

	public function test_payment_validation_accepts_matching_order() {
		$method = new ReflectionMethod( 'EDD_Chip_Payments', 'validate_payment_for_order' );
		$method->setAccessible( true );

		$this->assertTrue( $method->invoke( $this->gateway, $this->valid_payment(), 42 ) );
	}

	public function test_payment_validation_rejects_mismatched_reference_id_brand_gateway_and_amount() {
		$method = new ReflectionMethod( 'EDD_Chip_Payments', 'validate_payment_for_order' );
		$method->setAccessible( true );

		$cases = array(
			'reference'  => $this->valid_payment( array( 'reference' => '43' ) ),
			'id'         => $this->valid_payment( array( 'id' => 'pur_other' ) ),
			'brand'      => $this->valid_payment( array( 'brand_id' => 'brand-2' ) ),
			'amount'     => $this->valid_payment( array( 'purchase' => array( 'total_override' => 999, 'total' => 999, 'currency' => 'MYR' ) ) ),
			'currency'   => $this->valid_payment( array( 'purchase' => array( 'total_override' => 1000, 'total' => 1000, 'currency' => 'SGD' ) ) ),
			'missing'    => $this->valid_payment( array( 'purchase' => array() ) ),
		);

		foreach ( $cases as $name => $payment ) {
			$result = $method->invoke( $this->gateway, $payment, 42 );
			$this->assertInstanceOf( WP_Error::class, $result, 'Expected rejection for ' . $name );
		}

		$GLOBALS['edd_test_payments'][42]['gateway'] = 'manual';
		$result = $method->invoke( $this->gateway, $this->valid_payment(), 42 );
		$this->assertInstanceOf( WP_Error::class, $result, 'Expected rejection for gateway mismatch' );
	}

	public function test_parse_order_reference_is_strict() {
		$method = new ReflectionMethod( 'EDD_Chip_Payments', 'parse_order_reference' );
		$method->setAccessible( true );

		$this->assertSame( 42, $method->invoke( $this->gateway, 42 ) );
		$this->assertSame( 42, $method->invoke( $this->gateway, '42' ) );
		$this->assertSame( 0, $method->invoke( $this->gateway, '42abc' ) );
		$this->assertSame( 0, $method->invoke( $this->gateway, '0' ) );
		$this->assertSame( 0, $method->invoke( $this->gateway, '' ) );
		$this->assertSame( 0, $method->invoke( $this->gateway, array() ) );
	}

	public function test_get_public_key_returns_empty_when_not_configured() {
		$this->assertSame( '', $this->gateway->get_public_key() );
	}

	public function test_can_view_receipt_requires_edd_permission_and_existing_order() {
		$method = new ReflectionMethod( 'EDD_Chip_Payments', 'can_view_receipt' );
		$method->setAccessible( true );

		$GLOBALS['edd_test_can_view_receipt'] = false;
		$this->assertFalse( $method->invoke( $this->gateway, 42 ) );

		$GLOBALS['edd_test_can_view_receipt'] = true;
		$this->assertTrue( $method->invoke( $this->gateway, 42 ) );
		$this->assertFalse( $method->invoke( $this->gateway, 999 ) );
	}

	public function test_api_client_uses_tls_verification_and_encodes_query() {
		$GLOBALS['edd_test_http']          = array();
		$GLOBALS['edd_test_http_response'] = array(
			'body'     => '{"available_payment_methods":["fpx"]}',
			'response' => array( 'code' => 200 ),
		);

		$api = new CHIP\EDD\Chip_EDD_API( 'secret key', 'brand id' );
		$res = $api->payment_methods( 'MYR', '', 1000 );

		$this->assertSame( array( 'available_payment_methods' => array( 'fpx' ) ), $res );
		$this->assertCount( 1, $GLOBALS['edd_test_http'] );
		$this->assertTrue( $GLOBALS['edd_test_http'][0]['args']['sslverify'] );
		$this->assertStringContainsString( 'brand_id=brand%20id', $GLOBALS['edd_test_http'][0]['url'] );
		$this->assertStringContainsString( 'amount=1000', $GLOBALS['edd_test_http'][0]['url'] );

		unset( $GLOBALS['edd_test_http_response'] );
	}
}
