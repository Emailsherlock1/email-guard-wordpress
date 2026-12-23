<?php
/**
 * Stand-in for WooCommerce's Store API RouteException, same constructor
 * signature, so the adapter test can catch what the Checkout block's route
 * would turn into an error response.
 */

namespace Automattic\WooCommerce\StoreApi\Exceptions;

class RouteException extends \Exception {

	/** @var string */
	public $error_code;

	/** @var int */
	public $http_status_code;

	/** @var array */
	public $additional_data;

	public function __construct( $error_code, $message, $http_status_code = 400, $additional_data = array() ) {
		$this->error_code       = $error_code;
		$this->http_status_code = $http_status_code;
		$this->additional_data  = $additional_data;
		parent::__construct( $message, $http_status_code );
	}
}
