<?php
/**
 * Settings: defaults, policy mapping onto block_on / review_on, sanitize.
 */

namespace HostSherlock\EmailGuardWp\Tests;

use HostSherlock\EmailGuardWp\Settings;
use PHPUnit\Framework\TestCase;

final class SettingsTest extends TestCase {

	protected function setUp(): void {
		wp_stubs_reset();
	}

	public function testDefaultPolicyMatchesSpecDefaultsPlusSignalsFlagged(): void {
		$settings = new Settings();

		$this->assertSame( array( 'invalid', 'disposable', 'blocked_domain' ), $settings->block_on() );
		$this->assertSame( array( 'relay', 'spam_trap', 'parked' ), $settings->review_on() );
		$this->assertTrue( (bool) $settings->get( 'fail_open' ) );
		$this->assertNull( $settings->api_key() );
		$this->assertNull( $settings->site_key() );
	}

	public function testEveryFormEnabledByDefault(): void {
		$settings = new Settings();
		foreach ( array_keys( Settings::defaults()['forms'] ) as $form_id ) {
			$this->assertTrue( $settings->form_enabled( $form_id ), $form_id );
		}
		$this->assertFalse( $settings->form_enabled( 'nonexistent' ) );
	}

	public function testStoredSettingsMergeOverDefaults(): void {
		update_option(
			Settings::OPTION,
			array(
				'api_key'         => ' key-1 ',
				'site_key'        => 'site-1',
				'verdict_actions' => array( 'role' => 'block' ),
				'forms'           => array( 'comments' => false ),
			)
		);
		$settings = new Settings();

		$this->assertSame( 'key-1', $settings->api_key() );
		$this->assertSame( 'site-1', $settings->site_key() );
		// Partial verdict_actions keeps defaults for the untouched tokens.
		$this->assertSame( array( 'invalid', 'disposable', 'role', 'blocked_domain' ), $settings->block_on() );
		$this->assertFalse( $settings->form_enabled( 'comments' ) );
		$this->assertTrue( $settings->form_enabled( 'registration' ) );
	}

	public function testSpamTrapActionMapsOntoThePolicyLists(): void {
		update_option( Settings::OPTION, array( 'verdict_actions' => array( 'spam_trap' => 'block' ) ) );
		$settings = new Settings();

		$this->assertSame( array( 'invalid', 'disposable', 'spam_trap', 'blocked_domain' ), $settings->block_on() );
		$this->assertSame( array( 'relay', 'parked' ), $settings->review_on() );

		$clean = $settings->sanitize( array( 'verdict_actions' => array( 'spam_trap' => 'allow' ) ) );
		$this->assertSame( 'allow', $clean['verdict_actions']['spam_trap'] );
	}

	public function testFreeEmailIsOffOnEveryFormByDefault(): void {
		$settings = new Settings();
		foreach ( array_keys( Settings::defaults()['forms'] ) as $form_id ) {
			$this->assertSame( 'allow', $settings->free_email_action( $form_id ), $form_id );
			$this->assertNotContains( 'free_email', $settings->block_on( $form_id ), $form_id );
			$this->assertNotContains( 'free_email', $settings->review_on( $form_id ), $form_id );
		}
		$this->assertSame( 'allow', $settings->free_email_action( 'custom_adapter' ) );
	}

	public function testFreeEmailActsOnlyOnTheFormItIsSetFor(): void {
		update_option(
			Settings::OPTION,
			array(
				'free_email_actions' => array(
					'contact_form_7' => 'block',
					'wpforms'        => 'flag',
				),
			)
		);
		$settings = new Settings();

		$this->assertContains( 'free_email', $settings->block_on( 'contact_form_7' ) );
		$this->assertContains( 'free_email', $settings->review_on( 'wpforms' ) );
		$this->assertNotContains( 'free_email', $settings->block_on( 'comments' ) );
		$this->assertNotContains( 'free_email', $settings->review_on( 'comments' ) );
		// The site-wide policy never carries it.
		$this->assertNotContains( 'free_email', $settings->guard_config()['block_on'] );
	}

	public function testSanitizeKeepsKnownFormsAndActionsOfFreeEmail(): void {
		$clean = ( new Settings() )->sanitize(
			array(
				'free_email_actions' => array(
					'contact_form_7' => 'block',
					'wpforms'        => 'bogus-action',
					'nonexistent'    => 'block',
				),
			)
		);

		$this->assertSame( 'block', $clean['free_email_actions']['contact_form_7'] );
		$this->assertSame( 'allow', $clean['free_email_actions']['wpforms'] );
		$this->assertSame( array_keys( Settings::defaults()['forms'] ), array_keys( $clean['free_email_actions'] ) );
	}

	public function testGuardConfigShape(): void {
		update_option( Settings::OPTION, array( 'api_key' => 'k', 'fail_open' => false ) );
		$config = ( new Settings() )->guard_config();

		$this->assertSame( 'k', $config['api_key'] );
		$this->assertFalse( $config['fail_open'] );
		$this->assertSame( array( 'invalid', 'disposable', 'blocked_domain' ), $config['block_on'] );
		$this->assertSame( array( 'relay', 'spam_trap', 'parked' ), $config['review_on'] );
		$this->assertSame( 800, $config['timeout_ms'] );
		$this->assertSame( 'https://api.hostsherlock.com', $config['base_url'] );
	}

