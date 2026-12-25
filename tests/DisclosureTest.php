<?php
/**
 * What the plugin sends is what it discloses: every field of a decision event
 * is named in readme.txt and in the suggested privacy policy text.
 */

namespace {

	$GLOBALS['disclosure_test_policy'] = array();

	function wp_add_privacy_policy_content( $plugin_name, $policy_text ) {
		$GLOBALS['disclosure_test_policy'][ $plugin_name ] = $policy_text;
	}
}

namespace HostSherlock\EmailGuardWp\Tests {

	use HostSherlock\EmailGuardWp\Admin\PrivacyPolicy;
	use HostSherlock\EmailGuardWp\Guard\Action;
	use HostSherlock\EmailGuardWp\Guard\Guard;
	use HostSherlock\EmailGuardWp\Guard\Reporter;
	use HostSherlock\EmailGuardWp\Guard\Result;
	use HostSherlock\EmailGuardWp\Guard\Verdict;
	use HostSherlock\EmailGuardWp\Tests\Support\MockTransport;
	use PHPUnit\Framework\TestCase;

	final class DisclosureTest extends TestCase {

		protected function setUp(): void {
			wp_stubs_reset();
			$GLOBALS['disclosure_test_policy'] = array();
		}

		/**
		 * @return string[] The fields a decision event really carries.
		 */
		private function event_fields(): array {
			$reporter = new Reporter( 'k', 'site-1', Guard::DEFAULT_BASE_URL, 800, MockTransport::responding_with( array(), 202 ) );
			$reporter->record( new Result( Verdict::DISPOSABLE, Action::DENY, array(), false, false, null, false, null, 'mailinator.com' ) );

			return array_keys( $reporter->pending()[0] );
		}

		private function readme_section( string $title ): string {
			$readme = (string) file_get_contents( dirname( __DIR__ ) . '/readme.txt' );
			$this->assertSame( 1, preg_match( '/^== ' . $title . ' ==\n(.*?)(?=^== |\z)/ms', $readme, $match ) );

			return $match[1];
		}

		public function testReadmeNamesEveryEndpointAndEventField(): void {
			$section = $this->readme_section( 'External services' );

			foreach ( array( '/v1/verify/single', '/v1/guard/events', '/v1/credits', '/v1/domains/{domain}/dmarc', '/v1/domains/{domain}/dmarc/check', '/v1/domains/{domain}/changes', '/v1/domains/{domain}/next-steps' ) as $endpoint ) {
				$this->assertStringContainsString( $endpoint, $section );
			}
			foreach ( $this->event_fields() as $field ) {
				$this->assertStringContainsString( '* `' . $field . '`:', $section );
			}
		}

		public function testPrivacyPolicyTextIsRegisteredAndNamesEveryEventField(): void {
			( new PrivacyPolicy() )->register();
			$this->assertSame( array(), $GLOBALS['disclosure_test_policy'] );
			do_action( 'admin_init' );

			$this->assertSame( array( 'HostSherlock Email Guard' ), array_keys( $GLOBALS['disclosure_test_policy'] ) );
			$text = $GLOBALS['disclosure_test_policy']['HostSherlock Email Guard'];
			$this->assertStringContainsString( 'api.hostsherlock.com', $text );
			foreach ( $this->event_fields() as $field ) {
				$this->assertMatchesRegularExpression( '/[(\s]' . $field . '[),]/', $text );
			}
		}

		public function testReadmeNamesNoOtherApiHost(): void {
			$readme = (string) file_get_contents( dirname( __DIR__ ) . '/readme.txt' );
			$this->assertStringNotContainsStringIgnoringCase( 'emailsherlock.com', $readme );

			preg_match_all( '/\bapi\.[a-z.-]+\.[a-z]+/', $readme, $hosts );
			$this->assertSame( array( 'api.hostsherlock.com' ), array_values( array_unique( $hosts[0] ) ) );
		}
	}
}
