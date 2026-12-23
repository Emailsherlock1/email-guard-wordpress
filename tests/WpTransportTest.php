<?php
/**
 * WpTransport: a failed request surfaces WordPress's own error text, which
 * the connection test shows the admin behind its translated prefix. The
 * transport serves both the verify and the events endpoint, so its message
 * names neither.
 */

namespace {

	$GLOBALS['wp_transport_test_response'] = null;

	function wp_remote_post( $url, $args = array() ) {
		return $GLOBALS['wp_transport_test_response'];
	}
}

namespace HostSherlock\EmailGuardWp\Tests {

	use HostSherlock\EmailGuardWp\Guard\TransportException;
	use HostSherlock\EmailGuardWp\WpTransport;
	use PHPUnit\Framework\TestCase;

	final class WpTransportTest extends TestCase {

		public function testFailedRequestCarriesTheWordPressErrorTextOnly(): void {
			$GLOBALS['wp_transport_test_response'] = new \WP_Error( 'http_request_failed', 'cURL error 6: Could not resolve host' );

			try {
				( new WpTransport() )->post( 'https://api.example.test/v1/guard/events', array(), '{}', 5000 );
				$this->fail( 'Expected a TransportException.' );
			} catch ( TransportException $exception ) {
				$this->assertSame( 'cURL error 6: Could not resolve host', $exception->getMessage() );
				$this->assertSame( TransportException::KIND_CONNECTION, $exception->kind );
			}
		}
	}
}
