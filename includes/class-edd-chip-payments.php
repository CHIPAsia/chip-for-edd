<?php
/**
 * EDD Chip Payments gateway class file.
 *
 * @package CHIP_For_EDD
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * CHIP payment gateway for Easy Digital Downloads.
 */
final class EDD_Chip_Payments {
	// DuitNow QR group: duitnow_qr (legacy) and dnqr (modern) are.
	// interchangeable identifiers. Merchants configure the single.
	// 'duitnow_qr' entry; the runtime resolves the group against the.
	// merchant's available methods, prioritising dnqr.
	const DUITNOW_GROUP = array( 'duitnow_qr', 'dnqr' );

	// ShopeePay group: razer_shopeepay (legacy) and shopee_pay (modern) are.
	// interchangeable identifiers. Merchants configure the single legacy.
	// 'razer_shopeepay' entry; the runtime resolves the group against the.
	// merchant's available methods, prioritising shopee_pay.
	const SHOPEE_GROUP = array( 'razer_shopeepay', 'shopee_pay' );

	/**
	 * Singleton instance.
	 *
	 * @var mixed
	 */
	private static $instance;
	/**
	 * Gateway id.
	 *
	 * @var mixed
	 */
	public $gateway_id = 'chip';
	/**
	 * CHIP API client.
	 *
	 * @var mixed
	 */
	public $client = null;
	/**
	 * Last purchase data.
	 *
	 * @var mixed
	 */
	public $purchase;
	/**
	 * Merchant secret key.
	 *
	 * @var mixed
	 */
	public $secret_key;
	/**
	 * Merchant brand id.
	 *
	 * @var mixed
	 */
	public $brand_id;
	/**
	 * Send receipt option.
	 *
	 * @var mixed
	 */
	public $send_receipt;
	/**
	 * Success redirect toggle.
	 *
	 * @var mixed
	 */
	public $success_redirect_switch;
	/**
	 * Success callback toggle.
	 *
	 * @var mixed
	 */
	public $success_callback_switch;
	/**
	 * Cached public key.
	 *
	 * @var mixed
	 */
	public $public_key;
	/**
	 * Payment method whitelist.
	 *
	 * @var mixed
	 */
	public $payment_method_whitelist;
	/**
	 * Gateway setup cache.
	 *
	 * @var mixed
	 */
	public $is_setup = null;

