<?php
/**
 * Uninstall: options and transients are removed on every site of a network, past the
 * 100-site default page of get_sites().
 *
 * The multisite stubs live here, not in wp-stubs.php: only this test needs
 * them. get_sites() honours `number` the way WP_Site_Query does (default 100,
 * 0 = no limit), which is the behaviour the test is about.
 */

namespace {

	$GLOBALS['uninstall_test_multisite'] = false;
	$GLOBALS['uninstall_test_site_ids']  = array();
	$GLOBALS['uninstall_test_switched']  = array();

	function is_multisite() {
		return $GLOBALS['uninstall_test_multisite'];
	}

	function get_sites( $args = array() ) {
		$ids    = $GLOBALS['uninstall_test_site_ids'];
		$number = array_key_exists( 'number', $args ) ? (int) $args['number'] : 100;

		return $number > 0 ? array_slice( $ids, 0, $number ) : $ids;
	}

	function switch_to_blog( $site_id ) {
		$GLOBALS['uninstall_test_switched'][] = $site_id;

		return true;
	}

	function restore_current_blog() {
		return true;
	}
}

namespace HostSherlock\EmailGuardWp\Tests {

	use HostSherlock\EmailGuardWp\DomainMonitor;
	use HostSherlock\EmailGuardWp\KeyStatus;
	use PHPUnit\Framework\TestCase;

	final class UninstallTest extends TestCase {

		protected function setUp(): void {
			wp_stubs_reset();
			$GLOBALS['uninstall_test_multisite'] = false;
			$GLOBALS['uninstall_test_site_ids']  = array();
			$GLOBALS['uninstall_test_switched']  = array();

			if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
				define( 'WP_UNINSTALL_PLUGIN', 'hostsherlock-email-guard/hostsherlock-email-guard.php' );
			}
		}

		public function testSingleSiteRemovesOptionsAndTransients(): void {
			update_option( 'hostsherlock_email_guard_settings', array( 'api_key' => 'k' ) );
			update_option( 'hostsherlock_email_guard_log', array( 'entry' ) );
			update_option( DomainMonitor::STATE_OPTION, array( 'domain' => 'd' ) );
			update_option( 'unrelated_option', 'stays' );
			set_transient( KeyStatus::REFUSAL_TRANSIENT, array( 'code' => 'c' ) );
			set_transient( KeyStatus::ACCOUNT_TRANSIENT, array( 'total' => 1 ) );
			set_transient( DomainMonitor::CHANGES_TRANSIENT, array( 'domain' => 'd' ) );
			set_transient( DomainMonitor::STEPS_TRANSIENT, array( 'domain' => 'd' ) );

			$this->runUninstall();

			$this->assertFalse( get_option( 'hostsherlock_email_guard_settings' ) );
			$this->assertFalse( get_option( 'hostsherlock_email_guard_log' ) );
			$this->assertFalse( get_option( DomainMonitor::STATE_OPTION ) );
			$this->assertSame( 'stays', get_option( 'unrelated_option' ) );
			$this->assertSame( array(), $GLOBALS['wp_stub_transients'] );
			$this->assertSame( array(), $GLOBALS['uninstall_test_switched'] );
		}

		public function testNetworkWithMoreThan100SitesVisitsEverySite(): void {
			$GLOBALS['uninstall_test_multisite'] = true;
			$GLOBALS['uninstall_test_site_ids']  = range( 1, 150 );

			$this->runUninstall();

			$this->assertSame( range( 1, 150 ), $GLOBALS['uninstall_test_switched'] );
		}

		private function runUninstall(): void {
			require dirname( __DIR__ ) . '/uninstall.php';
		}
	}
}
