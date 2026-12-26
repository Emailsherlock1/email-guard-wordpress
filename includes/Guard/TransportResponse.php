<?php
/**
 * Minimal HTTP response value object.
 *
 * @package HostSherlock\EmailGuardWp
 */

namespace HostSherlock\EmailGuardWp\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Status + body, nothing else. The guard classifies everything itself.
 */
class TransportResponse {

	/** @var int */
	public $status_code;

	/** @var string */
	public $body;

	/**
	 * @param int    $status_code HTTP status code.
	 * @param string $body        Raw response body.
	 */
	public function __construct( $status_code, $body ) {
		$this->status_code = $status_code;
		$this->body        = $body;
	}

	/**
	 * One field of an API error body, `{"error": {"code": "...", "message": "..."}}`.
	 *
	 * @param string $name Field name.
	 * @return string|null Null when the body carries none.
	 */
	public function error_field( $name ) {
		$data  = json_decode( $this->body, true );
		$value = is_array( $data ) && isset( $data['error'][ $name ] ) ? $data['error'][ $name ] : null;

		return is_string( $value ) && '' !== $value ? $value : null;
	}
}
