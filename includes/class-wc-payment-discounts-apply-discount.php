<?php
/**
 * Apply discounts on checkout
 *
 * @package WC_Payment_Discounts/Classes
 * @since   3.0.0
 * @version 3.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * WC_Payment_Discounts_Apply_Discount class.
 */
class WC_Payment_Discounts_Apply_Discount {

	/**
	 * Guard against recursive calls while the coupons are updated.
	 *
	 * @var bool
	 */
	protected $updating_coupons = false;

	/**
	 * Initialize the actions.
	 */
	public function __construct() {
		// Load public-facing JavaScript.
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_scripts' ) );

		// Apply the discounts before the totals are calculated, so that the grand
		// total includes the discount (required by the Store API/blocks checkout,
		// which only calculates the totals once per request).
		add_action( 'woocommerce_before_calculate_totals', array( $this, 'add_discount' ), 10 );

		// Display the discount in payment gateways titles.
		add_filter( 'woocommerce_gateway_title', array( $this, 'payment_method_title' ), 10, 2 );

		// Fix salved payment method title and update the cart discount total.
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'update_order_data' ), 10 );
	}

	/**
	 * Register and enqueues public-facing JavaScript files.
	 */
	public function enqueue_scripts() {
		if ( is_checkout() ) {
			$suffix = defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ? '' : '.min';
			wp_enqueue_script( 'woocommerce-payment-discounts', plugins_url( 'assets/js/frontend/update-checkout' . $suffix . '.js', plugin_dir_path( __FILE__ ) ), array( 'wc-checkout' ), WC_Payment_Discounts::VERSION );
		}
	}

	/**
	 * Display the discount in payment method title.
	 *
	 * @param  string $title Gateway title.
	 * @param  string $id    Gateway ID.
	 *
	 * @return string
	 */
	public function payment_method_title( $title, $id ) {
		if ( ! is_checkout() && ! ( defined( 'DOING_AJAX' ) && DOING_AJAX ) ) {
			return $title;
		}

		$settings = get_option( 'woocommerce_payment_discounts' );

		if ( isset( $settings[ $id ]['amount'] ) && 0 < $settings[ $id ]['amount'] ) {
			$amount = $settings[ $id ]['amount'];

			if ( strstr( $amount, '%' ) ) {
				$value = $amount;
			} else {
				$value = wc_price( $amount );
			}

			$title .= ' <small>(' . sprintf( __( '%s off', 'woocommerce-payment-discounts' ), $value ) . ')</small>';
		}

		return $title;
	}

	/**
	 * Sync the payment coupons applied to the cart.
	 *
	 * Adds the coupon for the chosen payment method and removes any other coupon
	 * created by this plugin. Never triggers a nested WC_Cart::calculate_totals()
	 * call: doing so while the totals are being calculated makes WooCommerce
	 * overwrite the cart total with the value calculated before the coupon was
	 * applied (the line items would show the discount, the grand total would not).
	 *
	 * @param  WC_Cart $cart Cart object.
	 * @param  string  $keep Coupon code that must stay applied (empty to remove all).
	 * @return bool          True when the applied coupons changed.
	 */
	protected function update_payment_coupons( $cart, $keep = '' ) {
		$keep     = '' !== $keep ? wc_format_coupon_code( $keep ) : '';
		$has_keep = false;
		$changed  = false;

		$this->updating_coupons = true;

		// Keep WooCommerce from recalculating the totals in the middle of a calculation.
		remove_action( 'woocommerce_applied_coupon', array( $cart, 'calculate_totals' ), 20 );
		remove_action( 'woocommerce_removed_coupon', array( $cart, 'calculate_totals' ), 20 );

		// These coupons are not applied by the customer, so no notices about them.
		add_filter( 'woocommerce_coupon_message', '__return_empty_string', 99 );
		add_filter( 'woocommerce_coupon_error', '__return_empty_string', 99 );

		try {
			foreach ( $cart->get_applied_coupons() as $code ) {
				if ( 'wcpd_' !== substr( $code, 0, 5 ) ) {
					continue;
				}

				if ( $code === $keep ) {
					$has_keep = true;
					continue;
				}

				$cart->remove_coupon( $code );
				$changed = true;
			}

			if ( '' !== $keep && ! $has_keep ) {
				$changed = $cart->apply_coupon( $keep ) || $changed;
			}
		} finally {
			remove_filter( 'woocommerce_coupon_message', '__return_empty_string', 99 );
			remove_filter( 'woocommerce_coupon_error', '__return_empty_string', 99 );

			add_action( 'woocommerce_applied_coupon', array( $cart, 'calculate_totals' ), 20, 0 );
			add_action( 'woocommerce_removed_coupon', array( $cart, 'calculate_totals' ), 20, 0 );

			$this->updating_coupons = false;
		}

		return $changed;
	}

	/**
	 * Remove payment coupons.
	 *
	 * @param  WC_Cart $cart Cart object.
	 * @param  string  $skip Payment method ID to skip during remotion.
	 * @return bool
	 */
	protected function remove_payment_coupons( $cart, $skip = '' ) {
		return $this->update_payment_coupons( $cart, $skip );
	}

	/**
	 * Add discount.
	 *
	 * @param WC_Cart $cart Cart object.
	 */
	public function add_discount( $cart ) {
		if ( ( is_admin() && ! defined( 'DOING_AJAX' ) ) || is_cart() ) {
			return;
		}

		// Bail out while the coupons are being updated by this plugin.
		if ( $this->updating_coupons ) {
			return;
		}

		if ( ! is_a( $cart, 'WC_Cart' ) || ! WC()->session ) {
			return;
		}

		// Gets the settings.
		$settings = (array) get_option( 'woocommerce_payment_discounts', array() );

		// Always set coupons calculation as enabled.
		add_filter( 'woocommerce_coupons_enabled', '__return_true' );

		$payment_method = (string) WC()->session->get( 'chosen_payment_method' );
		$amount         = isset( $settings[ $payment_method ]['amount'] ) ? $settings[ $payment_method ]['amount'] : 0;
		$gateways       = WC()->payment_gateways() ? WC()->payment_gateways->payment_gateways() : array();

		if ( ! apply_filters( 'wc_payment_discounts_apply_discount', 0 < (float) $amount, $cart ) || ! isset( $gateways[ $payment_method ] ) ) {
			// No discount for the chosen method: make sure no payment coupon is left behind.
			$this->update_payment_coupons( $cart );
			return;
		}

		// Gets the gateway coupon and applies it, removing any other payment coupon.
		$coupon = WC_Payment_Discounts_Coupons::get_coupon( $gateways[ $payment_method ]->id, array( 'amount' => $amount ) );

		$this->update_payment_coupons( $cart, $coupon->get_code() );
	}

	/**
	 * Remove the discount in the payment method title.
	 *
	 * @param int $order_id Order ID.
	 */
	public function update_order_data( $order_id ) {
		$order = wc_get_order( $order_id );

		if ( ! $order ) {
			return;
		}

		$payment_method_title     = $order->get_payment_method_title();
		$new_payment_method_title = trim( preg_replace( '/<small>.*<\/small>/', '', $payment_method_title ) );

		if ( $new_payment_method_title === $payment_method_title ) {
			return;
		}

		// Save the new payment method title.
		$order->set_payment_method_title( $new_payment_method_title );
		$order->save();
	}
}

new WC_Payment_Discounts_Apply_Discount();
