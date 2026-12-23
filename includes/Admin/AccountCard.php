<?php
/**
 * Credit balance and plan on the settings screen.
 *
 * @package HostSherlock\EmailGuardWp
 */

namespace HostSherlock\EmailGuardWp\Admin;

use HostSherlock\EmailGuardWp\KeyStatus;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shows what the last connection test read. Rendering never calls the API;
 * assets/admin.js fills the same fields right after a test.
 */
class AccountCard {

	/** @var KeyStatus */
	private $status;

	/**
	 * @param KeyStatus $status Stored key status.
	 */
	public function __construct( KeyStatus $status ) {
		$this->status = $status;
	}

	/**
	 * Print the card, hidden while there is no snapshot for the saved key.
	 */
	public function render() {
		$account = $this->status->account();
		$fields  = null !== $account ? self::fields( $account ) : array();
		$labels  = array(
			'plan'    => __( 'Plan', 'hostsherlock-email-guard' ),
			'balance' => __( 'Credits', 'hostsherlock-email-guard' ),
			'checked' => __( 'As of', 'hostsherlock-email-guard' ),
		);
		?>
		<div class="card" id="hostsherlock-email-guard-account" <?php echo null === $account ? 'hidden' : ''; ?>>
			<h3 style="margin-top:0;"><?php esc_html_e( 'Your HostSherlock account', 'hostsherlock-email-guard' ); ?></h3>
			<?php foreach ( $labels as $field => $label ) : ?>
				<p>
					<?php echo esc_html( $label ); ?>:
					<strong data-field="<?php echo esc_attr( $field ); ?>"><?php echo esc_html( isset( $fields[ $field ] ) ? $fields[ $field ] : '' ); ?></strong>
				</p>
			<?php endforeach; ?>
			<p class="description"><?php esc_html_e( 'Checks with a Guard key count against your monthly Guard quota, which is not shown here.', 'hostsherlock-email-guard' ); ?></p>
		</div>
		<?php
	}

	/**
	 * The display values, shared by the page and the connection test's answer.
	 *
	 * @param array $account Snapshot from KeyStatus.
	 * @return array<string, string>
	 */
	public static function fields( array $account ) {
		return array(
			'plan'    => '' !== $account['plan'] ? $account['plan'] : '-',
			'balance' => number_format_i18n( $account['total'] ),
			'checked' => wp_date( 'Y-m-d H:i', $account['time'] ),
		);
	}
}