	public function testSanitizeCoercesAndClamps(): void {
		$settings = new Settings();
		$clean    = $settings->sanitize(
			array(
				'api_key'         => "  key\n",
				'verdict_actions' => array(
					'invalid' => 'allow',
					'role'    => 'bogus-action',
				),
				'forms'           => array( 'comments' => '1' ),
				'log_size'        => '9999',
				'blocked_message' => '<script>x</script>Hi',
			)
		);

		$this->assertSame( 'key', $clean['api_key'] );
		$this->assertSame( 'allow', $clean['verdict_actions']['invalid'] );
		// Unknown action falls back to the default for that token.
		$this->assertSame( 'allow', $clean['verdict_actions']['role'] );
		// Unchecked boxes are absent from POST and become false.
		$this->assertFalse( $clean['fail_open'] );
		$this->assertFalse( $clean['log_enabled'] );
		$this->assertTrue( $clean['forms']['comments'] );
		$this->assertFalse( $clean['forms']['registration'] );
		$this->assertSame( 200, $clean['log_size'] );
		$this->assertSame( 'xHi', $clean['blocked_message'] );
	}

	public function testSanitizeRejectsWrongShapes(): void {
		$settings = new Settings();
		$clean    = $settings->sanitize(
			array(
				'api_key'         => array( 'smuggled' ),
				'verdict_actions' => 'block',
				'forms'           => 'all',
				'log_size'        => '-5',
				'blocked_message' => array( '<b>x</b>' ),
			)
		);

		$this->assertSame( '', $clean['api_key'] );
		$this->assertSame( '', $clean['blocked_message'] );
		// A scalar where a map belongs: every token keeps its default.
		$this->assertSame( Settings::defaults()['verdict_actions'], $clean['verdict_actions'] );
		$this->assertSame( array_fill_keys( array_keys( Settings::defaults()['forms'] ), false ), $clean['forms'] );
		$this->assertSame( 5, $clean['log_size'] );
		// Unknown keys never reach the stored option.
		$this->assertEqualsCanonicalizing( array_keys( Settings::defaults() ), array_keys( $clean ) );
	}

	public function testSanitizeNormalisesActionCase(): void {
		$clean = ( new Settings() )->sanitize( array( 'verdict_actions' => array( 'role' => 'BLOCK' ) ) );

		$this->assertSame( 'block', $clean['verdict_actions']['role'] );
	}

	public function testBlockedMessageFallsBackToDefault(): void {
		$settings = new Settings();
		$this->assertNotSame( '', $settings->blocked_message() );

		update_option( Settings::OPTION, array( 'blocked_message' => 'Custom message.' ) );
		$this->assertSame( 'Custom message.', ( new Settings() )->blocked_message() );
	}

	public function testDecisionEventsAreOffUntilTheOwnerOptsIn(): void {
		// Settings saved before the option existed: a key, no send_events.
		update_option( Settings::OPTION, array( 'api_key' => 'k' ) );
		$settings = new Settings();
		$this->assertFalse( $settings->send_events() );
		$this->assertNull( $settings->events_api_key() );
		$this->assertSame( 'k', $settings->api_key() );

		$this->assertFalse( $settings->sanitize( array( 'api_key' => 'k' ) )['send_events'] );
		$clean = $settings->sanitize( array( 'api_key' => 'k', 'send_events' => '1' ) );
		$this->assertTrue( $clean['send_events'] );

		update_option( Settings::OPTION, $clean );
		$this->assertSame( 'k', ( new Settings() )->events_api_key() );
	}

	public function testClientIdIsSavedAndCanBeRemoved(): void {
		$this->assertNull( ( new Settings() )->client_id() );
		$this->assertSame( '1317', ( new Settings() )->sanitize( array( 'client_id' => ' 1317 ' ) )['client_id'] );

		update_option( Settings::OPTION, array( 'client_id' => '1317' ) );
		$this->assertSame( '1317', ( new Settings() )->client_id() );
		$this->assertSame( '', ( new Settings() )->sanitize( array( 'client_id' => '' ) )['client_id'] );
		$this->assertSame( array(), $GLOBALS['wp_stub_settings_errors'] );
	}

	/**
	 * @dataProvider notAClientId
	 */
	public function testSomethingElseKeepsTheSavedClientIdAndSaysSo( string $typed ): void {
		update_option( Settings::OPTION, array( 'client_id' => '1317' ) );

		$this->assertSame( '1317', ( new Settings() )->sanitize( array( 'client_id' => $typed ) )['client_id'] );
		$this->assertCount( 1, $GLOBALS['wp_stub_settings_errors'] );
	}

	public static function notAClientId(): array {
		return array(
			'name'         => array( 'Bakery Smith' ),
			'zero'         => array( '0' ),
			'negative'     => array( '-5' ),
			'two ids'      => array( '1317 1318' ),
			'extra header' => array( "1317\r\nX-Other: 1" ),
			'too long'     => array( '12345678901' ),
		);
	}
}
