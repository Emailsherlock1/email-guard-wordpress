<?php
/**
 * Packaging: the WordPress.org zip holds the plugin and nothing else.
 *
 * Plugin Check rejects hidden and VCS files, and tests/Support/wp-stubs.php
 * declares unprefixed global WordPress functions; neither may reach the zip.
 */

namespace HostSherlock\EmailGuardWp\Tests;

use PHPUnit\Framework\TestCase;
use ZipArchive;

require_once dirname( __DIR__ ) . '/bin/build-zip.php';

final class PackagingTest extends TestCase {

	/**
	 * Everything the zip may hold at its top level, under the plugin folder.
	 */
	private const TOP_LEVEL = array(
		'LICENSE',
		'assets',
		'data',
		'hostsherlock-email-guard.php',
		'includes',
		'readme.txt',
		'uninstall.php',
	);

	/** @var string */
	private $output;

	protected function setUp(): void {
		$this->output = sys_get_temp_dir() . '/hostsherlock-email-guard-' . getmypid() . '.zip';
	}

	protected function tearDown(): void {
		if ( is_file( $this->output ) ) {
			unlink( $this->output );
		}
	}

	public function testZipHoldsOnlyThePluginPaths(): void {
		hostsherlock_email_guard_build_zip( dirname( __DIR__ ), $this->output );

		$top = array();
		foreach ( $this->entries() as $entry ) {
			$this->assertStringStartsWith( 'hostsherlock-email-guard/', $entry );
			$top[ explode( '/', $entry )[1] ] = true;
		}
		$top = array_keys( $top );
		sort( $top );

		$this->assertSame( self::TOP_LEVEL, $top );
	}

	public function testZipCarriesEveryPluginClassAndTheSnapshot(): void {
		hostsherlock_email_guard_build_zip( dirname( __DIR__ ), $this->output );
		$entries = $this->entries();

		$this->assertContains( 'hostsherlock-email-guard/includes/GuardService.php', $entries );
		$this->assertContains( 'hostsherlock-email-guard/data/disposable-snapshot.json', $entries );
		$this->assertContains( 'hostsherlock-email-guard/data/LICENSE', $entries );
		$this->assertContains( 'hostsherlock-email-guard/assets/admin.js', $entries );
		$this->assertContains( 'hostsherlock-email-guard/assets/admin.css', $entries );
	}

	public function testUnanchoredPatternMatchesAnySegment(): void {
		$this->assertTrue( hostsherlock_email_guard_distignored( 'includes/.DS_Store', array( '.DS_Store' ) ) );
		$this->assertTrue( hostsherlock_email_guard_distignored( 'tests/Support/wp-stubs.php', array( '/tests' ) ) );
		$this->assertFalse( hostsherlock_email_guard_distignored( 'includes/tests.php', array( '/tests' ) ) );
	}

	/**
	 * @return string[]
	 */
	private function entries(): array {
		$zip = new ZipArchive();
		$this->assertTrue( $zip->open( $this->output ) );
		$entries = array();
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$entries[] = $zip->getNameIndex( $i );
		}
		$zip->close();

		return $entries;
	}
}
