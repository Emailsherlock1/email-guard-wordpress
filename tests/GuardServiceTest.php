<?php
/**
 * The service glue: policy mapping, log + telemetry side effects, and
 * degrade-to-local when the API is down.
 */

namespace HostSherlock\EmailGuardWp\Tests;

use HostSherlock\EmailGuardWp\DecisionLog;
use HostSherlock\EmailGuardWp\Guard\DisposableSnapshot;
use HostSherlock\EmailGuardWp\Guard\Guard;
use HostSherlock\EmailGuardWp\Guard\Reporter;
use HostSherlock\EmailGuardWp\GuardService;
use HostSherlock\EmailGuardWp\Settings;
use HostSherlock\EmailGuardWp\Tests\Support\MockTransport;
use PHPUnit\Framework\TestCase;

final class GuardServiceTest extends TestCase {

	protected function setUp(): void {
		wp_stubs_reset();
	}

	private function snapshot(): DisposableSnapshot {
		return new DisposableSnapshot( __DIR__ . '/vectors/fixtures/disposable-snapshot.json' );
	}

	/**
	 * @param array         $stored    Stored plugin settings.
	 * @param MockTransport $transport Transport for both guard and reporter.
	 */
	private function service( array $stored, MockTransport $transport ): GuardService {
		update_option( Settings::OPTION, $stored );
		$settings = new Settings();
		$config   = $settings->guard_config();
		$guard    = new Guard( $config, $transport, $this->snapshot() );
		$reporter = new Reporter( $settings->events_api_key(), $settings->site_key(), $config['base_url'], $config['timeout_ms'], $transport );

		return new GuardService( $settings, new DecisionLog( $settings ), $guard, $reporter );
	}

	public function testDisposableIsDeniedWithMessageAndLoggedAndReported(): void {
		$transport = MockTransport::responding_with( array(), 202 );
		$service   = $this->service( array( 'api_key' => 'k', 'send_events' => true ), $transport );

		$decision = $service->check( 'someone@mailinator.com', 'comments' );

		$this->assertTrue( $decision->is_denied() );
		$this->assertFalse( $decision->is_flagged() );
		$this->assertNotSame( '', $decision->message() );

		// Local short-circuit: the verify API was never called.
		$this->assertSame( 0, $transport->calls );

		// The decision landed in the local log, domain-only.
		$entries = ( new DecisionLog( new Settings() ) )->entries();
		$this->assertCount( 1, $entries );
		$this->assertSame( 'mailinator.com', $entries[0]['domain'] );
		$this->assertSame( 'comments', $entries[0]['form'] );

		// And in the telemetry queue; flush ships it to /v1/guard/events.
		$service->flush_telemetry();
		$this->assertSame( 1, $transport->calls );
		$this->assertStringContainsString( '/v1/guard/events', $transport->last_url );
		$body = json_decode( $transport->last_body, true );
		$this->assertSame( 'mailinator.com', $body['events'][0]['domain'] );
	}

	public function testDeniedMessageComesFromSettingsAndFilter(): void {
		$transport = MockTransport::responding_with( array(), 202 );
		$service   = $this->service( array( 'blocked_message' => 'No throwaway addresses, please.' ), $transport );

		$decision = $service->check( 'x@mailinator.com', 'comments' );
		$this->assertSame( 'No throwaway addresses, please.', $decision->message() );

		add_filter(
			'hostsherlock_email_guard_denied_message',
			static function ( $message, $result, $form_id ) {
				return $message . ' (' . $form_id . ')';
			},
			10,
			3
		);
		$decision = $service->check( 'x@mailinator.com', 'wpforms' );
		$this->assertSame( 'No throwaway addresses, please. (wpforms)', $decision->message() );
	}

