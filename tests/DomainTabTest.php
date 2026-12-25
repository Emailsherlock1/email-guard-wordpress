<?php
/**
 * The "Your domain" tab against a stubbed API: it asks nothing before the
 * start, shows the record and the check result, reads the feed at most once an
 * hour, and says something for every refusal.
 */

namespace {

	/** Thrown where WordPress would redirect and the handler would exit. */
	final class Domain_Tab_Redirected extends \Error {
	}

	function check_admin_referer( $action = -1, $query_arg = '_wpnonce' ) {
		$GLOBALS['domain_tab_test_referers'][] = $action;

		return 1;
	}

	function wp_safe_redirect( $location ) {
		throw new Domain_Tab_Redirected( $location );
	}
}

namespace HostSherlock\EmailGuardWp\Tests {

	use HostSherlock\EmailGuardWp\Admin\ApiRefusal;
	use HostSherlock\EmailGuardWp\Admin\DomainTab;
	use HostSherlock\EmailGuardWp\DomainMonitor;
	use HostSherlock\EmailGuardWp\Settings;
	use PHPUnit\Framework\TestCase;

	final class DomainTabTest extends TestCase {

		private const START_BUTTON = 'Start DMARC monitoring';
		private const SHOP_API     = 'https://api.hostsherlock.com/v1/domains/shop-site.de';

		protected function setUp(): void {
			wp_stubs_reset();
			$GLOBALS['domain_tab_test_referers'] = array();
			$GLOBALS['wp_stub_home']             = 'https://www.shop-site.de/blog';
		}

		public function testWithoutAKeyTheTabExplainsAndAsksNothing(): void {
			$screen = $this->screen();

			$this->assertStringContainsString( 'This tab needs a HostSherlock API key.', $screen );
			$this->assertStringContainsString( ApiRefusal::DASHBOARD_URL . '/guard/properties', $screen );
			$this->assertStringNotContainsString( self::START_BUTTON, $screen );
			$this->assertSame( array(), $this->requests() );

			// Posted by hand, the button's handler asks nothing either.
			$this->press( 'handle_start' );
			$this->assertSame( array(), $this->requests() );
		}

		public function testWithAKeyOpeningTheTabAsksNothingBeforeTheStart(): void {
			$this->save_key( 'k' );

			$screen = $this->screen();

			$this->assertStringContainsString( 'Taken from your site address.', $screen );
			$this->assertStringContainsString( self::START_BUTTON, $screen );
			$this->assertStringContainsString( 'value="' . DomainTab::START_ACTION . '"', $screen );
			$this->assertSame( array(), $this->requests() );
		}

		/**
		 * @dataProvider hostsWithoutPublicDns
		 */
		public function testASiteWithoutAPublicDomainAsksNothing( string $home, string $domain ): void {
			$this->save_key( 'k' );
			$GLOBALS['wp_stub_home'] = $home;

			$this->assertStringContainsString( 'This tab would work on ' . $domain . ', which is not a public domain.', $this->screen() );
			$this->press( 'handle_start' );
			$this->assertSame( array(), $this->requests() );
		}

		public static function hostsWithoutPublicDns(): array {
			return array(
				'localhost'  => array( 'http://localhost:8888', 'localhost' ),
				'ip address' => array( 'http://192.168.1.20', '192.168.1.20' ),
				'local name' => array( 'http://shop.local', 'shop.local' ),
			);
		}

