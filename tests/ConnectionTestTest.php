<?php
/**
 * The connection test: without the opt-in it reads the account status and
 * sends nothing to /v1/guard/events, with it one test event goes out. Both ways
 * fill the account card on the settings screen.
 */

namespace {

	/** Thrown where WordPress would print the JSON and die. */
	final class Connection_Test_Json_Sent extends \Error {

		/** @var bool */
		public $success;

		/** @var array */
		public $data;

		public function __construct( bool $success, array $data ) {
			parent::__construct( $data['message'] );
			$this->success = $success;
			$this->data    = $data;
		}
	}

	function check_ajax_referer( $action, $query_arg = false ) {
		return 1;
	}

	function wp_send_json_success( $data = null, $status_code = null ) {
		throw new Connection_Test_Json_Sent( true, $data );
	}

	function wp_send_json_error( $data = null, $status_code = null ) {
		throw new Connection_Test_Json_Sent( false, $data );
	}
}

namespace HostSherlock\EmailGuardWp\Tests {

	use HostSherlock\EmailGuardWp\Admin\ConnectionTest;
	use HostSherlock\EmailGuardWp\Admin\SettingsPage;
	use HostSherlock\EmailGuardWp\KeyStatus;
	use HostSherlock\EmailGuardWp\Plugin;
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
			$GLOBALS['wp_stub_http_response'] = array( 'code' => $code, 'body' => '{}' );