	/**
	 * @return array<string, array{0: array, 1: array, 2: string}>
	 */
	public static function suggestions(): array {
		$default = "This email address can't receive mail. Check it for typos.";
		$typo    = array( 'result' => 'invalid', 'suggested_correction' => 'jane@gmail.com' );

		return array(
			'suggestion'            => array( $typo, array(), $default . ' Did you mean jane@gmail.com?' ),
			'site owner\'s message' => array( $typo, array( 'blocked_message' => 'Check your address.' ), 'Check your address. Did you mean jane@gmail.com?' ),
			'escaped'               => array( array( 'result' => 'invalid', 'suggested_correction' => '<b>jané</b>@gmail.com' ), array(), $default . ' Did you mean &lt;b&gt;jané&lt;/b&gt;@gmail.com?' ),
			'field missing'         => array( array( 'result' => 'invalid' ), array(), $default ),
			'null'                  => array( array( 'result' => 'invalid', 'suggested_correction' => null ), array(), $default ),
			'empty'                 => array( array( 'result' => 'invalid', 'suggested_correction' => ' ' ), array(), $default ),
			'not a string'          => array( array( 'result' => 'invalid', 'suggested_correction' => array( 'jane@gmail.com' ) ), array(), $default ),
			'degraded answer'       => array( array( 'degraded' => true ) + $typo, array( 'fail_open' => false ), $default ),
		);
	}

	/**
	 * @dataProvider suggestions
	 */
	public function testDeniedMessageCarriesTheTypoSuggestion( array $response, array $stored, string $expected ): void {
		$service = $this->service( array( 'api_key' => 'k' ) + $stored, MockTransport::responding_with( $response ) );

		$decision = $service->check( 'jane@gmaill-typo.com', 'woocommerce' );

		$this->assertTrue( $decision->is_denied() );
		$this->assertSame( $expected, $decision->message() );
	}

	/**
	 * @return array<string, array{0: array}>
	 */
	public static function keySettings(): array {
		return array(
			'without a key' => array( array() ),
			'with a key'    => array( array( 'api_key' => 'k' ) ),
		);
	}

	/**
	 * Against the bundled list, not the fixture: gmial.com has to be on it.
	 *
	 * @dataProvider keySettings
	 */
	public function testProviderTypoOnTheBundledListIsSuggestedWithoutAnApiCall( array $stored ): void {
		update_option( Settings::OPTION, $stored );
		$settings  = new Settings();
		$transport = MockTransport::responding_with( array( 'result' => 'valid' ) );
		$service   = new GuardService( $settings, null, new Guard( $settings->guard_config(), $transport ) );
		$calls     = $this->record_decision_actions();
		$default   = "This email address can't receive mail. Check it for typos.";

		$typo = $service->check( "o'brien@gmial.com", 'woocommerce' );
		$this->assertTrue( $typo->is_denied() );
		$this->assertSame( $default . ' Did you mean o&#039;brien@gmail.com?', $typo->message() );
		$this->assertSame( $default, $service->check( 'jane@mailinator.com', 'woocommerce' )->message() );
		// Blocked for its syntax: another domain would not make it valid.
		$this->assertSame( $default, $service->check( 'jane..doe@gmial.com', 'woocommerce' )->message() );
		$this->assertSame( 0, $transport->calls );

		// The decision is that of any domain on the list and names what was typed.
		$expected = array(
			'action'   => 'deny',
			'verdict'  => 'disposable',
			'reasons'  => array( 'disposable_provider' ),
			'degraded' => false,
			'domain'   => 'gmial.com',
		);
		$this->assertSame( $expected, $calls[0][0] );
		$this->assertSame( array_merge( $expected, array( 'domain' => 'mailinator.com' ) ), $calls[1][0] );
		$entries = array_column( ( new DecisionLog( new Settings() ) )->entries(), null, 'domain' );
		$this->assertSame( array( 'disposable_provider' ), $entries['gmial.com']['reasons'] );
		$this->assertArrayNotHasKey( 'gmail.com', $entries );
	}

