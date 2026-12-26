<?php
/**
 * Admin notice for a key the API refuses for lack of credits.
 *
 * @package HostSherlock\EmailGuardWp
 */

namespace HostSherlock\EmailGuardWp\Admin;

use HostSherlock\EmailGuardWp\KeyStatus;
use HostSherlock\EmailGuardWp\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shown to administrators on the dashboard and on the plugin's settings
 * screen while KeyStatus holds a payment refusal, nowhere else in wp-admin.
 */
class KeyNotice {

	const BILLING_URL = 'https://www.hostsherlock.com/admin/my/billing/';

	/** @var Settings */
	private $settings;

	/** @var KeyStatus */
	private $status;

	/**
	 * @param Settings  $settings Plugin settings.
	 * @param KeyStatus $status   Stored key status.
	 */
	public function __construct( Settings $settings, KeyStatus $status ) {
		$this->settings = $settings;
		$this->status   = $status;
	}

	/**
	 * Attach the hook.
	 */
	public function register() {
		add_action( 'admin_notices', array( $this, 'render' ) );
	}

	/**
	 * Print the notice when there is something to say on this screen.
	 */
	public function render() {
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->id, array( 'dashboard', 'settings_page_' . SettingsPage::PAGE_SLUG ), true ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$refusal = $this->status->refusal();
		if ( null === $refusal ) {
			return;
		}

		$fail_open = (bool) $this->settings->get( 'fail_open' );
		?>
		<div class="notice <?php echo $fail_open ? 'notice-warning' : 'notice-error'; ?>">
			<p>
				<strong><?php esc_html_e( 'Email Guard: live checks have stopped.', 'hostsherlock-email-guard' ); ?></strong>
				<?php
				echo esc_html( $this->reason( $refusal['code'] ) );
				$client_id = $this->settings->client_id();
				if ( null !== $client_id ) {
					echo ' ';
					/* translators: %s: client ID. */
					echo esc_html( sprintf( __( 'The account meant is the client with ID %s, which this site works in.', 'hostsherlock-email-guard' ), $client_id ) );
				}
				?>
			</p>
			<p>
				<?php
				echo esc_html(
					$fail_open
						? __( 'Only the local checks run now. An address they do not catch goes through unverified.', 'hostsherlock-email-guard' )
						: __( 'Every address that passes the local checks is rejected now, because "Let submissions through" is off under Policy.', 'hostsherlock-email-guard' )
				);
				echo ' ';
				echo esc_html(
					sprintf(
						/* translators: %s: date and time. */
						__( 'First refused: %s. This notice goes away after the next live check that works, or after a connection test that finds credits.', 'hostsherlock-email-guard' ),
						wp_date( 'Y-m-d H:i', (int) $refusal['time'] )
					)
				);
				?>
			</p>
			<p><a href="<?php echo esc_url( self::BILLING_URL ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Top up credits or change your plan at HostSherlock', 'hostsherlock-email-guard' ); ?></a></p>
		</div>
		<?php
	}

	/**
	 * @param string $code Error code of the 402 answer.
	 * @return string
	 */
	private function reason( $code ) {
		switch ( $code ) {
			case 'verify_allowance_exhausted':
				return __( 'The free monthly verify allowance of your HostSherlock account is used up and not enough credits are left.', 'hostsherlock-email-guard' );
			case 'insufficient_credits':
				return __( 'Your HostSherlock account does not have enough credits for a check.', 'hostsherlock-email-guard' );
			default:
				return __( 'The HostSherlock API asks for payment before it checks more addresses (HTTP 402).', 'hostsherlock-email-guard' );
		}
	}
}
