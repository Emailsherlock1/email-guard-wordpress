<?php
/**
 * The policy section of the settings screen: every token has its select, and
 * free mail has one per detected form.
 */

namespace HostSherlock\EmailGuardWp\Tests;

use HostSherlock\EmailGuardWp\Admin\SettingsPage;
use HostSherlock\EmailGuardWp\Plugin;
use HostSherlock\EmailGuardWp\Settings;
use PHPUnit\Framework\TestCase;

final class SettingsPageTest extends TestCase {

	protected function setUp(): void {
		wp_stubs_reset();
	}

	/** @param array $stored Stored plugin settings. */
	private function screen( array $stored = array() ): \DOMXPath {
		update_option( Settings::OPTION, $stored );
		$property = new \ReflectionProperty( Plugin::class, 'instance' );
		if ( PHP_VERSION_ID < 80100 ) {
			$property->setAccessible( true );
		}
		$property->setValue( null, null );
		$page = new SettingsPage( Plugin::boot() );
		$property->setValue( null, null );

		ob_start();
		$page->render();
		$document = new \DOMDocument();
		libxml_use_internal_errors( true );
		$document->loadHTML( (string) ob_get_clean() );
		libxml_clear_errors();

		return new \DOMXPath( $document );
	}

	/**
	 * The selected action of the one select with this field path; fails when
	 * the screen has none, so the setting could not be saved from there.
	 */
	private function selected( \DOMXPath $screen, string $field ): string {
		$name    = Settings::OPTION . $field;
		$selects = $screen->query( "//select[@name='$name']" );
		$this->assertSame( 1, $selects->length, "One select for $name" );
		$id = $selects->item( 0 )->getAttribute( 'id' );
		$this->assertSame( 1, $screen->query( "//label[@for='$id']" )->length, "One label for $name" );
		$options = $screen->query( "//select[@name='$name']/option[@selected]" );
		$this->assertSame( 1, $options->length, "One selected action for $name" );

		return $options->item( 0 )->getAttribute( 'value' );
	}

	public function testEveryPolicyTokenHasASelectShowingItsStoredAction(): void {
		$defaults = Settings::defaults()['verdict_actions'];
		$screen   = $this->screen();
		foreach ( Settings::POLICY_TOKENS as $token ) {
			$this->assertSame( $defaults[ $token ], $this->selected( $screen, "[verdict_actions][$token]" ) );
		}

		$screen = $this->screen( array( 'verdict_actions' => array( 'parked' => 'allow' ) ) );
		$this->assertSame( 'allow', $this->selected( $screen, '[verdict_actions][parked]' ) );
	}

	public function testFreeMailIsAllowedOnEveryDetectedFormUntilTheOwnerChangesIt(): void {
		$screen = $this->screen();
		$this->assertSame( 'allow', $this->selected( $screen, '[free_email_actions][comments]' ) );
		$this->assertSame( 'allow', $this->selected( $screen, '[free_email_actions][registration]' ) );

		$screen = $this->screen( array( 'free_email_actions' => array( 'registration' => 'block' ) ) );
		$this->assertSame( 'allow', $this->selected( $screen, '[free_email_actions][comments]' ) );
		$this->assertSame( 'block', $this->selected( $screen, '[free_email_actions][registration]' ) );
	}

	public function testASaveKeepsTheFreeMailActionOfAFormThatIsNotDetected(): void {
		// No test of this suite defines Fluent Forms.
		$screen = $this->screen( array( 'free_email_actions' => array( 'fluent_forms' => 'flag' ) ) );
		$name   = Settings::OPTION . '[free_email_actions][fluent_forms]';

		$this->assertSame( 0, $screen->query( "//select[@name='$name']" )->length );
		$hidden = $screen->query( "//input[@type='hidden'][@name='$name']" );
		$this->assertSame( 1, $hidden->length );
		$this->assertSame( 'flag', $hidden->item( 0 )->getAttribute( 'value' ) );
	}
}