	public function testAnApiAnswerWithoutSuggestionIsNotSupplemented(): void {
		$service = $this->service( array( 'api_key' => 'k' ), MockTransport::responding_with( array( 'result' => 'disposable', 'suggested_correction' => null ) ) );

		// The fixture list does not hold it, so the API decides.
		$decision = $service->check( 'jane@gmial.com', 'woocommerce' );

		$this->assertTrue( $decision->is_denied() );
		$this->assertTrue( $decision->result->api_called );
		$this->assertStringNotContainsString( 'Did you mean', $decision->message() );
	}

	public function testTheMessageFilterSeesTheSuggestion(): void {
		$service = $this->service( array( 'api_key' => 'k' ), MockTransport::responding_with( array( 'result' => 'invalid', 'suggested_correction' => 'jane@gmail.com' ) ) );
		$seen    = array();
		add_filter(
			'hostsherlock_email_guard_denied_message',
			static function ( $message ) use ( &$seen ) {
				$seen[] = $message;
				return 'Filtered.';
			}
		);

		$this->assertSame( 'Filtered.', $service->check( 'jane@gmaill-typo.com', 'woocommerce' )->message() );
		$this->assertStringEndsWith( ' Did you mean jane@gmail.com?', $seen[0] );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function apiVerdicts(): array {
		return array(
			'denied'  => array( 'invalid' ),
			'allowed' => array( 'valid' ),
		);
	}

	/**
	 * @dataProvider apiVerdicts
	 */
	public function testSuggestionChangesNeitherDecisionNorLogNorTelemetry( string $api_result ): void {
		$outcomes = array();
		foreach ( array( null, 'jane@gmail.com' ) as $suggestion ) {
			wp_stubs_reset();
			$transport = MockTransport::responding_with( array( 'result' => $api_result, 'reason' => 'no_mx', 'suggested_correction' => $suggestion ) );
			$service   = $this->service( array( 'api_key' => 'k', 'send_events' => true ), $transport );
			$calls     = $this->record_decision_actions();

			$decision = $service->check( 'jane@gmaill-typo.com', 'woocommerce' );
			$entry    = ( new DecisionLog( new Settings() ) )->entries()[0];
			$service->flush_telemetry();
			$event = json_decode( $transport->last_body, true )['events'][0];
			$this->assertStringContainsString( '/v1/guard/events', $transport->last_url );
			$this->assertStringNotContainsString( 'gmail.com', $transport->last_body );

			// The clock may tick between the two runs.
			unset( $entry['time'] );
			$outcomes[] = array( $decision->is_denied(), $decision->is_flagged(), $decision->result->action, $decision->result->verdict, $decision->result->reasons, $calls->getArrayCopy(), $entry, $event );
			if ( 'valid' === $api_result ) {
				$this->assertSame( '', $decision->message() );
			}
		}

		$this->assertSame( $outcomes[0], $outcomes[1] );
	}

	public function testFlagPolicyMapsToFlaggedDecision(): void {
		$transport = MockTransport::responding_with( array(), 202 );
		$service   = $this->service(
			array( 'verdict_actions' => array( 'disposable' => 'flag' ) ),
			$transport
		);

		$decision = $service->check( 'x@mailinator.com', 'comments' );

		$this->assertFalse( $decision->is_denied() );
		$this->assertTrue( $decision->is_flagged() );
		$this->assertTrue( $decision->is_allowed() );
		$this->assertSame( '', $decision->message() );
	}

	public function testEmptyEmailSkipsEverything(): void {
		$transport = MockTransport::responding_with( array(), 202 );
		$service   = $this->service( array( 'api_key' => 'k' ), $transport );

		$decision = $service->check( '   ', 'comments' );

		$this->assertTrue( $decision->is_allowed() );
		$this->assertNull( $decision->result );
		$this->assertSame( 0, $transport->calls );
		$this->assertSame( array(), ( new DecisionLog( new Settings() ) )->entries() );
	}

	public function testDegradeToLocalFailOpenAllowsCleanAddressOnApiOutage(): void {
		$transport = MockTransport::unavailable();
		$service   = $this->service( array( 'api_key' => 'k' ), $transport );

		// A disposable address still gets caught locally during the outage.
		$decision = $service->check( 'x@mailinator.com', 'comments' );
		$this->assertTrue( $decision->is_denied() );
		$this->assertSame( 0, $transport->calls );

		// A clean address degrades and passes (fail_open default).
		$decision = $service->check( 'jane@realcompany.com', 'comments' );
		$this->assertTrue( $decision->is_allowed() );
		$this->assertTrue( $decision->result->degraded );
		$this->assertContains( 'api_unavailable', $decision->result->reasons );
		$this->assertSame( 1, $transport->calls );
	}

	public function testDegradeFailClosedDeniesWhenConfigured(): void {
		$transport = MockTransport::unavailable();
		$service   = $this->service( array( 'api_key' => 'k', 'fail_open' => false ), $transport );

		$decision = $service->check( 'jane@realcompany.com', 'comments' );

		$this->assertTrue( $decision->is_denied() );
		$this->assertTrue( $decision->result->degraded );
		$this->assertNotSame( '', $decision->message() );
	}

	public function testRelayFlagDefaultMarksValidRelayAddress(): void {
		$transport = MockTransport::responding_with(
			array(
				'result'         => 'valid',
				'relay'          => true,
				'relay_provider' => 'SimpleLogin',
			)
		);
		$service   = $this->service( array( 'api_key' => 'k' ), $transport );

		$decision = $service->check( 'masked@simplelogin.example-relay.com', 'registration' );

		$this->assertTrue( $decision->is_flagged() );
		$this->assertSame( 'valid', $decision->result->verdict );
		$this->assertContains( 'relay', $decision->result->reasons );
		$this->assertSame( 'SimpleLogin', $decision->result->relay_provider );
	}

	public function testSpamTrapFlagDefaultMarksTrapAddress(): void {
		$transport = MockTransport::responding_with(
			array(
				'result'         => 'valid',
				'spam_trap'      => true,
				'spam_trap_type' => 'known_trap_domain',
			)
		);
		$service   = $this->service( array( 'api_key' => 'k' ), $transport );

		$decision = $service->check( 'jane@trap-corp.com', 'registration' );

		$this->assertTrue( $decision->is_flagged() );
		$this->assertSame( 'valid', $decision->result->verdict );
		$this->assertSame( array( 'spam_trap' ), $decision->result->reasons );
		$this->assertTrue( $decision->result->spam_trap );
		$this->assertSame( 'known_trap_domain', $decision->result->spam_trap_type );
		$this->assertFalse( $decision->result->relay );
	}

	/**
	 * The ticket's case: a site that blocks unknown addresses, and an
	 * account whose monthly guard quota is used up. The server's degrade
	 * must pass the signup, not read as an answered unknown.
	 */
	public function testServerDegradeAllowsEvenWhenUnknownIsBlocked(): void {
		$transport = MockTransport::responding_with(
			array(
				'result'    => 'unknown',
				'degraded'  => true,
				'spam_trap' => true,
				'decision'  => array(
					'recommendation' => 'review',
					'reasons'        => array( 'quota_exhausted' ),
				),
			)
		);
		$service   = $this->service(
			array(
				'api_key'         => 'k',
				'verdict_actions' => array(
					'unknown'   => 'block',
					'spam_trap' => 'block',
				),
			),
			$transport
		);

		$decision = $service->check( 'jane@realcompany.com', 'registration' );

		$this->assertTrue( $decision->is_allowed() );
		$this->assertTrue( $decision->result->degraded );
		$this->assertSame( 'unknown', $decision->result->verdict );
		$this->assertSame( array( 'quota_exhausted' ), $decision->result->reasons );
		$this->assertFalse( $decision->result->spam_trap );
	}

	public function testNoApiKeyMeansLocalOnlyAndNoTelemetry(): void {
		$transport = MockTransport::responding_with( array(), 202 );
		$service   = $this->service( array(), $transport );

		$decision = $service->check( 'jane@realcompany.com', 'comments' );

		$this->assertTrue( $decision->is_allowed() );
		$this->assertSame( 'unknown', $decision->result->verdict );
		$this->assertFalse( $decision->result->degraded );

		$service->flush_telemetry();
		// No key: neither verify nor telemetry touched the network.
		$this->assertSame( 0, $transport->calls );
	}

	public function testSameAddressTwiceInOneRequestCallsTheApiOnceAndReportsOnce(): void {
		// WooCommerce checkout with account creation checks the address on
		// the checkout and on the registration hook.
		$transport = MockTransport::responding_with( array( 'result' => 'valid' ), 202 );
		$service   = $this->service( array( 'api_key' => 'k', 'send_events' => true ), $transport );

		$first  = $service->check( 'jane@shop-customer.com', 'woocommerce' );
		$second = $service->check( ' jane@shop-customer.com ', 'registration' );

		$this->assertSame( 1, $transport->calls );
		$this->assertSame( $first->result, $second->result );
		$this->assertCount( 1, ( new DecisionLog( new Settings() ) )->entries() );

		$service->flush_telemetry();
		$this->assertSame( 2, $transport->calls );
		$this->assertCount( 1, json_decode( $transport->last_body, true )['events'] );
	}

	public function testBlocklistedDomainIsDeniedWithTheDefaultSettings(): void {
		$transport = MockTransport::responding_with(
			array(
				'result' => 'unknown',
				'reason' => null,
				'domain' => array(
					'name'          => 'phishy-corp.com',
					'blocked'       => true,
					'blocked_label' => 'confirmed phishing',
				),
			)
		);
		$service   = $this->service( array( 'api_key' => 'k' ), $transport );

		$decision = $service->check( 'jane@phishy-corp.com', 'registration' );

		$this->assertTrue( $decision->is_denied() );
		$this->assertSame( array( 'blocked_domain' ), $decision->result->reasons );
		$this->assertTrue( $decision->result->blocked_domain );
		$this->assertSame( 'confirmed phishing', $decision->result->blocked_domain_label );
	}

	public function testParkedDomainIsFlaggedWithTheDefaultSettings(): void {
		$transport = MockTransport::responding_with(
			array(
				'result' => 'catch_all',
				'parked' => true,
			)
		);
		$service   = $this->service( array( 'api_key' => 'k' ), $transport );

		$decision = $service->check( 'jane@parked-corp.com', 'comments' );

		$this->assertTrue( $decision->is_flagged() );
		$this->assertTrue( $decision->result->parked );
	}

	public function testFreeEmailActsPerFormEvenForOneAddressInOneRequest(): void {
		$transport = MockTransport::responding_with(
			array(
				'result'     => 'valid',
				'free_email' => true,
			)
		);
		$service   = $this->service(
			array(
				'api_key'            => 'k',
				'free_email_actions' => array( 'contact_form_7' => 'block' ),
			),
			$transport
		);

		$comment = $service->check( 'jane@webmail-corp.com', 'comments' );
		$lead    = $service->check( 'jane@webmail-corp.com', 'contact_form_7' );

		$this->assertTrue( $comment->is_allowed() );
		$this->assertSame( array(), $comment->result->reasons );
		$this->assertTrue( $comment->result->free_email );
		$this->assertTrue( $lead->is_denied() );
		$this->assertSame( array( 'free_email' ), $lead->result->reasons );
	}

	/**
	 * @dataProvider freeMailDenials
	 *
	 * @param array  $response What the API answers on top of free_email.
	 * @param array  $stored   Stored settings on top of key and form action.
	 * @param string $expected The message at the field.
	 */
	public function testFreeMailDenialAsksForABusinessAddress( array $response, array $stored, string $expected ): void {
		$transport = MockTransport::responding_with( array_merge( array( 'result' => 'valid', 'free_email' => true ), $response ) );
		$service   = $this->service(
			array_merge( array( 'api_key' => 'k', 'free_email_actions' => array( 'contact_form_7' => 'block' ) ), $stored ),
			$transport
		);

		$decision = $service->check( 'jane@webmail-corp.com', 'contact_form_7' );

		$this->assertTrue( $decision->is_denied() );
		$this->assertSame( $expected, $decision->message() );
	}

	public static function freeMailDenials(): array {
		$undeliverable = 'This email address can\'t receive mail. Check it for typos.';
		$business      = 'Use your business email address for this form.';

		return array(
			'only free mail'               => array( array(), array(), $business ),
			'flagged for something else'   => array( array( 'parked' => true ), array(), $business ),
			'mailbox invalid as well'      => array( array( 'result' => 'invalid' ), array(), $undeliverable ),
			'domain blocklisted as well'   => array( array( 'domain' => array( 'blocked' => true ) ), array(), $undeliverable ),
			'the site owner\'s own message' => array( array(), array( 'blocked_message' => 'Work address only.' ), 'Work address only.' ),
		);
	}

	public function testDifferentAddressesAreEachChecked(): void {
		$transport = MockTransport::responding_with( array( 'result' => 'valid' ), 202 );
		$service   = $this->service( array( 'api_key' => 'k' ), $transport );

		$service->check( 'jane@shop-customer.com', 'woocommerce' );
		$service->check( 'john@shop-customer.com', 'woocommerce' );

		$this->assertSame( 2, $transport->calls );
	}

	/**
	 * The two tests below build the service the way the plugin does, without
	 * an injected guard or reporter, and read what reached the HTTP API.
	 */
	public function testKeyAloneSendsTheVerifyCallAndNoDecisionEvent(): void {
		update_option( Settings::OPTION, array( 'api_key' => 'k', 'site_key' => 'site-1' ) );
		$GLOBALS['wp_stub_http_response'] = array( 'code' => 200, 'body' => '{"result":"valid"}' );

		$service = new GuardService( new Settings() );
		$service->check( 'jane@realcompany.com', 'comments' );
		$service->check( 'x@mailinator.com', 'comments' );
		$service->flush_telemetry();

		$this->assertSame( array( 'https://api.hostsherlock.com/v1/verify/single' ), array_column( $GLOBALS['wp_stub_http_requests'], 'url' ) );
	}

	public function testOptInSendsDecisionEvents(): void {
		update_option( Settings::OPTION, array( 'api_key' => 'k', 'send_events' => true ) );
		$GLOBALS['wp_stub_http_response'] = array( 'code' => 200, 'body' => '{"result":"valid"}' );

		$service = new GuardService( new Settings() );
		$service->check( 'jane@realcompany.com', 'comments' );
		$service->flush_telemetry();

		$this->assertSame(
			array( 'https://api.hostsherlock.com/v1/verify/single', 'https://api.hostsherlock.com/v1/guard/events' ),
			array_column( $GLOBALS['wp_stub_http_requests'], 'url' )
		);
		$body = $GLOBALS['wp_stub_http_requests'][1]['args']['body'];
		$this->assertStringContainsString( 'realcompany.com', $body );
		$this->assertStringNotContainsString( 'jane', $body );
	}

	/**
	 * Registers a listener that records the arguments of every decision action.
	 *
	 * @return \ArrayObject List of argument arrays, one per call.
	 */
	private function record_decision_actions(): \ArrayObject {
		$calls = new \ArrayObject();
		add_action(
			'hostsherlock_email_guard_decision',
			static function ( ...$args ) use ( $calls ) {
				$calls->append( $args );
			},
			10,
			99
		);

		return $calls;
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function policyActions(): array {
		return array(
			'allow' => array( 'allow', 'allow' ),
			'flag'  => array( 'flag', 'review' ),
			'deny'  => array( 'block', 'deny' ),
		);
	}

	/**
	 * @dataProvider policyActions
	 */
	public function testDecisionActionFiresOnceWithDecisionAndContext( string $policy, string $action ): void {
		$service = $this->service(
			array( 'verdict_actions' => array( 'disposable' => $policy ) ),
			MockTransport::responding_with( array(), 202 )
		);
		$calls   = $this->record_decision_actions();

		$decision = $service->check( 'Someone@Mailinator.com', 'gravity_forms', 5 );

		$this->assertSame(
			array(
				array(
					array(
						'action'   => $action,
						'verdict'  => 'disposable',
						'reasons'  => $decision->result->reasons,
						'degraded' => false,
						'domain'   => 'mailinator.com',
					),
					array(
						'adapter' => 'gravity_forms',
						'form_id' => '5',
					),
				),
			),
			$calls->getArrayCopy()
		);
		$this->assertNotSame( array(), $decision->result->reasons );
		$this->assertStringNotContainsStringIgnoringCase( 'someone', (string) wp_json_encode( $calls->getArrayCopy() ) );
	}

	public function testDecisionActionReportsADegradedCheck(): void {
		$service = $this->service( array( 'api_key' => 'k' ), MockTransport::unavailable() );
		$calls   = $this->record_decision_actions();

		$service->check( 'jane@realcompany.com', 'comments' );

		$this->assertCount( 1, $calls );
		$this->assertTrue( $calls[0][0]['degraded'] );
		$this->assertSame( array( 'api_unavailable' ), $calls[0][0]['reasons'] );
	}

	public function testDecisionActionFiresOncePerAddressAndNotForAnEmptyOne(): void {
		$service = $this->service( array(), MockTransport::responding_with( array(), 202 ) );
		$calls   = $this->record_decision_actions();

		$service->check( '  ', 'woocommerce' );
		$service->check( 'jane@shop-customer.com', 'woocommerce' );
		$service->check( ' jane@shop-customer.com ', 'registration' );
		$service->check( 'john@other-customer.com', 'woocommerce' );

		$this->assertSame( array( 'shop-customer.com', 'other-customer.com' ), array_column( array_column( $calls->getArrayCopy(), 0 ), 'domain' ) );
		// WooCommerce has no form id.
		$this->assertSame( array( 'adapter' => 'woocommerce', 'form_id' => null ), $calls[0][1] );
	}

	/**
	 * @return array<string, array{0: string, 1: bool, 2: bool, 3: \Throwable}>
	 */
	public static function throwingListeners(): array {
		return array(
			'allow, exception' => array( 'allow', false, false, new \RuntimeException( 'Slack is down' ) ),
			'flag, exception'  => array( 'flag', false, true, new \RuntimeException( 'Slack is down' ) ),
			'deny, exception'  => array( 'block', true, false, new \RuntimeException( 'Slack is down' ) ),
			'deny, PHP error'  => array( 'block', true, false, new \TypeError( 'Slack is down' ) ),
		);
	}

	/**
	 * @dataProvider throwingListeners
	 */
	public function testThrowingListenerLeavesTheDecisionAloneAndIsLogged( string $policy, bool $denied, bool $flagged, \Throwable $thrown ): void {
		$service = $this->service(
			array( 'verdict_actions' => array( 'disposable' => $policy ) ),
			MockTransport::responding_with( array(), 202 )
		);
		add_action(
			'hostsherlock_email_guard_decision',
			static function () use ( $thrown ) {
				throw $thrown;
			}
		);

		$log      = (string) tempnam( sys_get_temp_dir(), 'heg' );
		$previous = (string) ini_set( 'error_log', $log );
		try {
			$decision = $service->check( 'x@mailinator.com', 'comments' );
			$logged   = (string) file_get_contents( $log );
		} finally {
			ini_set( 'error_log', $previous );
			unlink( $log );
		}

		$this->assertSame( $denied, $decision->is_denied() );
		$this->assertSame( $flagged, $decision->is_flagged() );
		$this->assertSame( $denied, '' !== $decision->message() );
		$this->assertCount( 1, ( new DecisionLog( new Settings() ) )->entries() );
		$this->assertStringContainsString( get_class( $thrown ) . ': Slack is down', $logged );
	}
}