			return $this->handle( $stored );
		}

		private function handle( array $stored ): \Connection_Test_Json_Sent {
			update_option( Settings::OPTION, $stored );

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
			$this->assertSame(
				array( 'https://api.hostsherlock.com/v1/guard/events', 'https://api.hostsherlock.com/v1/credits' ),
				array_column( $GLOBALS['wp_stub_http_requests'], 'url' )
			);
			$request = $GLOBALS['wp_stub_http_requests'][0];
			$event = json_decode( $request['args']['body'], true )['events'][0];
			$this->assertNull( $event['domain'] );
			$this->assertSame( array( 'connection_test' ), $event['reasons'] );
			$this->assertSame( 'site-1', $event['property_key'] );
		}

		/** Events endpoint 202, credits endpoint 200 with this balance on plan "Free". */
		private function answer_with_balance( int $total ): void {
			$GLOBALS['wp_stub_http_response'] = static function ( string $url ) use ( $total ) {
				return false !== strpos( $url, '/v1/credits' )
					? array( 'code' => 200, 'body' => (string) json_encode( array( 'credits' => array( 'total' => $total ), 'plan' => 'Free' ) ) )
					: array( 'code' => 202, 'body' => '{}' );
			};
		}

		/** The settings screen as a fresh page load renders it. */
		private function settings_screen(): string {
			$property = new \ReflectionProperty( Plugin::class, 'instance' );
			if ( PHP_VERSION_ID < 80100 ) {
				$property->setAccessible( true );
			}
			$property->setValue( null, null );
			$page = new SettingsPage( Plugin::boot() );
			$property->setValue( null, null );

			ob_start();
			$page->render();

			return (string) ob_get_clean();
		}

		/**
		 * @dataProvider eventSettings
		 */
		public function testSettingsScreenShowsBalanceAndPlanAfterTheTest( bool $send_events ): void {
			$stored = array( 'api_key' => 'k', 'send_events' => $send_events );
			update_option( Settings::OPTION, $stored );
			$this->assertMatchesRegularExpression( '/id="hostsherlock-email-guard-account" hidden/', $this->settings_screen() );

			$this->answer_with_balance( 1240 );
			$sent = $this->handle( $stored );
			$this->assertSame( '1,240', $sent->data['account']['balance'] );
			$this->assertSame( 'Free', $sent->data['account']['plan'] );

			$GLOBALS['wp_stub_http_requests'] = array();
			$screen = $this->settings_screen();
			$this->assertStringContainsString( '<strong data-field="balance">1,240</strong>', $screen );
			$this->assertStringContainsString( '<strong data-field="plan">Free</strong>', $screen );
			$this->assertDoesNotMatchRegularExpression( '/id="hostsherlock-email-guard-account" hidden/', $screen );
			// Rendering reads the snapshot, never the API.
			$this->assertSame( array(), $GLOBALS['wp_stub_http_requests'] );

			// Another key: the snapshot is not its account.
			update_option( Settings::OPTION, array( 'api_key' => 'other' ) );
			$this->assertStringNotContainsString( '1,240', $this->settings_screen() );
		}

		public static function eventSettings(): array {
			return array( 'events off' => array( false ), 'events on' => array( true ) );
		}

		public function testFailedAccountReadAfterTheEventLeavesTheTestPassed(): void {
			$GLOBALS['wp_stub_http_response'] = static function ( string $url ) {
				return false !== strpos( $url, '/v1/credits' )
					? new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' )
					: array( 'code' => 202, 'body' => '{}' );
			};

			$sent = $this->handle( array( 'api_key' => 'k', 'send_events' => true ) );

			$this->assertTrue( $sent->success );
			$this->assertArrayNotHasKey( 'account', $sent->data );
		}

		public function testCreditsOnTheAccountRemoveTheRefusalAndAnEmptyBalanceKeepsIt(): void {
			$refusal = array( 'key' => hash( 'sha256', 'k' ), 'code' => 'insufficient_credits', 'time' => 1 );
			set_transient( KeyStatus::REFUSAL_TRANSIENT, $refusal );

			$this->answer_with_balance( 0 );
			$this->handle( array( 'api_key' => 'k' ) );
			$this->assertSame( $refusal, get_transient( KeyStatus::REFUSAL_TRANSIENT ) );

			$this->answer_with_balance( 5 );
			$_POST = array( 'api_key' => 'typed-other-key' );
			$this->handle( array( 'api_key' => 'k' ) );
			$this->assertSame( $refusal, get_transient( KeyStatus::REFUSAL_TRANSIENT ) );

			$_POST = array();
			$this->handle( array( 'api_key' => 'k' ) );
			$this->assertFalse( get_transient( KeyStatus::REFUSAL_TRANSIENT ) );
		}

		public function testRefusedKeyNamesTheScopeOfTheEndpointItAsked(): void {
			$off = $this->run_test( array( 'api_key' => 'k' ), 403 );
			$this->assertFalse( $off->success );
			$this->assertStringContainsString( 'account:read', $off->getMessage() );

			$on = $this->run_test( array( 'api_key' => 'k', 'send_events' => true ), 403 );
			$this->assertFalse( $on->success );
			$this->assertStringContainsString( 'guard:events', $on->getMessage() );
		}

		/** What the API answers to a client ID it refuses, or to a key without access. */
		private function refuse( int $status, string $code, array $more = array() ): void {
			$GLOBALS['wp_stub_http_response'] = array(
				'code' => $status,
				'body' => (string) json_encode( array( 'error' => array_merge( array( 'code' => $code, 'message' => 'Sentence from the API.' ), $more ) ) ),
			);
		}

		/** @return array<int, string|null> X-Client-Id of every request, null where the header is absent. */
		private function sent_client_ids(): array {
			return array_map(
				static function ( array $request ) {
					return $request['args']['headers']['X-Client-Id'] ?? null;
				},
				$GLOBALS['wp_stub_http_requests']
			);
		}

		public function testEveryRequestOfTheTestNamesTheClient(): void {
			$this->answer_with_balance( 5 );
			$sent = $this->handle( array( 'api_key' => 'k', 'send_events' => true, 'client_id' => '1317' ) );
			$this->assertStringContainsString( 'client with ID 1317', $sent->getMessage() );

			$this->handle( array( 'api_key' => 'k', 'client_id' => '1317' ) );
			$this->assertSame( array( '1317', '1317', '1317' ), $this->sent_client_ids() );
		}

		public function testTheTypedClientIdWinsAndAnEmptiedFieldTestsWithoutOne(): void {
			$this->answer_with_balance( 5 );
			$stored = array( 'api_key' => 'k', 'client_id' => '1317' );

			$_POST = array( 'client_id' => '1318' );
			$this->handle( $stored );
			$_POST = array( 'client_id' => '' );
			$sent  = $this->handle( $stored );

			$this->assertSame( array( '1318', null ), $this->sent_client_ids() );
			$this->assertStringNotContainsString( 'client', $sent->getMessage() );
		}

		public function testSomethingThatIsNoClientIdIsNotSent(): void {
			$_POST = array( 'client_id' => 'Bakery Smith' );
			$sent  = $this->handle( array( 'api_key' => 'k' ) );

			$this->assertFalse( $sent->success );
			$this->assertStringContainsString( 'The client ID is a number', $sent->getMessage() );
			$this->assertSame( array(), $GLOBALS['wp_stub_http_requests'] );
		}

		/**
		 * @dataProvider eventSettings
		 */
		public function testARejectedClientIdIsToldApartFromARejectedKey( bool $send_events ): void {
			$stored = array( 'api_key' => 'k', 'send_events' => $send_events, 'client_id' => '1317' );

			$this->refuse( 404, 'client_not_found' );
			$unknown = $this->handle( $stored );
			$this->refuse( 400, 'client_id_not_allowed' );
			$no_provider = $this->handle( $stored );
			$this->refuse( 401, 'unauthorized' );
			$bad_key = $this->handle( $stored );

			$this->assertStringContainsString( 'The key is valid, but the client ID was rejected: this key reaches no client', $unknown->getMessage() );
			$this->assertStringContainsString( 'The key is valid, but the client ID was rejected: only a key of an agency', $no_provider->getMessage() );
			$this->assertStringContainsString( 'The API rejected this key', $bad_key->getMessage() );
			foreach ( array( $unknown, $no_provider, $bad_key ) as $sent ) {
				$this->assertFalse( $sent->success );
			}
		}

		public function testAClosedClientShowsTheSentenceOfTheApiAndAMissingScopeStaysAScope(): void {
			$stored = array( 'api_key' => 'k', 'client_id' => '1317' );

			$this->refuse( 403, 'forbidden' );
			$this->assertStringContainsString( 'client ID 1317: Sentence from the API.', $this->handle( $stored )->getMessage() );

			$this->refuse( 403, 'forbidden', array( 'required_scope' => 'account:read' ) );
			$this->assertStringContainsString( 'lacks the account:read scope', $this->handle( $stored )->getMessage() );
		}

		public function testTheSettingsScreenShowsTheSavedClientId(): void {
			update_option( Settings::OPTION, array( 'client_id' => '1317' ) );

			$this->assertMatchesRegularExpression( '/name="' . Settings::OPTION . '\[client_id\]"\s+value="1317"/', $this->settings_screen() );
		}
	}
}