		public function testStartShowsTheRecordToPublishAndTheCheckConfirmsIt(): void {
			$this->save_key( 'k' );
			$this->api( array( '/dmarc' => $this->setup_answer( 'not_found', $this->record() ) ) );

			$target = $this->press( 'handle_start' );

			$this->assertSame( DomainTab::url(), $target );
			$this->assertSame( array( DomainTab::START_ACTION ), $GLOBALS['domain_tab_test_referers'] );
			$this->assertSame( array( 'POST ' . self::SHOP_API . '/dmarc' ), $this->requests() );
			$this->assertSame( 'k', $GLOBALS['wp_stub_http_requests'][0]['args']['headers']['X-API-Key'] );

			$screen = $this->screen();
			$this->assertStringContainsString( 'No DMARC record found', $screen );
			$this->assertStringContainsString( '<code>_dmarc.shop-site.de</code>', $screen );
			$this->assertStringContainsString( '>v=DMARC1; p=none; rua=mailto:abc@reports.sherlockid.com</code>', $screen );
			$this->assertStringContainsString( 'For shop-site.de that is at Cloudflare.', $screen );
			$this->assertStringContainsString( 'Next steps appear once', $screen );
			$this->assertStringNotContainsString( self::START_BUTTON, $screen );
			// Unconfirmed: the reports are not asked for.
			$this->assertNotContains( 'GET ' . self::SHOP_API . '/next-steps', $this->requests() );

			$this->api(
				array(
					'/dmarc/check' => $this->setup_answer( 'found', null ),
					'/next-steps'  => $this->steps_answer(),
				)
			);
			$this->press( 'handle_check' );

			$this->assertContains( 'POST ' . self::SHOP_API . '/dmarc/check', $this->requests() );
			$screen = $this->screen();
			$this->assertStringContainsString( 'Record is live', $screen );
			$this->assertStringNotContainsString( 'hostsherlock-email-guard-record-value', $screen );
			$this->assertStringContainsString( 'Step 2 of 3: Align your sources', $screen );
			$this->assertStringContainsString( 'Turn on DKIM at Mailchimp.', $screen );
			$this->assertStringContainsString( 'Messages: 1,412, passed DMARC: 3', $screen );
			$this->assertStringContainsString( 'Open in the Fix Guide: SPF, TLS.', $screen );
		}

		public function testAnExistingRecordIsReplacedNotDoubled(): void {
			$record = array_merge(
				$this->record(),
				array(
					'action'                     => 'replace',
					'current'                    => 'v=DMARC1; p=reject; rua=mailto:a%2Bb@other.de',
					'report_authorization_names' => array( 'shop-site.de._report._dmarc.other.de' ),
				)
			);
			$this->start_with( $this->setup_answer( 'wrong_record', $record ) );

			$screen = $this->screen();

			$this->assertStringContainsString( 'Do not add a second one', $screen );
			// Shown as published, percent-encoding included.
			$this->assertStringContainsString( '<code>v=DMARC1; p=reject; rua=mailto:a%2Bb@other.de</code>', $screen );
			$this->assertStringContainsString( 'shop-site.de._report._dmarc.other.de', $screen );
		}

		public function testAnUnknownRecordTextAsksForTheAddressOnly(): void {
			$this->start_with( $this->setup_answer( 'wrong_record', array_merge( $this->record(), array( 'action' => 'add_address', 'value' => 'mailto:abc@reports.sherlockid.com' ) ) ) );

			$screen = $this->screen();

			$this->assertStringContainsString( 'Add this address to the rua tag', $screen );
			$this->assertStringContainsString( '<th scope="row">Address</th>', $screen );
		}

		public function testAnUnfinishedLookupShowsNoRecord(): void {
			$this->start_with( $this->setup_answer( 'unknown', null ) );

			$screen = $this->screen();

			$this->assertStringContainsString( 'could not look up the record just now', $screen );
			$this->assertStringContainsString( 'value="' . DomainTab::CHECK_ACTION . '"', $screen );
			$this->assertStringNotContainsString( 'hostsherlock-email-guard-record-value', $screen );
		}

		public function testTheFeedShowsTheLatestEntriesAndIsReadOncePerHour(): void {
			$this->start_with( $this->setup_answer( 'not_found', $this->record() ) );
			$this->api( array( '/changes' => $this->changes_answer() ) );
			$GLOBALS['wp_stub_http_requests'] = array();

			$screen = $this->screen();
			$this->screen();

			$this->assertSame( array( 'GET ' . self::SHOP_API . '/changes?limit=50' ), $this->requests() );
			$this->assertSame( HOUR_IN_SECONDS, $GLOBALS['wp_stub_transient_ttl'][ DomainMonitor::CHANGES_TRANSIENT ] );
			$this->assertStringContainsString( 'Listed on SpamCop &lt;b&gt;', $screen );
			$this->assertStringContainsString( '2026-12-24 06:12', $screen );
			$this->assertStringContainsString( 'DNS records changed', $screen );
			$this->assertStringNotContainsString( 'jQuery', $screen );
			$this->assertStringContainsString( 'Changes to detected website technology left out here: 2.', $screen );
			$this->assertStringContainsString( ApiRefusal::DASHBOARD_URL . '/monitoring"', $screen );
		}

