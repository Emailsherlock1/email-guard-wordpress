<?php
/**
 * Guards WooCommerce checkout and account registration.
 *
 * @package HostSherlock\EmailGuardWp
 */

namespace HostSherlock\EmailGuardWp\Adapters;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use HostSherlock\EmailGuardWp\GuardService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Two surfaces, one adapter: the billing email at checkout and the email on
 * the account registration form (woocommerce_registration_errors).
 *
 * Checkout has two entry points. The classic shortcode checkout fires
 * woocommerce_after_checkout_validation; the Checkout block (the default for
 * new stores since WooCommerce 8.3) posts to the Store API and fires only
 * woocommerce_store_api_checkout_update_order_from_request. Both go through
 * the same GuardService::check(), so policy, decision log and telemetry are
 * the same. Flagged addresses pass.
 */
class WooCommerceAdapter implements AdapterInterface {

	/** @var GuardService */
	private $service;

	/**
	 * @return string
	 */
	public function id() {
		return 'woocommerce';
	}

	/**
	 * @return string
	 */
	public function label() {
		return __( 'WooCommerce checkout and registration', 'hostsherlock-email-guard' );
	}

	/**
	 * @return bool
	 */
	public function is_available() {
		return class_exists( 'WooCommerce' );
	}

	/**
	 * @param GuardService $service The shared guard service.
	 */
	public function register( GuardService $service ) {
		$this->service = $service;
		add_action( 'woocommerce_after_checkout_validation', array( $this, 'validate_checkout' ), 20, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'validate_store_api_checkout' ), 20, 2 );
		add_filter( 'woocommerce_registration_errors', array( $this, 'filter_registration_errors' ), 20, 3 );
	}

	/**
	 * @param array     $data   Posted checkout data.
	 * @param \WP_Error $errors Checkout validation errors so far.
	 */
	public function validate_checkout( $data, $errors ) {
		$email    = isset( $data['billing_email'] ) ? (string) $data['billing_email'] : '';
		$decision = $this->service->check( $email, $this->id() );
		if ( $decision->is_denied() ) {
			$errors->add( 'hostsherlock_email_guard_denied', $decision->message(), array( 'id' => 'billing_email' ) );
		}
	}

	/**
	 * Block checkout (Store API). WooCommerce turns a RouteException thrown
	 * here into an error response, which the Checkout block shows as a
	 * notice, and the order is not placed.
	 *
	 * @param \WC_Order        $order   The draft order, billing address already set from the request.
	 * @param \WP_REST_Request $request The Store API checkout request.
	 * @throws RouteException When the billing email is denied.
	 */
	public function validate_store_api_checkout( $order, $request ) {
		$email    = (string) $order->get_billing_email();
		$decision = $this->service->check( $email, $this->id() );
		if ( $decision->is_denied() ) {
			throw new RouteException( 'hostsherlock_email_guard_denied', esc_html( $decision->message() ), 400 );
		}
	}

	/**
	 * @param \WP_Error $errors   Registration errors so far.
	 * @param string    $username The submitted username.
	 * @param string    $email    The submitted email.
	 * @return \WP_Error
	 */
	public function filter_registration_errors( $errors, $username, $email ) {
		if ( $errors->get_error_code() ) {
			return $errors;
		}

		$decision = $this->service->check( (string) $email, $this->id() );
		if ( $decision->is_denied() ) {
			$errors->add( 'hostsherlock_email_guard_denied', $decision->message() );
		}

		return $errors;
	}
}
