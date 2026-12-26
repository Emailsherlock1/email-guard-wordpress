<?php
/**
 * An agency's key works in one client account per site: every request names
 * the client when one is set, and none does without. The requests of the
 * connection test are covered in ConnectionTestTest.
 */

namespace HostSherlock\EmailGuardWp\Tests;

use HostSherlock\EmailGuardWp\Admin\KeyNotice;
use HostSherlock\EmailGuardWp\DomainMonitor;
use HostSherlock\EmailGuardWp\GuardService;
use HostSherlock\EmailGuardWp\KeyStatus;
use HostSherlock\EmailGuardWp\Settings;
use PHPUnit\Framework\TestCase;

final class ClientIdTest extends TestCase {

	protected function setUp(): void {
		wp_stubs_reset();
		$GLOBALS['wp_stub_home'] = 'https://shop-site.de';
	}

	/** Every call the plugin makes outside the connection test. */
	private function use_every_endpoint( array $stored ): void {
		update_option( Settings::OPTION, array_merge( array( 'api_key' => 'k', 'send_events' => true ), $stored ) );
		$GLOBALS['wp_stub_http_response'] = static function ( string $url ) {
			$body = false !== strpos( $url, '/dmarc' ) ? array( 'status' => 'found', 'confirmed' => true ) : array( 'result' => 'deliverable' );

			return array( 'code' => 200, 'body' => (string) json_encode( $body ) );
		};

		$service = new GuardService( new Settings() );
		$service->check( 'jane@realcompany.com', 'comments' );
		$service->flush_telemetry();

		$monitor = new DomainMonitor( new Settings() );
		$monitor->start();
		$monitor->check();
		$monitor->changes();
		$monitor->next_steps();

		$this->assertSame(
			array( '/v1/verify/single', '/v1/guard/events', '/v1/domains/shop-site.de/dmarc', '/v1/domains/shop-site.de/dmarc/check', '/v1/domains/shop-site.de/changes', '/v1/domains/shop-site.de/next-steps' ),
			array_map(
				static function ( array $request ): string {
					return (string) parse_url( $request['url'], PHP_URL_PATH );
				},
				$GLOBALS['wp_stub_http_requests']
			)
		);
	}

	public function testEveryRequestNamesTheClient(): void {
		$this->use_every_endpoint( array( 'client_id' => '1317' ) );

		foreach ( $GLOBALS['wp_stub_http_requests'] as $request ) {
			$this->assertSame( '1317', $request['args']['headers']['X-Client-Id'] ?? null, $request['url'] );
			$this->assertSame( 'k', $request['args']['headers']['X-API-Key'], $request['url'] );
		}
	}

	/**
	 * The API refuses an empty header, so it must be absent, not empty.
	 *
	 * @dataProvider withoutClient
	 */
	public function testWithoutAClientNoRequestCarriesTheHeader( array $stored ): void {
		$this->use_every_endpoint( $stored );

		foreach ( $GLOBALS['wp_stub_http_requests'] as $request ) {
			$this->assertArrayNotHasKey( 'X-Client-Id', $request['args']['headers'], $request['url'] );
		}
	}

	public static function withoutClient(): array {
		return array(
			'stored before the setting existed' => array( array() ),
			'empty'                             => array( array( 'client_id' => '' ) ),
			'blank'                             => array( array( 'client_id' => ' ' ) ),
		);
	}

	/** A new call that writes the key header itself would leave out the client. */
	public function testNoOtherClassBuildsTheKeyHeader(): void {
		$found = array();
		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( dirname( __DIR__ ) . '/includes', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			if ( false !== stripos( (string) file_get_contents( $file->getPathname() ), "'X-API-Key'" ) ) {
				$found[] = $file->getFilename();
			}
		}

		$this->assertSame( array( 'RequestHeaders.php' ), $found );
	}

	public function testARejectedClientIdKeepsTheDomainSetup(): void {
		update_option( Settings::OPTION, array( 'api_key' => 'k', 'client_id' => '1317' ) );
		$monitor = new DomainMonitor( new Settings() );

		$GLOBALS['wp_stub_http_response'] = array( 'code' => 200, 'body' => '{"status":"found","confirmed":true}' );
		$monitor->start();
		$GLOBALS['wp_stub_http_response'] = array( 'code' => 404, 'body' => '{"error":{"code":"client_not_found","message":"m"}}' );
		$monitor->check();

		$this->assertTrue( $monitor->is_started() );
		$this->assertSame( 'client_not_found', $monitor->state()['error']['code'] );
		$this->assertSame( 'client_not_found', $monitor->changes()['error']['code'] );
		$this->assertTrue( $monitor->is_started() );
	}

	public function testWhatWasReadForOneClientIsNotShownForAnother(): void {
		update_option( Settings::OPTION, array( 'api_key' => 'k', 'client_id' => '1317' ) );
		$GLOBALS['wp_stub_http_response'] = array( 'code' => 200, 'body' => '{"status":"found","confirmed":true}' );
		( new DomainMonitor( new Settings() ) )->start();
		( new KeyStatus( new Settings() ) )->record_account( 'k', '{"credits":{"total":5},"plan":"Free"}', '1317' );

		$this->assertTrue( ( new DomainMonitor( new Settings() ) )->is_started() );
		$this->assertSame( 5, ( new KeyStatus( new Settings() ) )->account()['total'] );

		foreach ( array( '1318', '' ) as $other ) {
			update_option( Settings::OPTION, array( 'api_key' => 'k', 'client_id' => $other ) );
			$this->assertFalse( ( new DomainMonitor( new Settings() ) )->is_started() );
			$this->assertNull( ( new KeyStatus( new Settings() ) )->account() );
		}
	}

	public function testThePaymentNoticeNamesTheClient(): void {
		update_option( Settings::OPTION, array( 'api_key' => 'k', 'client_id' => '1317' ) );
		$GLOBALS['wp_stub_http_response'] = array( 'code' => 402, 'body' => '{"error":{"code":"insufficient_credits"}}' );
		( new GuardService( new Settings() ) )->check( 'jane@realcompany.com', 'comments' );

		$settings = new Settings();
		ob_start();
		( new KeyNotice( $settings, new KeyStatus( $settings ) ) )->render();

		$this->assertStringContainsString( 'the client with ID 1317', (string) ob_get_clean() );
	}
}
