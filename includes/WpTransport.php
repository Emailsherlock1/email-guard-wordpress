<?php
/**
 * TransportInterface backed by the WordPress HTTP API.
 *
 * @package HostSherlock\EmailGuardWp
 */

namespace HostSherlock\EmailGuardWp;

use HostSherlock\EmailGuardWp\Guard\TransportException;
use HostSherlock\EmailGuardWp\Guard\TransportInterface;
use HostSherlock\EmailGuardWp\Guard\TransportResponse;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Wraps the WordPress HTTP API with a hard time budget. The non-blocking mode
 * is for telemetry: the request is dispatched and the response ignored, so a
 * form submit never waits on the report.
 */
class WpTransport implements TransportInterface {

	/** @var bool */
	private $blocking;

	/**
	 * @param bool $blocking False dispatches fire-and-forget requests (telemetry).
	 */
	public function __construct( $blocking = true ) {
		$this->blocking = $blocking;
	}

	/**
	 * @param string $url        Absolute endpoint URL.
	 * @param array  $headers    Header name => value map.
	 * @param string $body       JSON request body.
	 * @param int    $timeout_ms Total time budget in milliseconds.
	 * @return TransportResponse
	 * @throws TransportException On connection failure or timeout.
	 */
	public function post( $url, $headers, $body, $timeout_ms ) {
		$args         = $this->request_args( $headers, $timeout_ms );
		$args['body'] = $body;

		return $this->to_transport_response( wp_remote_post( $url, $args ) );
	}

	/**
	 * @param string $url        Absolute endpoint URL.
	 * @param array  $headers    Header name => value map.
	 * @param int    $timeout_ms Total time budget in milliseconds.
	 * @return TransportResponse
	 * @throws TransportException On connection failure or timeout.
	 */
	public function get( $url, $headers, $timeout_ms ) {
		return $this->to_transport_response( wp_remote_get( $url, $this->request_args( $headers, $timeout_ms ) ) );
	}

	/**
	 * The user agent names the plugin and its version. It is set on every
	 * request because WordPress's default one carries the site URL.
	 *
	 * @param array $headers    Header name => value map.
	 * @param int   $timeout_ms Total time budget in milliseconds.
	 * @return array Arguments for the WordPress HTTP API.
	 */
	private function request_args( $headers, $timeout_ms ) {
		return array(
			'headers'    => $headers,
			'timeout'    => max( 1, $timeout_ms ) / 1000,
			'blocking'   => $this->blocking,
			'user-agent' => 'hostsherlock-email-guard/' . Guard\Guard::VERSION,
		);
	}

	/**
	 * @param array|\WP_Error $response What the WordPress HTTP API returned.
	 * @return TransportResponse
	 * @throws TransportException On connection failure or timeout.
	 */
	private function to_transport_response( $response ) {
		if ( ! $this->blocking ) {
			// Fire-and-forget: the caller never inspects this.
			return new TransportResponse( 202, '' );
		}

		if ( is_wp_error( $response ) ) {
			$message = $response->get_error_message();
			$kind    = false !== stripos( $message, 'timed out' ) || false !== stripos( $message, 'timeout' )
				? TransportException::KIND_TIMEOUT
				: TransportException::KIND_CONNECTION;

			// WordPress's own (translated) error text and nothing else: this transport
			// serves several endpoints, and the connection test shows the text to the
			// admin behind its translated prefix.
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- caught by the guard's fail-open path or the connection test, never rendered to a visitor.
			throw new TransportException( $message, $kind );
		}

		return new TransportResponse(
			(int) wp_remote_retrieve_response_code( $response ),
			(string) wp_remote_retrieve_body( $response )
		);
	}
}