		public function testTheFeedStopsAtTheDisplayLimit(): void {
			$this->start_with( $this->setup_answer( 'not_found', $this->record() ) );
			$rows = array();
			for ( $i = 1; $i <= DomainMonitor::MAX_CHANGES + 1; $i++ ) {
				$rows[] = $this->change( 'dns', 'Change number ' . $i . '.' );
			}
			$this->api( array( '/changes' => array( 200, array( 'history_from' => null, 'next_offset' => null, 'changes' => $rows ) ) ) );

			$screen = $this->screen();

			$this->assertStringContainsString( 'Change number ' . DomainMonitor::MAX_CHANGES . '.', $screen );
			$this->assertStringNotContainsString( 'Change number ' . ( DomainMonitor::MAX_CHANGES + 1 ) . '.', $screen );
		}

		/**
		 * @dataProvider emptyFeeds
		 */
		public function testAnEmptyFeedSaysHowFarItLooked( array $body, string $expected ): void {
			$this->start_with( $this->setup_answer( 'not_found', $this->record() ) );
			$this->api( array( '/changes' => array( 200, $body ) ) );

			$this->assertStringContainsString( $expected, $this->screen() );
		}

		public function emptyFeeds(): array {
			$from = '2026-11-25T16:03:54+00:00';

			return array(
				'nothing in the window' => array( array( 'history_from' => $from, 'next_offset' => null, 'changes' => array() ), 'No changes recorded since 2026-11-25.' ),
				'no window'             => array( array( 'history_from' => null, 'next_offset' => null, 'changes' => array() ), 'No changes recorded yet.' ),
				'more rows behind'      => array( array( 'history_from' => $from, 'next_offset' => 50, 'changes' => array() ), 'No other changes among the latest entries since 2026-11-25.' ),
				'technology only'       => array( array( 'history_from' => null, 'next_offset' => null, 'changes' => array( $this->change( 'tech stack', 'jQuery detected' ) ) ), 'No other changes among the latest entries.' ),
			);
		}

		public function testAnotherKeyOrDomainSeesNothingOfTheStoredAnswers(): void {
			$this->start_with( $this->setup_answer( 'found', null ) );
			$this->api( array( '/changes' => $this->changes_answer(), '/next-steps' => $this->steps_answer() ) );
			$this->assertStringContainsString( 'Align your sources', $this->screen() );
			$GLOBALS['wp_stub_http_requests'] = array();

			$this->save_key( 'key-of-another-account' );
			$other_key = $this->screen();
			$this->save_key( 'k' );
			$GLOBALS['wp_stub_home'] = 'https://other-site.de';
			$other_domain            = $this->screen();

			foreach ( array( $other_key, $other_domain ) as $screen ) {
				$this->assertStringContainsString( self::START_BUTTON, $screen );
				$this->assertStringNotContainsString( 'SpamCop', $screen );
				$this->assertStringNotContainsString( 'Align your sources', $screen );
			}
			$this->assertSame( array(), $this->requests() );
			$this->assertStringNotContainsString( '"k"', (string) json_encode( array( $GLOBALS['wp_stub_options'][ DomainMonitor::STATE_OPTION ], $GLOBALS['wp_stub_transients'] ) ), 'the key itself is stored outside the settings' );
		}

		public function testADomainTheAccountStoppedWatchingGoesBackToTheStart(): void {
			$this->start_with( $this->setup_answer( 'not_found', $this->record() ) );
			$this->api( array( '/changes' => array( 404, $this->error( 'not_found', 'Your account does not watch this domain.' ) ) ) );

			$screen = $this->screen();

			$this->assertStringContainsString( 'does not watch shop-site.de anymore', $screen );
			$this->assertStringContainsString( self::START_BUTTON, $screen );
			$GLOBALS['wp_stub_http_requests'] = array();
			$this->screen();
			$this->assertSame( array(), $this->requests() );
		}

		public function testARefusedCheckKeepsTheRecordOnScreen(): void {
			$this->start_with( $this->setup_answer( 'not_found', $this->record() ) );
			$this->api( array( '/dmarc/check' => array( 429, $this->error( 'check_limit_reached', 'x' ) ) ) );

			$this->press( 'handle_check' );

			$screen = $this->screen();
			$this->assertStringContainsString( 'has used its DNS checks for this hour', $screen );
			$this->assertStringContainsString( 'hostsherlock-email-guard-record-value', $screen );
		}