	/**
	 * Get_instance.
	 *
	 * @return mixed
	 */
	public static function get_instance() {
		if ( ! isset( self::$instance ) && ! ( self::$instance instanceof EDD_Chip_Payments ) ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * __construct.
	 *
	 * @return mixed
	 */
	private function __construct() {
		// Initialize all.
		$this->secret_key               = edd_get_option( 'chip_secret_key' );
		$this->brand_id                 = edd_get_option( 'chip_brand_id' );
		$this->public_key               = edd_get_option( 'chip_public_key' );
		$this->payment_method_whitelist = edd_get_option( 'chip_payment_method_whitelist' );

		// Backward-compat: migrate the legacy 'razer_shopeepay' whitelist entry to.
		// the modern 'shopee_pay' key in-memory, so merchants who saved the old key.
		// keep working without re-saving their settings. DuitNow QR is untouched.
		if ( is_array( $this->payment_method_whitelist ) ) {
			if ( in_array( 'razer_shopeepay', $this->payment_method_whitelist, true ) && ! in_array( 'shopee_pay', $this->payment_method_whitelist, true ) ) {
				$this->payment_method_whitelist = array_map(
					function ( $method ) {
						return ( 'razer_shopeepay' === $method ) ? 'shopee_pay' : $method;
					},
					$this->payment_method_whitelist
				);
			}
		}

		$this->send_receipt            = edd_get_option( 'chip_send_receipt' );
		$this->success_redirect_switch = edd_get_option( 'chip_disable_redirect' );
		$this->success_callback_switch = edd_get_option( 'chip_disable_callback' );

		// Run this separate so we can ditch as early as possible.
		$this->register();

		// Check if CHIP Gateway Active.
		if ( ! edd_is_gateway_active( $this->gateway_id ) ) {
			return;
		}

		$this->setup_client();

		$this->filters(); // Run filters.
		$this->actions(); // Call the purchase API.
	}

	/**
	 * Register.
	 *
	 * @return mixed
	 */
	private function register() {
		add_filter( 'edd_payment_gateways', array( $this, 'register_gateway' ), 1, 1 );
		add_filter( 'edd_is_gateway_setup_' . $this->gateway_id, array( $this, 'gateway_setup' ) );

		if ( is_admin() ) {
			add_filter( 'edd_settings_sections_gateways', array( $this, 'register_gateway_section' ), 1, 1 );
			add_filter( 'edd_settings_gateways', array( $this, 'register_gateway_settings' ), 1, 1 );
			add_filter( 'edd_payment_details_transaction_id-' . $this->gateway_id, array( $this, 'link_transaction_id' ), 10, 2 );
		}
	}

	/**
	 * Register gateway to EDD general.
	 *
	 * @param array $gateways Registered gateways.
	 * @return array
	 */
	public function register_gateway( $gateways ) {

		$default_chip_info = array(
			$this->gateway_id => array(
				'admin_label'    => __( 'CHIP', 'chip-for-edd' ),
				'checkout_label' => __( 'CHIP', 'chip-for-edd' ),
				'supports'       => array(),
				'icons'          => array( 'chip' ),
			),
		);

		$default_chip_info = apply_filters( 'edd_register_chip_gateway', $default_chip_info );
		$gateways          = array_merge( $gateways, $default_chip_info );

		return $gateways;
	}

	/**
	 * Register Gateway section in EDD.
	 *
	 * @param array $gateway_sections Gateway sections.
	 * @return array
	 */
	public function register_gateway_section( $gateway_sections ) {
		$gateway_sections[ $this->gateway_id ] = __( 'CHIP', 'chip-for-edd' );

		return $gateway_sections;
	}

	/**
	 * Add Chip Setting in EDD Payment Setting.
	 *
	 * @param array $gateway_settings Gateway settings.
	 * @return array
	 */
	public function register_gateway_settings( $gateway_settings ) {
		// reference: includes/admin/settings/register-settings.php.
		$default_chip_settings = array(
			'chip_settings'                 => array(
				'id'   => 'chip_settings',
				'name' => '<h3>' . __( 'CHIP Settings', 'chip-for-edd' ) . '</h3>',
				'type' => 'header',
			),
			'chip_secret_key'               => array(
				'id'   => 'chip_secret_key',
				'name' => __( 'Secret Key', 'chip-for-edd' ),
				'desc' => __( 'Secret key can be obtained from CHIP Collect Dashboard >> Developers >> Keys', 'chip-for-edd' ),
				'type' => 'text',
				'size' => 'regular',
			),
			'chip_brand_id'                 => array(
				'id'   => 'chip_brand_id',
				'name' => __( 'Brand ID', 'chip-for-edd' ),
				'desc' => __( 'Brand ID can be obtained from CHIP Collect Dashboard >> Developers >> Brands', 'chip-for-edd' ),
				'type' => 'text',
				'size' => 'regular',
			),
			'chip_payment_method_whitelist' => array(
				'id'      => 'chip_payment_method_whitelist',
				'name'    => __( 'Payment Method Whitelist', 'chip-for-edd' ),
				'desc'    => __( 'Choose payment method to enforce payment method whitelisting', 'chip-for-edd' ),
				'type'    => 'multicheck',
				'options' => array(
					'fpx'             => 'FPX',
					'fpx_b2b1'        => 'FPX B2B1',
					'mastercard'      => 'Mastercard',
					'maestro'         => 'Maestro',
					'visa'            => 'Visa',
					'razer_atome'     => 'Atome',
					'razer_grabpay'   => 'Grabpay',
					'razer_maybankqr' => 'Maybankqr',
					'shopee_pay'      => 'ShopeePay',
					'razer_tng'       => 'Tng',
					'duitnow_qr'      => 'DuitNow QR',
					'crypto_coin'     => 'Crypto Coin',
				),
			),
			'chip_send_receipt'             => array(
				'id'   => 'chip_send_receipt',
				'name' => __( 'Send Receipt', 'chip-for-edd' ),
				'desc' => __( 'Toggle on for CHIP to send receipt upon successful payment. If activated, CHIP will send purchase receipt upon payment completion.', 'chip-for-edd' ),
				'type' => 'checkbox_toggle',
			),
			'chip_troubleshooting'          => array(
				'id'            => 'chip_troubleshooting',
				'name'          => '<h3>' . __( 'Troubleshooting', 'chip-for-edd' ) . '</h3>',
				'type'          => 'header',
				'tooltip_title' => __( 'Troubleshooting', 'chip-for-edd' ),
				'tooltip_desc'  => __( 'This for troubleshooting where all of the option should be turned off', 'chip-for-edd' ),
			),
			'chip_disable_redirect'         => array(
				'id'   => 'chip_disable_redirect',
				'name' => __( 'Disable Success Redirect', 'chip-for-edd' ),
				'desc' => __( 'Toggle on for disabling success redirect. This should be disabled on production environment.', 'chip-for-edd' ),
				'type' => 'checkbox_toggle',
			),
			'chip_disable_callback'         => array(
				'id'   => 'chip_disable_callback',
				'name' => __( 'Disable Success Callback', 'chip-for-edd' ),
				'desc' => __( 'Toggle on for disabling success callback. This should be disabled on production environment.', 'chip-for-edd' ),
				'type' => 'checkbox_toggle',
			),
		);

		$default_chip_settings                 = apply_filters( 'edd_default_chip_settings', $default_chip_settings );
		$gateway_settings[ $this->gateway_id ] = $default_chip_settings;

		return $gateway_settings;
	}

	/**
	 * Load actions.
	 */
	private function actions() {
		add_action( 'edd_gateway_' . $this->gateway_id, array( $this, 'edd_purchase' ) );
		add_action( 'edd_pre_process_purchase', array( $this, 'check_config' ), 1 );
		add_action( 'edd_pre_process_purchase', array( $this, 'disable_address_requirement' ), 99999 );

		add_action( 'edd_' . $this->gateway_id . '_cc_form', '__return_false' );
	}

	/**
	 * Create a CHIP purchase and redirect to checkout.
	 *
	 * @param array $payment_data EDD payment data.
	 */
	public function edd_purchase( $payment_data ) {

		$profile   = $payment_data['user_info'];
		$full_name = $profile['first_name'] . ' ' . $profile['last_name'];

		// Convert product prices and discounts to cents.
		foreach ( $payment_data['cart_details'] as $index => $product ) {
			$payment_data['cart_details'][ $index ]['price']    = round( $product['item_price'] * 100 );
			$payment_data['cart_details'][ $index ]['discount'] = round( $product['discount'] * 100 );
		}

		// Setup payment details.
		$payment = array(
			'price'        => $payment_data['price'],
			'date'         => $payment_data['date'],
			'user_email'   => $payment_data['user_email'],
			'purchase_key' => $payment_data['purchase_key'],
			'currency'     => edd_get_currency(),
			'downloads'    => $payment_data['downloads'],
			'cart_details' => $payment_data['cart_details'],
			'user_info'    => $payment_data['user_info'],
			'status'       => 'pending',
			'gateway'      => $this->gateway_id,
		);

		// Record the pending payment (Insert into database) - Generate order ID.
		$payment_id = edd_insert_payment( $payment );

		// Set callback_url based on meta.
		$redirect_url = add_query_arg(
			array(
				'payment-redirect' => 'chip',
				'identifier'       => $payment_id,
				'edd-gateway'      => $this->gateway_id,
			),
			trailingslashit( home_url() )
		);
		$callback_url = add_query_arg( array( 'payment-confirmation' => 'chip' ), trailingslashit( home_url() ) );

		// Set Params.
		$whitelist = is_array( $this->payment_method_whitelist ) ? array_keys( $this->payment_method_whitelist ) : array();
		$params    = array(
			'success_callback'         => $callback_url,
			'success_redirect'         => $redirect_url,
			'failure_redirect'         => $redirect_url,
			'cancel_redirect'          => $redirect_url,
			'send_receipt'             => $this->send_receipt,
			'creator_agent'            => 'EDD: ' . EDD_CHIP_MODULE_VERSION,
			'reference'                => $payment_id,
			'platform'                 => 'edd',
			'purchase'                 => array(
				'total_override' => round( $payment['price'] * 100 ),
				'timezone'       => edd_get_timezone_id(),
				'currency'       => edd_get_currency(),
				'products'       => $payment_data['cart_details'],
			),
			'brand_id'                 => $this->brand_id,
			'client'                   => array(
				'email'     => $profile['email'],
				'full_name' => substr( $full_name, 0, 128 ),
			),
			'payment_method_whitelist' => $whitelist,
		);

		// Resolve the payment method groups (DuitNow QR: duitnow_qr / dnqr; ShopeePay:.
		// razer_shopeepay / shopee_pay) against the merchant's available payment methods,.
		// prioritising the modern identifier in each group. Only touches the whitelist.
		// when a group member is configured; otherwise returns it unchanged.
		$params['payment_method_whitelist'] = $this->resolve_payment_method_groups(
			$params['payment_method_whitelist'],
			edd_get_currency(),
			round( $payment['price'] * 100 )
		);

		foreach ( array( 'razer_atome', 'razer_grabpay', 'razer_tng', 'razer_shopeepay', 'razer_maybankqr' ) as $ewallet ) {
			if ( in_array( $ewallet, $params['payment_method_whitelist'], true ) ) {
				if ( ! in_array( 'razer', $params['payment_method_whitelist'], true ) ) {
					$params['payment_method_whitelist'][] = 'razer';
					break;
				}
			}
		}

		$chip = $this->client; // Instance of the CHIP API client.

		if ( $this->success_redirect_switch ) {
			unset( $params['success_redirect'] );
		}

		if ( $this->success_callback_switch ) {
			unset( $params['success_callback'] );
		}

		$params = apply_filters( 'edd_gateway_' . $this->gateway_id . '_purchase_params', $params, $this );

		if ( empty( $chip ) ) {
			edd_set_error( 'chip_gateway_not_configured', __( 'There is an error with the CHIP configuration.', 'chip-for-edd' ) );
			edd_send_back_to_checkout( '?payment-mode=chip' );
			return;
		}

		$purchase = $chip->create_payment( $params );

		if ( ! is_array( $purchase ) || empty( $purchase['id'] ) || empty( $purchase['checkout_url'] ) ) {
			edd_debug_log( '[ERROR] Unable to create CHIP purchase for order #' . $payment_id );
			edd_set_error( 'chip_failed_to_create_purchase', __( 'There is an error creating the payment. Please try again.', 'chip-for-edd' ) );
			edd_send_back_to_checkout( '?payment-mode=chip' );
			return;
		}

		$checkout_url  = esc_url_raw( (string) $purchase['checkout_url'], array( 'https' ) );
		$checkout_host = wp_parse_url( $checkout_url, PHP_URL_HOST );

		if ( '' === $checkout_url || ! is_string( $checkout_host ) || ( 'chip-in.asia' !== $checkout_host && '.chip-in.asia' !== substr( $checkout_host, -13 ) ) ) {
			edd_debug_log( '[ERROR] CHIP returned an unexpected checkout URL for order #' . $payment_id );
			edd_set_error( 'chip_failed_to_create_purchase', __( 'There is an error creating the payment. Please try again.', 'chip-for-edd' ) );
			edd_send_back_to_checkout( '?payment-mode=chip' );
			return;
		}

		edd_set_payment_transaction_id( $payment_id, $purchase['id'], $payment_data['price'] );

		edd_debug_log( '[INFO] Adding meta for edd_chip_redirect, Order ID #' . $payment_id . ' with CHIP ID ' . $purchase['id'] );

		// Redirect to CHIP checkout_url.
		// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Target is validated to the CHIP https host above.
		wp_redirect( $checkout_url );
		exit;
	}

	// Resolve the payment method groups (DuitNow QR: duitnow_qr / dnqr; ShopeePay:.
	// razer_shopeepay / shopee_pay) against the merchant's available payment methods,.
	// prioritising the modern identifier in each group.
	//
	/**
	 * Resolve payment method groups against the merchant's available methods.
	 *
	 * @param array  $whitelist Configured payment method keys.
	 * @param string $currency  Currency code.
	 * @param int    $amount    Amount in cents.
	 * @return array
	 */
	private function resolve_payment_method_groups( $whitelist, $currency, $amount ) {
		// Each entry: the interchangeable-identifier group, plus the preferred.
		// (modern) member. Legacy identifier is used only as a fallback.
		$groups = array(
			array(
				'members'   => self::DUITNOW_GROUP,
				'preferred' => 'dnqr',
			),
			array(
				'members'   => self::SHOPEE_GROUP,
				'preferred' => 'shopee_pay',
			),
		);

		// 1. Short-circuit: no configured group member -> unchanged, no API call.
		$configured_groups = array();
		foreach ( $groups as $group ) {
			if ( count( array_intersect( $whitelist, $group['members'] ) ) > 0 ) {
				$configured_groups[] = $group;
			}
		}

		if ( empty( $configured_groups ) ) {
			return $whitelist;
		}

		// 2. Expand all configured groups in-memory.
		$expanded = $whitelist;
		foreach ( $configured_groups as $group ) {
			$expanded = array_merge( $expanded, $group['members'] );
		}
		$expanded = array_values( array_unique( $expanded ) );

		// 3. Cache key: brand + currency + amount-bucket (round to 100-sen steps).
		$cache_key = 'chip_pm_' . md5( $this->brand_id . '|' . $currency . '|' . intval( $amount / 100 ) );

		// 3. Try cache; on miss call /payment_methods/ once.
		$available = get_transient( $cache_key );
		if ( false === $available ) {
			$response = $this->client->payment_methods( $currency, '', $amount ); // No language param.
			if ( ! is_array( $response ) || ! isset( $response['available_payment_methods'] ) ) {
				// 4. API failed -> fall back to the expanded whitelist.
				return $expanded;
			}
			$available = $response['available_payment_methods'];
			set_transient( $cache_key, $available, 30 * MINUTE_IN_SECONDS );
		}

		// 5-6. Resolve each configured group against the merchant's methods,.
		// keeping the modern identifier when available, else falling back.
		// to the legacy identifier.
		$resolved = array();
		foreach ( $configured_groups as $group ) {
			$preferred = $group['preferred'];
			$legacy    = array_values( array_diff( $group['members'], array( $preferred ) ) );

			if ( in_array( $preferred, $available, true ) ) {
				$resolved_group = array( $preferred );
			} else {
				$resolved_group = array_values( array_intersect( $legacy, $available ) );
			}

			$resolved = array_merge( $resolved, $resolved_group );
		}

		// 7. Build final whitelist: original entries (group members stripped) + resolved groups.
		$all_group_members = array_merge( self::DUITNOW_GROUP, self::SHOPEE_GROUP );
		$final             = array_values( array_diff( $expanded, $all_group_members ) );
		$final             = array_merge( $final, $resolved );

		return $final;
	}

	/**
	 * Verify an X-Signature header value against a PEM public key.
	 *
	 * @param string $content   Raw callback body.
	 * @param string $signature Base64 signature header.
	 * @param string $public_key PEM public key.
	 * @return bool
	 */
	public function verify_callback_signature( $content, $signature, $public_key ) {
		if ( ! is_string( $content ) || '' === $content || ! is_string( $signature ) || '' === $signature ) {
			return false;
		}

		if ( ! is_string( $public_key ) || false === strpos( $public_key, 'BEGIN PUBLIC KEY' ) ) {
			return false;
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- RSA signature is base64 encoded by the gateway.
		$decoded_signature = base64_decode( $signature, true );

		if ( false === $decoded_signature ) {
			return false;
		}

		return 1 === openssl_verify( $content, $decoded_signature, $public_key, 'sha256WithRSAEncryption' );
	}

	/**
	 * Check that a purchase payload belongs to an EDD order.
	 *
	 * @param array $payment  Decoded CHIP purchase payload.
	 * @param int   $order_id EDD payment id.
	 * @return true|WP_Error
	 */
	private function validate_payment_for_order( $payment, $order_id ) {
		if ( ! is_array( $payment ) ) {
			return new WP_Error( 'chip_invalid_payment', __( 'Invalid payment data received from CHIP.', 'chip-for-edd' ) );
		}

		$payment_id = isset( $payment['id'] ) && is_scalar( $payment['id'] ) ? (string) $payment['id'] : '';
		$reference  = isset( $payment['reference'] ) && is_scalar( $payment['reference'] ) ? (string) $payment['reference'] : '';

		if ( '' === $payment_id || '' === $reference ) {
			return new WP_Error( 'chip_missing_payment_id', __( 'Payment response has no purchase id or reference.', 'chip-for-edd' ) );
		}

		if ( (string) $order_id !== $reference ) {
			return new WP_Error( 'chip_reference_mismatch', __( 'Payment reference does not match this order.', 'chip-for-edd' ) );
		}

		$stored_payment_id = (string) edd_get_payment_transaction_id( $order_id );

		if ( '' === $stored_payment_id || $payment_id !== $stored_payment_id ) {
			return new WP_Error( 'chip_payment_mismatch', __( 'Payment does not belong to this order.', 'chip-for-edd' ) );
		}

		if ( function_exists( 'edd_get_payment_gateway' ) && (string) edd_get_payment_gateway( $order_id ) !== $this->gateway_id ) {
			return new WP_Error( 'chip_gateway_mismatch', __( 'Order was not placed with CHIP.', 'chip-for-edd' ) );
		}

		if ( ! $this->payment_brand_matches( $payment ) ) {
			return new WP_Error( 'chip_brand_mismatch', __( 'Payment belongs to another brand.', 'chip-for-edd' ) );
		}

		return $this->payment_matches_order_amount( $payment, $order_id );
	}

	/**
	 * Check that a purchase payload's brand matches this gateway's brand.
	 *
	 * @param array $payment Decoded purchase payload.
	 * @return bool
	 */
	private function payment_brand_matches( $payment ) {
		$payload_brand = isset( $payment['brand_id'] ) && is_scalar( $payment['brand_id'] ) ? strtolower( (string) $payment['brand_id'] ) : '';
		$own_brand     = strtolower( (string) $this->brand_id );

		if ( '' === $payload_brand || '' === $own_brand ) {
			return true;
		}

		return $payload_brand === $own_brand;
	}

	/**
	 * Check that a paid purchase total and currency match the EDD order.
	 *
	 * @param array $payment  Decoded purchase payload.
	 * @param int   $order_id EDD payment id.
	 * @return true|WP_Error
	 */
	private function payment_matches_order_amount( $payment, $order_id ) {
		$currency   = isset( $payment['purchase']['currency'] ) && is_scalar( $payment['purchase']['currency'] ) ? strtoupper( (string) $payment['purchase']['currency'] ) : '';
		$candidates = array();

		foreach ( array( 'total_override', 'total' ) as $field ) {
			if ( isset( $payment['purchase'][ $field ] ) && is_numeric( $payment['purchase'][ $field ] ) ) {
				$candidates[] = (int) round( (float) $payment['purchase'][ $field ] );
			}
		}

		$order_total    = (int) round( (float) edd_get_payment_amount( $order_id ) * 100 );
		$order_currency = strtoupper( (string) edd_get_payment_currency_code( $order_id ) );

		if ( '' === $currency || '' === $order_currency || empty( $candidates ) ) {
			return new WP_Error( 'chip_amount_missing', __( 'Payment response has no amount or currency to verify.', 'chip-for-edd' ) );
		}

		if ( in_array( $order_total, $candidates, true ) && $order_currency === $currency ) {
			return true;
		}

		return new WP_Error( 'chip_amount_mismatch', __( 'Paid amount or currency does not match the order.', 'chip-for-edd' ) );
	}

	/**
	 * Parse a strict positive integer order reference.
	 *
	 * @param mixed $reference Raw reference.
	 * @return int Order id, or 0 when invalid.
	 */
	private function parse_order_reference( $reference ) {
		if ( ! is_int( $reference ) && ! is_string( $reference ) ) {
			return 0;
		}

		$reference = (string) $reference;

		if ( ! preg_match( '/\A[1-9][0-9]*\z/', $reference ) ) {
			return 0;
		}

		return (int) $reference;
	}

	/**
	 * Get webhook from CHIP.
	 */
	public static function edd_chip_listener() {
		// Bail out if EDD is not available.
		if ( ! function_exists( 'edd_is_gateway_active' ) ) {
			return;
		}

		// External gateway callback: no nonce exists; authenticated by X-Signature.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['payment-confirmation'] ) || 'chip' !== sanitize_text_field( wp_unslash( $_GET['payment-confirmation'] ) ) ) {
			return;
		}

		edd_debug_log( '[INFO] Payment Confirmation (edd_chip_listener) callback started' );

		if ( ! isset( $_SERVER['HTTP_X_SIGNATURE'] ) ) {
			edd_debug_log( '[INFO] No X Signature received from headers' );
			return;
		}

		$instance  = self::get_instance();
		$content   = file_get_contents( 'php://input' );
		$signature = sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_SIGNATURE'] ) );
		$key       = $instance->get_public_key();

		if ( '' === $key ) {
			edd_die( 'Callback verification unavailable', 'CHIP', 503 );
		}

		if ( ! $instance->verify_callback_signature( $content, $signature, $key ) ) {
			$key = $instance->get_public_key( true );
			if ( '' === $key ) {
				edd_die( 'Callback verification unavailable', 'CHIP', 503 );
			}

			if ( ! $instance->verify_callback_signature( $content, $signature, $key ) ) {
				edd_debug_log( '[INFO] Invalid X Signature' );
				edd_die( 'Invalid X Signature', 'CHIP', 403 );
			}
		}

		$decoded_content = json_decode( $content, true );

		if ( ! is_array( $decoded_content ) || ! isset( $decoded_content['status'] ) || ! is_scalar( $decoded_content['status'] ) ) {
			edd_die( 'Invalid callback payload', 'CHIP', 400 );
		}

		$status = (string) $decoded_content['status'];

		if ( 'paid' !== $status ) {
			edd_die( 'Callback received', 'CHIP', 200 );
		}

		$order_id = $instance->parse_order_reference( isset( $decoded_content['reference'] ) ? $decoded_content['reference'] : '' );

		if ( 0 === $order_id ) {
			edd_die( 'Invalid payment reference', 'CHIP', 400 );
		}

		$check = $instance->validate_payment_for_order( $decoded_content, $order_id );

		if ( is_wp_error( $check ) ) {
			edd_debug_log( '[INFO] Rejected callback for order #' . $order_id . ': ' . $check->get_error_message() );
			edd_die( 'Invalid callback payment', 'CHIP', 400 );
		}

		if ( ! $instance->get_lock( $order_id ) ) {
			edd_die( 'Another request is processing this order. Please retry.', 'CHIP', 503 );
		}

		$previous_payment_status = edd_get_payment_status( $order_id );
		$new_status              = 'complete';

		if ( in_array( $previous_payment_status, array( 'refunded', 'revoked' ), true ) ) {
			$instance->release_lock( $order_id );
			edd_debug_log( '[INFO] Ignoring callback for ' . $previous_payment_status . ' order #' . $order_id );
			edd_die( 'Order is no longer payable', 'CHIP', 409 );
		}

		if ( $previous_payment_status !== $new_status ) {
			edd_debug_log( '[INFO] Updating payment status for Order ID #' . $order_id . ' from ' . strtoupper( (string) $previous_payment_status ) . ' to ' . strtoupper( $new_status ) );
			edd_update_payment_status( $order_id, $new_status );
		}

		$instance->release_lock( $order_id );

		edd_die( 'Callback processed successfully', 'CHIP', 200 );
	}

	/**
	 * Redirect from CHIP payment gateway.
	 */
	public static function edd_chip_redirect() {
		// Bail out if EDD is not available.
		if ( ! function_exists( 'edd_is_gateway_active' ) ) {
			return;
		}

		// External browser return: no nonce exists; verified against the gateway API.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['payment-redirect'] ) || 'chip' !== sanitize_text_field( wp_unslash( $_GET['payment-redirect'] ) ) ) {
			return;
		}

		edd_debug_log( '[INFO] Parameter payment-redirect or payment-redirect=chip requested' );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified by API lookup below.
		$identifier = isset( $_GET['identifier'] ) ? sanitize_text_field( wp_unslash( $_GET['identifier'] ) ) : '';

		if ( ! preg_match( '/\A[1-9][0-9]*\z/', $identifier ) ) {
			edd_debug_log( '[INFO] Invalid Order ID format in parameter identifier' );
			return;
		}

		$order_id = (int) $identifier;
		$chip_id  = edd_get_payment_transaction_id( $order_id );

		if ( empty( $chip_id ) ) {
			edd_debug_log( '[INFO] CHIP ID of Order ID #' . $order_id . ' does not exist in meta' );
			return;
		}

		$instance = self::get_instance();

		if ( empty( $instance->client ) ) {
			edd_debug_log( '[ERROR] CHIP client is not configured' );
			return;
		}

		$payment = $instance->client->get_payment( $chip_id );

		if ( ! is_array( $payment ) || ! isset( $payment['status'] ) ) {
			edd_debug_log( '[ERROR] Invalid payment response from CHIP API for order #' . $order_id );
			$instance->redirect_to_failure();
			return;
		}

		$instance->update_order_status( $payment, $order_id );
	}

	/**
	 * Whether the current requester may view the receipt for an order.
	 *
	 * The browser return has no nonce, so an authenticated owner or the order's
	 * own checkout session is required before redirecting to the receipt URL.
	 *
	 * @param int $order_id EDD payment id.
	 * @return bool
	 */
	private function can_view_receipt( $order_id ) {
		if ( ! function_exists( 'edd_get_order' ) || ! function_exists( 'edd_can_view_receipt' ) ) {
			return false;
		}

		$order = edd_get_order( $order_id );

		if ( ! $order ) {
			return false;
		}

		return (bool) edd_can_view_receipt( $order );
	}

	/**
	 * Redirect to the configured failure page.
	 */
	private function redirect_to_failure() {
		$failure_page = edd_get_option( 'failure_page' );

		if ( ! empty( $failure_page ) ) {
			edd_redirect( get_permalink( $failure_page ) );
			return;
		}

		edd_redirect( home_url( '/' ) );
	}

	/**
	 * Change the EDD order status from a gateway payment payload.
	 *
	 * @param array $payment  Decoded CHIP purchase payload.
	 * @param int   $order_id EDD payment id.
	 */
	public function update_order_status( $payment, $order_id ) {
		edd_debug_log( '[INFO] Checking and updating order status (function: update_order_status())' );

		$order_id = $this->parse_order_reference( $order_id );

		if ( 0 === $order_id ) {
			$this->redirect_to_failure();
			return;
		}

		$check = $this->validate_payment_for_order( $payment, $order_id );

		if ( is_wp_error( $check ) ) {
			edd_debug_log( '[INFO] Rejected redirect for order #' . $order_id . ': ' . $check->get_error_message() );
			$this->redirect_to_failure();
			return;
		}

		if ( ! $this->get_lock( $order_id ) ) {
			edd_debug_log( '[ERROR] Could not lock order #' . $order_id );
			$this->redirect_to_failure();
			return;
		}

		$previous_payment_status = edd_get_payment_status( $order_id );
		$status                  = isset( $payment['status'] ) && is_scalar( $payment['status'] ) ? (string) $payment['status'] : '';

		if ( ! empty( $previous_payment_status ) ) {
			if ( 'paid' === $status ) {
				$new_status = 'complete';

				if ( $previous_payment_status !== $new_status && ! in_array( $previous_payment_status, array( 'refunded', 'revoked' ), true ) ) {
					edd_debug_log( '[INFO] Updating payment status for Order ID #' . $order_id . ' from ' . strtoupper( (string) $previous_payment_status ) . ' to ' . strtoupper( $new_status ) );
					edd_update_payment_status( $order_id, $new_status );
				}

				$this->release_lock( $order_id );
				edd_debug_log( '[INFO] Sending to success page' );
				edd_empty_cart();

				if ( $this->can_view_receipt( $order_id ) ) {
					edd_redirect( edd_get_receipt_page_uri( $order_id ) );
					return;
				}

				edd_debug_log( '[INFO] Receipt redirect skipped for order #' . $order_id . ': requester cannot view receipt' );
				$success_page = edd_get_option( 'success_page', 0 );
				edd_redirect( ! empty( $success_page ) ? get_permalink( $success_page ) : home_url( '/' ) );
				return;
			} elseif ( 'error' === $status ) {
				$new_status = 'failed';

				if ( $previous_payment_status !== $new_status ) {
					edd_debug_log( '[INFO] Updating payment status for Order ID #' . $order_id . ' from ' . strtoupper( (string) $previous_payment_status ) . ' to ' . strtoupper( $new_status ) );
					edd_update_payment_status( $order_id, $new_status );
				}

				edd_debug_log( '[INFO] Redirecting to failure page' );
			} elseif ( 'viewed' === $status || 'overdue' === $status ) {
				edd_debug_log( '[INFO] Payment Status in CHIP API: ' . $status );
			}
		} else {
			edd_debug_log( '[INFO] Payment Status in DB is empty' );
		}

		$this->release_lock( $order_id );
		$this->redirect_to_failure();
	}

	/**
	 * Get the account public key used to verify X-Signature.
	 *
	 * @param bool $force_refresh Whether to bypass the cached option.
	 * @return string PEM public key, or empty string when unavailable.
	 */
	public function get_public_key( $force_refresh = false ) {
		$public_key = $force_refresh ? '' : edd_get_option( 'chip_public_key', '' );

		if ( is_string( $public_key ) && false !== strpos( $public_key, 'BEGIN PUBLIC KEY' ) ) {
			return $public_key;
		}

		if ( empty( $this->client ) ) {
			return '';
		}

		$fetched = $this->client->public_key();

		if ( ! is_string( $fetched ) || '' === $fetched ) {
			return '';
		}

		$public_key = str_replace( '\n', "\n", trim( $fetched, "\" \t\n\r\0\x0B" ) );

		if ( false === strpos( $public_key, 'BEGIN PUBLIC KEY' ) ) {
			return '';
		}

		edd_debug_log( '[INFO] Public key empty, updating new public key' );
		edd_update_option( 'chip_public_key', $public_key );

		return $public_key;
	}

	/**
	 * Register filters.
	 */
	public function filters() {
		add_filter( 'edd_settings_gateways-chip_sanitize', array( $this, 'reset_public_key' ) );
		add_filter( 'edd_purchase_form_required_fields', array( $this, 'purchase_form_required_fields' ), 9999 );
	}

	/**
	 * Reset public_key when user saves CHIP settings.
	 *
	 * @param mixed $input Settings input.
	 * @return mixed
	 */
	public function reset_public_key( $input ) {
		if ( is_array( $input ) ) {
			$input['chip_public_key'] = '';
		}

		return $input;
	}

	/**
	 * Check gateway setup requirements.
	 *
	 * @param bool $is_setup Current setup state.
	 * @return bool
	 */
	public function gateway_setup( $is_setup ) {
		$chip_settings = array(
			'chip_secret_key',
			'chip_brand_id',
		);

		foreach ( $chip_settings as $key ) {
			if ( empty( edd_get_option( $key, '' ) ) ) {
				$is_setup = false;
				break;
			}
		}

		return $is_setup;
	}

	/**
	 * Validate gateway configuration before checkout.
	 */
	public function check_config() {
		$is_enabled = edd_is_gateway_active( $this->gateway_id );

		if ( ( ! $is_enabled || false === $this->is_setup() ) && edd_get_chosen_gateway() === $this->gateway_id ) {
			edd_set_error( 'chip_gateway_not_configured', __( 'There is an error with the CHIP configuration.', 'chip-for-edd' ) );
		}
	}

	/**
	 * Whether the gateway is configured.
	 *
	 * @return bool
	 */
	public function is_setup() {
		if ( ! is_null( $this->is_setup ) ) {
			return $this->is_setup;
		}

		$this->is_setup = edd_is_gateway_setup( $this->gateway_id );

		return $this->is_setup;
	}

	/**
	 * Set up the CHIP API client.
	 */
	public function setup_client() {
		if ( ! $this->is_setup() ) {
			return;
		}

		$config = array(
			'secret_key' => edd_get_option( 'chip_secret_key', '' ),
			'brand_id'   => edd_get_option( 'chip_brand_id', '' ),
		);

		$config = apply_filters( 'edd_chip_client_config', $config );

		$this->client = new CHIP\EDD\Chip_EDD_API( $config['secret_key'], $config['brand_id'] );
	}

	/**
	 * Disable billing address requirement for CHIP checkout.
	 */
	public function disable_address_requirement() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- EDD checkout handles its own nonce.
		$gateway = isset( $_REQUEST['edd-gateway'] ) ? sanitize_key( wp_unslash( $_REQUEST['edd-gateway'] ) ) : '';

		if ( '' !== $gateway && $this->gateway_id === $gateway ) {
			add_filter( 'edd_require_billing_address', '__return_false', 9999 );
		}
	}

