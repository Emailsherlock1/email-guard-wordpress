<?php
/**
 * A verify call refused with HTTP 402 tells the site owner; the form decision
 * stays that of any degraded check.
 */

namespace HostSherlock\EmailGuardWp\Tests;

use HostSherlock\EmailGuardWp\Admin\KeyNotice;
use HostSherlock\EmailGuardWp\Decision;
use HostSherlock\EmailGuardWp\Guard\Reason;
use HostSherlock\EmailGuardWp\GuardService;
use HostSherlock\EmailGuardWp\KeyStatus;
use HostSherlock\EmailGuardWp\Settings;
use PHPUnit\Framework\TestCase;

final class KeyNoticeTest extends TestCase {

	protected function setUp(): void {
		wp_stubs_reset();
		update_option( Settings::OPTION, array( 'api_key' => 'k' ) );
	}

	/**
	 * One submission in a request of its own.
	 *
	 * @param array|\WP_Error $answer What the verify call answers.
	 */
	private function submit( $answer ): Decision {
		$GLOBALS['wp_stub_http_response'] = $answer;

		return ( new GuardService( new Settings() ) )->check( 'jane@realcompany.com', 'comments' );
	}

	private static function refused( string $code ): array {
		return array( 'code' => 402, 'body' => (string) json_encode( array( 'error' => array( 'code' => $code, 'message' => 'm' ) ) ) );
	}

	private function notice( string $screen = 'dashboard' ): string {
		$GLOBALS['wp_stub_screen'] = $screen;
		$settings                  = new Settings();
		ob_start();
		( new KeyNotice( $settings, new KeyStatus( $settings ) ) )->render();

		return trim( (string) ob_get_clean() );
	}

	/**
	 * @dataProvider refusals
	 */
	public function testRefusedVerifyCallShowsTheReason( array $answer, string $reason ): void {
		$this->submit( $answer );

		foreach ( array( 'dashboard', 'settings_page_hostsherlock-email-guard' ) as $screen ) {
			$notice = $this->notice( $screen );
			$this->assertStringContainsString( $reason, $notice );
			$this->assertStringContainsString( 'href="' . KeyNotice::BILLING_URL . '"', $notice );
		}
		$this->assertSame( '', $this->notice( 'plugins' ) );
	}

	public static function refusals(): array {
		return array(
			'allowance used up' => array( self::refused( 'verify_allowance_exhausted' ), 'free monthly verify allowance' ),
			'no credits'        => array( self::refused( 'insufficient_credits' ), 'does not have enough credits' ),
			'no error code'     => array( array( 'code' => 402, 'body' => 'Payment Required' ), 'HTTP 402' ),
		);
	}

	/**
	 * @dataProvider otherFailures
	 */
	public function testOtherFailuresShowNothing( $answer ): void {
		$this->assertTrue( $this->submit( $answer )->result->degraded );
		$this->assertSame( '', $this->notice() );
	}

	public static function otherFailures(): array {
		return array(
			'timeout'      => array( new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) ),
			'server error' => array( array( 'code' => 503, 'body' => '{"error":{"code":"verify_unavailable"}}' ) ),
			'rate limit'   => array( array( 'code' => 429, 'body' => '{"error":{"code":"rate_limit_exceeded"}}' ) ),
		);
	}

	public function testFormDecisionOnA402IsThatOfAnyDegradedCheck(): void {
		$decision = $this->submit( self::refused( 'verify_allowance_exhausted' ) );
		$this->assertTrue( $decision->is_allowed() );
		$this->assertFalse( $decision->is_flagged() );
		$this->assertTrue( $decision->result->degraded );
		$this->assertSame( array( Reason::API_UNAVAILABLE, Reason::API_HTTP_4XX ), $decision->result->reasons );
		$this->assertStringContainsString( 'goes through unverified', $this->notice() );

		update_option( Settings::OPTION, array( 'api_key' => 'k', 'fail_open' => false ) );
		$this->assertTrue( $this->submit( self::refused( 'verify_allowance_exhausted' ) )->is_denied() );
		$this->assertStringContainsString( 'is rejected now', $this->notice() );
	}

	public function testNoticeStaysThroughAnOutageAndGoesWithTheNextAnsweredCheck(): void {
		$this->submit( self::refused( 'insufficient_credits' ) );

		$this->submit( new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) );
		$this->assertNotSame( '', $this->notice() );

		$this->submit( array( 'code' => 200, 'body' => '{"result":"unknown","degraded":true}' ) );
		$this->assertNotSame( '', $this->notice() );

		$this->submit( array( 'code' => 200, 'body' => '{"result":"valid"}' ) );
		$this->assertSame( '', $this->notice() );
	}

	public function testNoticeBelongsToTheRefusedKey(): void {
		$this->submit( self::refused( 'insufficient_credits' ) );

		update_option( Settings::OPTION, array( 'api_key' => 'new-key' ) );
		$this->assertSame( '', $this->notice() );
		update_option( Settings::OPTION, array() );
		$this->assertSame( '', $this->notice() );
	}

	public function testRepeatedRefusalKeepsTheFirstTime(): void {
		$first = array( 'key' => hash( 'sha256', 'k' ), 'code' => 'insufficient_credits', 'time' => 1 );
		set_transient( KeyStatus::REFUSAL_TRANSIENT, $first );

		$this->submit( self::refused( 'insufficient_credits' ) );

		$this->assertSame( $first, get_transient( KeyStatus::REFUSAL_TRANSIENT ) );
	}
}