		/**
		 * Every gate of the setup call, each with its message and link.
		 *
		 * @dataProvider gates
		 * @param mixed $answer HTTP answer or WP_Error.
		 */
		public function testEveryGateOfTheStartMapsToAMessage( $answer, string $message, string $path ): void {
			$this->start_with( $answer );

			$screen = $this->screen();

			$this->assertStringContainsString( esc_html( $message ), $screen );
			$this->assertStringContainsString( self::START_BUTTON, $screen );
			if ( '' !== $path ) {
				$this->assertStringContainsString( 'href="' . ApiRefusal::DASHBOARD_URL . $path . '"', $screen );
			} else {
				$this->assertStringNotContainsString( 'href="' . ApiRefusal::DASHBOARD_URL, $screen );
			}
			// A refused start is not a watched domain: no feed is read.
			$this->assertCount( 1, $this->requests() );
		}

		public function gates(): array {
			$slots    = 'You have reached the limit of 25 watched domains on your plan. Upgrade to add more.';
			$disabled = 'Monitoring is disabled for this account. Contact support.';
			$confirm  = 'Confirm your email address to use the API.';
			$freemail = 'Only the mail provider behind shop-site.de can publish its DNS records.';
			$scope    = $this->error( 'forbidden', 'This API key is not granted the "monitoring:write" scope.' );

			$scope['error']['required_scope'] = 'monitoring:write';

			return array(
				'monitor flag off'      => array( array( 403, $this->error( 'forbidden', $disabled ) ), $disabled, '/monitoring' ),
				'email not confirmed'   => array( array( 403, $this->error( 'forbidden', $confirm ) ), $confirm, '/monitoring' ),
				'403 without a body'    => array( array( 403, array() ), 'cannot monitor domains right now', '/monitoring' ),
				'key without the scope' => array( array( 403, $scope ), 'Create a new Guard key with it ticked', '/guard/properties' ),
				'no free watch slot'    => array( array( 409, $this->error( 'watch_limit_reached', $slots ) ), $slots, '/monitoring/plans' ),
				'freemail domain'       => array( array( 422, $this->error( 'freemail_domain', $freemail ) ), $freemail, '/monitoring' ),
				'domain does not exist' => array( array( 422, $this->error( 'domain_not_found', 'That domain does not exist.' ) ), 'That domain does not exist.', '' ),
				'rejected key'          => array( array( 401, $this->error( 'unauthorized', 'Invalid API key.' ) ), 'The API rejected this key.', '/api/keys' ),
				'rate limit'            => array( array( 429, $this->error( 'rate_limit_exceeded', 'x' ) ), 'Try again in a minute.', '' ),
				'server error'          => array( array( 500, array() ), 'Unexpected answer from the API: HTTP 500.', '' ),
				'unreadable answer'     => array( array( 200, array( 'hello' => 'world' ) ), 'in a form this version of the plugin cannot read', '' ),
				'no connection'         => array( new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ), 'Could not reach the API: cURL error 28: Operation timed out', '' ),
			);
		}

		public function testReportsOfAnotherAccountMapToAMessageInTheirBox(): void {
			$this->start_with( $this->setup_answer( 'found', null ) );
			$this->api(
				array(
					'/changes'    => $this->changes_answer(),
					'/next-steps' => array( 403, $this->error( 'report_owner_required', 'x' ) ),
				)
			);

			$screen = $this->screen();

			$this->assertStringContainsString( 'Only the account whose report address is in the DMARC record of shop-site.de', $screen );
			$this->assertStringContainsString( 'href="' . ApiRefusal::DASHBOARD_URL . '/dmarc"', $screen );
			$this->assertStringContainsString( 'SpamCop', $screen, 'the refusal of one box hid the other' );
			$this->assertSame( 5 * MINUTE_IN_SECONDS, $GLOBALS['wp_stub_transient_ttl'][ DomainMonitor::STEPS_TRANSIENT ] );
		}

		public function testAFilterNamesAnotherDomain(): void {
			$this->save_key( 'k' );
			add_filter(
				'hostsherlock_email_guard_domain',
				static function () {
					return 'Shop-Mail.de';
				}
			);

			$this->assertStringNotContainsString( 'Taken from your site address.', $this->screen() );
			$this->press( 'handle_start' );

			$this->assertSame( array( 'POST https://api.hostsherlock.com/v1/domains/shop-mail.de/dmarc' ), $this->requests() );
		}

		private function save_key( string $key ): void {
			update_option( Settings::OPTION, array( 'api_key' => $key ) );
		}