	/**
	 * Required checkout fields for CHIP.
	 *
	 * @return array
	 */
	public function purchase_form_required_fields() {
		return array(
			'edd_email' => array(
				'error_id'      => 'invalid_email',
				'error_message' => __( 'Please enter a valid email address', 'chip-for-edd' ),
			),
		);
	}

	/**
	 * Render the CHIP receipt link for a transaction id.
	 *
	 * @param string $transaction_id Transaction id.
	 * @param int    $payment_id     Payment id.
	 * @return string
	 */
	public function link_transaction_id( $transaction_id, $payment_id ) {
		unset( $payment_id );
		$url             = 'https://gate.chip-in.asia/p/' . rawurlencode( (string) $transaction_id ) . '/receipt/';
		$transaction_url = '<a href="' . esc_url( $url ) . '" target="_blank">' . esc_html( $transaction_id ) . '</a>';

		return apply_filters( 'edd_' . $this->gateway_id . '_link_payment_details_transaction_id', $transaction_url );
	}

	/**
	 * Acquire a MySQL advisory lock for an order.
	 *
	 * @param int $order_id EDD payment id.
	 * @return bool
	 */
	public function get_lock( $order_id ) {
		global $wpdb;

		$order_id = absint( $order_id );

		if ( 0 === $order_id ) {
			return false;
		}

		$lock_name = 'edd_chip_payment_' . $order_id;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Connection-scoped MySQL advisory lock.
		$acquired = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 15)', $lock_name ) );

		return '1' === (string) $acquired;
	}

	/**
	 * Release a MySQL advisory lock for an order.
	 *
	 * @param int $order_id EDD payment id.
	 */
	public function release_lock( $order_id ) {
		global $wpdb;

		$order_id = absint( $order_id );

		if ( 0 === $order_id ) {
			return;
		}

		$lock_name = 'edd_chip_payment_' . $order_id;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Connection-scoped MySQL advisory lock.
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
	}

	/**
	 * Load the gateway singleton when EDD is active.
	 */
	public static function load_class_chip_edd() {
		if ( function_exists( 'edd_is_gateway_active' ) ) {
			self::get_instance();
		}
	}
}
