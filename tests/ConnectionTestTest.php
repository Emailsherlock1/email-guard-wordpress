<?php
/**
 * The connection test: without the opt-in it reads the account status and
 * sends nothing to /v1/guard/events, with it one test event goes out.
 */

namespace {

	/** Thrown where WordPress would print the JSON and die. */
	final class Connection_Test_Json_Sent extends \Error {

		/** @var bool */
		public $success;

		public function __construct( bool $success, string $message ) {
			parent::__construct( $message );
			$this->success = $success;
		}
	}

	function check_ajax_referer( $action, $query_arg = false ) {
		return 1;
	}

	function current_user_can( $capability ) {
		return true;
	}

	function wp_send_json_success( $data = null, $status_code = null ) {
		throw new Connection_Test_Json_Sent( true, $data['message'] );
	}

	function wp_send_json_error( $data = null, $status_code = null ) {
		throw new Connection_Test_Json_Sent( false, $data['message'] );
	}
}

namespace HostSherlock\EmailGuardWp\Tests {

	use HostSherlock\EmailGuardWp\Admin\ConnectionTest;
	use HostSherlock\EmailGuardWp\Settings;
	use PHPUnit\Framework\TestCase;

	final class ConnectionTestTest extends TestCase {

		protected function setUp(): void {
			wp_stubs_reset();
			$_POST = array();
		}

		protected function tearDown(): void {
			$_POST = array();
		}

		/**
		 * @param array $stored Stored plugin settings.
		 * @param int   $code   HTTP status the API answers.
		 */
		private function run_test( array $stored, int $code ): \Connection_Test_Json_Sent {
			update_option( Settings::OPTION, $stored );
			$GLOBALS['wp_stub_http_response'] = array( 'code' => $code, 'body' => '{}' );

			try {
				( new ConnectionTest( new Settings() ) )->handle();
			} catch ( \Connection_Test_Json_Sent $sent ) {
				return $sent;
			}

			$this->fail( 'The handler sent no JSON.' );
		}

		public function testEventsOffReadsTheAccountStatusOnly(): void {
			// Ticked in the form but not saved: still off.
			$_POST = array( 'api_key' => 'typed-key', 'site_key' => 'site-1', 'send_events' => '1' );

			$sent = $this->run_test( array(), 200 );

			$this->assertTrue( $sent->success );
			$this->assertCount( 1, $GLOBALS['wp_stub_http_requests'] );
			$request = $GLOBALS['wp_stub_http_requests'][0];
			$this->assertSame( 'GET', $request['method'] );
			$this->assertSame( 'https://api.hostsherlock.com/v1/credits', $request['url'] );
			$this->assertSame( 'typed-key', $request['args']['headers']['X-API-Key'] );
			$this->assertArrayNotHasKey( 'body', $request['args'] );
		}

		public function testEventsOnSendsOneTestEventWithoutADomain(): void {
			$sent = $this->run_test( array( 'api_key' => 'k', 'site_key' => 'site-1', 'send_events' => true ), 202 );

			$this->assertTrue( $sent->success );
			$this->assertCount( 1, $GLOBALS['wp_stub_http_requests'] );
			$request = $GLOBALS['wp_stub_http_requests'][0];
			$this->assertSame( 'https://api.hostsherlock.com/v1/guard/events', $request['url'] );
			$event = json_decode( $request['args']['body'], true )['events'][0];
			$this->assertNull( $event['domain'] );
			$this->assertSame( array( 'connection_test' ), $event['reasons'] );
			$this->assertSame( 'site-1', $event['property_key'] );
		}

		public function testRefusedKeyNamesTheScopeOfTheEndpointItAsked(): void {
			$off = $this->run_test( array( 'api_key' => 'k' ), 403 );
			$this->assertFalse( $off->success );
			$this->assertStringContainsString( 'account:read', $off->getMessage() );

			$on = $this->run_test( array( 'api_key' => 'k', 'send_events' => true ), 403 );
			$this->assertFalse( $on->success );
			$this->assertStringContainsString( 'guard:events', $on->getMessage() );
		}
	}
}