		/**
		 * @param mixed $answer What the start call answers.
		 */
		private function start_with( $answer ): void {
			$this->save_key( 'k' );
			$this->api( array( '/dmarc' => $answer ) );
			$this->press( 'handle_start' );
		}

		/** @return string Where the handler redirected to. */
		private function press( string $handler ): string {
			try {
				( new DomainTab( new Settings() ) )->{$handler}();
			} catch ( \Domain_Tab_Redirected $redirect ) {
				return $redirect->getMessage();
			}

			$this->fail( 'The handler did not redirect.' );
		}

		private function screen(): string {
			ob_start();
			( new DomainTab( new Settings() ) )->render();

			return (string) ob_get_clean();
		}

		/**
		 * Answer by the end of the path; every other path gives an empty feed.
		 *
		 * @param array $answers Path below the domain => array( status, body ) or WP_Error.
		 */
		private function api( array $answers ): void {
			$GLOBALS['wp_stub_http_response'] = static function ( string $url ) use ( $answers ) {
				$path   = (string) preg_replace( '~^.*/v1/domains/[^/]+~', '', (string) strtok( $url, '?' ) );
				$answer = $answers[ $path ] ?? array( 200, array( 'history_from' => null, 'next_offset' => null, 'changes' => array() ) );

				return $answer instanceof \WP_Error ? $answer : array( 'code' => $answer[0], 'body' => (string) json_encode( $answer[1] ) );
			};
		}

		/** @return string[] "METHOD url" of every request so far. */
		private function requests(): array {
			return array_map(
				static function ( array $request ): string {
					return $request['method'] . ' ' . $request['url'];
				},
				$GLOBALS['wp_stub_http_requests']
			);
		}

		private function record(): array {
			return array(
				'host'                       => '_dmarc.shop-site.de',
				'type'                       => 'TXT',
				'value'                      => 'v=DMARC1; p=none; rua=mailto:abc@reports.sherlockid.com',
				'action'                     => 'create',
				'current'                    => null,
				'report_authorization_names' => array(),
			);
		}

		private function setup_answer( string $status, ?array $record ): array {
			return array(
				200,
				array(
					'domain'       => 'shop-site.de',
					'status'       => $status,
					'confirmed'    => 'found' === $status,
					'record'       => $record,
					'dns_provider' => array( 'name' => 'Cloudflare', 'nameservers' => array( 'a.ns.cloudflare.com' ) ),
					'watch_slots'  => array( 'used' => 1, 'max' => 25 ),
				),
			);
		}

		private function error( string $code, string $message ): array {
			return array( 'error' => array( 'code' => $code, 'message' => $message ) );
		}

		private function change( string $tag, string $title ): array {
			return array( 'type' => 't', 'tag' => $tag, 'title' => $title, 'description' => null, 'created_at' => '2026-12-24T06:12:00+00:00', 'changes' => array() );
		}

		private function changes_answer(): array {
			return array(
				200,
				array(
					'history_from' => '2026-11-25T16:03:54+00:00',
					'next_offset'  => null,
					'changes'      => array(
						$this->change( 'blacklist', 'Listed on SpamCop <b>' ),
						$this->change( 'tech stack', 'jQuery no longer detected' ),
						$this->change( 'dns', 'DNS records changed' ),
						$this->change( 'tech stack', 'jQuery detected' ),
					),
				),
			);
		}

		private function steps_answer(): array {
			return array(
				200,
				array(
					'domain'            => 'shop-site.de',
					'policy'            => array( 'tag' => 'p', 'value' => 'none' ),
					'ladder'            => array(
						'done'  => 1,
						'total' => 3,
						'steps' => array(
							array( 'stage' => 'monitor', 'state' => 'done', 'label' => 'Reports arrive', 'description' => 'd1', 'dns' => null ),
							array( 'stage' => 'align', 'state' => 'current', 'label' => 'Align your sources', 'description' => 'd2', 'dns' => null ),
							array( 'stage' => 'reject', 'state' => 'todo', 'label' => 'Publish p=reject', 'description' => 'd3', 'dns' => 'edit' ),
						),
					),
					'unaligned_sources' => array( array( 'name' => 'Mailchimp', 'messages' => 1412, 'aligned_messages' => 3, 'why' => 'w', 'fix' => 'Turn on DKIM at Mailchimp.' ) ),
					'findings'          => array( array( 'key' => 'spf', 'label' => 'SPF' ), array( 'key' => 'tls', 'label' => 'TLS' ) ),
				),
			);
		}
	}
}
