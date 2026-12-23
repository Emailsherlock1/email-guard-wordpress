<?php
/**
 * WpTransport: a failed request surfaces WordPress's own error text, which
 * the connection test shows the admin behind its translated prefix. The
 * transport serves several endpoints, so its message names none. No request
 * carries the site URL.
 */

namespace HostSherlock\EmailGuardWp\Tests;

use HostSherlock\EmailGuardWp\Guard\Guard;
use HostSherlock\EmailGuardWp\Guard\TransportException;
use HostSherlock\EmailGuardWp\WpTransport;
use PHPUnit\Framework\TestCase;

final class WpTransportTest extends TestCase {

	protected function setUp(): void {
		wp_stubs_reset();
	}

	public function testFailedRequestCarriesTheWordPressErrorTextOnly(): void {
		$GLOBALS['wp_stub_http_response'] = new \WP_Error( 'http_request_failed', 'cURL error 6: Could not resolve host' );

		try {
			( new WpTransport() )->post( 'https://api.example.test/v1/guard/events', array(), '{}', 5000 );
			$this->fail( 'Expected a TransportException.' );
		} catch ( TransportException $exception ) {
			$this->assertSame( 'cURL error 6: Could not resolve host', $exception->getMessage() );
			$this->assertSame( TransportException::KIND_CONNECTION, $exception->kind );
		}
	}

	public function testUserAgentNamesThePluginAndCarriesNoSiteUrl(): void {
		( new WpTransport() )->post( 'https://api.example.test/v1/verify/single', array(), '{}', 800 );
		( new WpTransport( false ) )->post( 'https://api.example.test/v1/guard/events', array(), '{}', 800 );
		( new WpTransport() )->get( 'https://api.example.test/v1/credits', array(), 800 );

		$this->assertCount( 3, $GLOBALS['wp_stub_http_requests'] );
		foreach ( $GLOBALS['wp_stub_http_requests'] as $request ) {
			$this->assertSame( 'hostsherlock-email-guard/' . Guard::VERSION, $request['args']['user-agent'] );
			$this->assertStringNotContainsString( home_url(), (string) json_encode( $request, JSON_UNESCAPED_SLASHES ) );
		}
	}
}
