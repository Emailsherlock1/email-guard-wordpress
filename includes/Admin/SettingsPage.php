<?php
/**
 * Settings screen under Settings > Email Guard.
 *
 * @package HostSherlock\EmailGuardWp
 */

namespace HostSherlock\EmailGuardWp\Admin;

use HostSherlock\EmailGuardWp\DecisionLog;
use HostSherlock\EmailGuardWp\KeyStatus;
use HostSherlock\EmailGuardWp\Plugin;
use HostSherlock\EmailGuardWp\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One page, two tabs. Settings has four sections: connection, protected
 * forms, policy, decision log. "Your domain" is DomainTab. Saving goes through options.php (nonce and capability handled by
 * core); the log-clear action goes through admin-post with its own nonce.
 */
class SettingsPage {

	const PAGE_SLUG    = 'hostsherlock-email-guard';
	const OPTION_GROUP = 'hostsherlock_email_guard';
	const CLEAR_ACTION = 'hostsherlock_email_guard_clear_log';

	/** @var Plugin */
	private $plugin;

	/** @var string Hook suffix of the page, set on admin_menu. */
	private $hook_suffix = '';

	/**
	 * @param Plugin $plugin The plugin instance.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Attach all admin hooks.
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_init', array( $this, 'register_setting' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'admin_post_' . self::CLEAR_ACTION, array( $this, 'handle_clear_log' ) );
	}

	/**
	 * Add the options page.
	 */
	public function add_menu() {
		$this->hook_suffix = add_options_page(
			__( 'Email Guard', 'hostsherlock-email-guard' ),
			__( 'Email Guard', 'hostsherlock-email-guard' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Register the single settings option with its sanitize callback.
	 */
	public function register_setting() {
		register_setting(
			self::OPTION_GROUP,
			Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this->plugin->settings(), 'sanitize' ),
				'default'           => Settings::defaults(),
			)
		);
	}

	/**
	 * Load the small helper script on our page only.
	 *
	 * @param string $hook_suffix Current admin page.
	 */
	public function enqueue( $hook_suffix ) {
		if ( $hook_suffix !== $this->hook_suffix ) {
			return;
		}

		wp_enqueue_style(
			'hostsherlock-email-guard-admin',
			plugins_url( 'assets/admin.css', HOSTSHERLOCK_EMAIL_GUARD_FILE ),
			array(),
			HOSTSHERLOCK_EMAIL_GUARD_VERSION
		);
		wp_enqueue_script(
			'hostsherlock-email-guard-admin',
			plugins_url( 'assets/admin.js', HOSTSHERLOCK_EMAIL_GUARD_FILE ),
			array(),
			HOSTSHERLOCK_EMAIL_GUARD_VERSION,
			true
		);
		wp_localize_script(
			'hostsherlock-email-guard-admin',
			'hostsherlockEmailGuard',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'action'  => ConnectionTest::ACTION,
				'nonce'   => wp_create_nonce( ConnectionTest::ACTION ),
				'testing' => __( 'Testing the connection ...', 'hostsherlock-email-guard' ),
				'failed'  => __( 'The request failed. Check the browser console.', 'hostsherlock-email-guard' ),
				'copied'  => __( 'Copied', 'hostsherlock-email-guard' ),
				'copyKey' => __( 'Selected, press Ctrl+C', 'hostsherlock-email-guard' ),
			)
		);
	}

	/**
	 * Clear the decision log (admin-post).
	 */
	public function handle_clear_log() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'hostsherlock-email-guard' ) );
		}
		check_admin_referer( self::CLEAR_ACTION );

		$log = new DecisionLog( $this->plugin->settings() );
		$log->clear();

		$query = array(
			'page'        => self::PAGE_SLUG,
			'log-cleared' => '1',
		);
		wp_safe_redirect( add_query_arg( $query, admin_url( 'options-general.php' ) ) );
		exit;
	}

	/**
	 * Render the page.
	 */
	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$settings   = $this->plugin->settings()->all();
		$domain_tab = isset( $_GET['tab'] ) && DomainTab::TAB === $_GET['tab']; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- picks the tab to display.
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Email Guard', 'hostsherlock-email-guard' ); ?></h1>
			<nav class="nav-tab-wrapper">
				<a class="nav-tab <?php echo $domain_tab ? '' : 'nav-tab-active'; ?>" href="<?php echo esc_url( add_query_arg( 'page', self::PAGE_SLUG, admin_url( 'options-general.php' ) ) ); ?>"><?php esc_html_e( 'Settings', 'hostsherlock-email-guard' ); ?></a>
				<a class="nav-tab <?php echo $domain_tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( DomainTab::url() ); ?>"><?php esc_html_e( 'Your domain', 'hostsherlock-email-guard' ); ?></a>
			</nav>
			<?php
			if ( $domain_tab ) {
				$tab = new DomainTab( $this->plugin->settings() );
				$tab->render();
				echo '</div>';

				return;
			}
			?>
			<p>
				<?php esc_html_e( 'Checks the email address on your forms before a submission goes through. Syntax, reserved domains, and a bundled list of disposable providers are checked locally on your server. A HostSherlock API key adds live mailbox verification and a fresh disposable list.', 'hostsherlock-email-guard' ); ?>
			</p>

			<?php if ( isset( $_GET['log-cleared'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only notice. ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Decision log cleared.', 'hostsherlock-email-guard' ); ?></p></div>
			<?php endif; ?>

			<form method="post" action="options.php">
				<?php settings_fields( self::OPTION_GROUP ); ?>

				<h2><?php esc_html_e( 'Connection', 'hostsherlock-email-guard' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="hostsherlock-email-guard-api-key"><?php esc_html_e( 'API key', 'hostsherlock-email-guard' ); ?></label></th>
						<td>
							<input type="password" id="hostsherlock-email-guard-api-key" class="regular-text" autocomplete="off"
								name="<?php echo esc_attr( Settings::OPTION ); ?>[api_key]"
								value="<?php echo esc_attr( $settings['api_key'] ); ?>">
							<p class="description">
								<?php esc_html_e( 'Optional. Without a key the guard runs local checks only. With a key, each address that passes the local checks is sent to the HostSherlock API to be verified. Create a Guard key on the Email Guard setup page of your HostSherlock dashboard: its checks store no address in plain text. Tick "Allow domain monitoring" there if you want to use the Your domain tab. An ordinary API key keeps the address in your lookup history.', 'hostsherlock-email-guard' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="hostsherlock-email-guard-site-key"><?php esc_html_e( 'Site key', 'hostsherlock-email-guard' ); ?></label></th>
						<td>
							<input type="text" id="hostsherlock-email-guard-site-key" class="regular-text" autocomplete="off"
								name="<?php echo esc_attr( Settings::OPTION ); ?>[site_key]"
								value="<?php echo esc_attr( $settings['site_key'] ); ?>">
							<p class="description">
								<?php esc_html_e( 'Optional. Create a Guard property for this site in your HostSherlock dashboard and paste its site key here, so the dashboard attributes decisions to this site. Only sent with decision events.', 'hostsherlock-email-guard' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="hostsherlock-email-guard-client-id"><?php esc_html_e( 'Client ID', 'hostsherlock-email-guard' ); ?></label></th>
						<td>
							<input type="text" id="hostsherlock-email-guard-client-id" class="regular-text" inputmode="numeric" autocomplete="off"
								name="<?php echo esc_attr( Settings::OPTION ); ?>[client_id]"
								value="<?php echo esc_attr( $settings['client_id'] ); ?>">
							<p class="description">
								<?php esc_html_e( 'Only for agencies that run several client sites with one key. Enter the ID of the client this site belongs to, from the customer list in your HostSherlock dashboard: checks, events and domain monitoring are then booked on that client. Needs a key of your agency (provider) account. Leave it empty on your own site.', 'hostsherlock-email-guard' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Decision events', 'hostsherlock-email-guard' ); ?></th>
						<td>
							<label>
								<input type="checkbox" value="1" name="<?php echo esc_attr( Settings::OPTION ); ?>[send_events]" <?php checked( ! empty( $settings['send_events'] ) ); ?>>
								<?php esc_html_e( 'Send decision events to my HostSherlock dashboard', 'hostsherlock-email-guard' ); ?>
							</label>
							<p class="description">
								<?php esc_html_e( 'Off by default, and needs an API key. Each event carries the domain of the checked address, the verdict, the action and its reasons, whether the check was degraded and where it ran, the plugin and spec version, and your site key if you set one. Never the address. Live verification works without it.', 'hostsherlock-email-guard' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Connection test', 'hostsherlock-email-guard' ); ?></th>
						<td>
							<button type="button" class="button" id="hostsherlock-email-guard-test-button"><?php esc_html_e( 'Test connection', 'hostsherlock-email-guard' ); ?></button>
							<span id="hostsherlock-email-guard-test-result" role="status"></span>
							<p class="description">
								<?php esc_html_e( 'Asks the HostSherlock API whether the key above works. Sends no email address. It reads your credit balance and plan; once decision events are on and saved, it also sends one test event.', 'hostsherlock-email-guard' ); ?>
							</p>
							<?php
							$account_card = new AccountCard( new KeyStatus( $this->plugin->settings() ) );
							$account_card->render();
							?>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Protected forms', 'hostsherlock-email-guard' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Check submissions on', 'hostsherlock-email-guard' ); ?></th>
						<td>
							<fieldset>
							<?php foreach ( $this->plugin->adapters() as $adapter ) : ?>
								<?php
								$form_id   = $adapter->id();
								$available = $adapter->is_available();
								$enabled   = ! empty( $settings['forms'][ $form_id ] );
								$field     = Settings::OPTION . '[forms][' . $form_id . ']';
								?>
								<label style="display:block;margin-bottom:4px;">
									<?php if ( ! $available ) : ?>
										<input type="hidden" name="<?php echo esc_attr( $field ); ?>" value="<?php echo $enabled ? '1' : ''; ?>">
									<?php endif; ?>
									<input type="checkbox" value="1"
										<?php echo $available ? 'name="' . esc_attr( $field ) . '"' : 'disabled'; ?>
										<?php checked( $enabled ); ?>>
									<?php echo esc_html( $adapter->label() ); ?>
									<?php if ( ! $available ) : ?>
										<em><?php esc_html_e( '(plugin not detected)', 'hostsherlock-email-guard' ); ?></em>
									<?php endif; ?>
								</label>
							<?php endforeach; ?>
							</fieldset>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Policy', 'hostsherlock-email-guard' ); ?></h2>
				<p><?php esc_html_e( 'Block rejects the submission with a message at the field. Flag lets it through but marks it: comments go to moderation, everything else is recorded in the decision log. Allow does nothing.', 'hostsherlock-email-guard' ); ?></p>
				<table class="form-table" role="presentation">
					<?php foreach ( $this->policy_rows() as $token => $row ) : ?>
						<tr>
							<th scope="row"><label for="hostsherlock-email-guard-action-<?php echo esc_attr( $token ); ?>"><?php echo esc_html( $row['label'] ); ?></label></th>
							<td>
								<?php $this->render_action_select( 'hostsherlock-email-guard-action-' . $token, '[verdict_actions][' . $token . ']', $settings['verdict_actions'][ $token ] ); ?>
								<p class="description"><?php echo esc_html( $row['description'] ); ?></p>
							</td>
						</tr>
					<?php endforeach; ?>
					<?php $this->render_free_email_row(); ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'If the API is unreachable', 'hostsherlock-email-guard' ); ?></th>
						<td>
							<label>
								<input type="checkbox" value="1" name="<?php echo esc_attr( Settings::OPTION ); ?>[fail_open]" <?php checked( ! empty( $settings['fail_open'] ) ); ?>>
								<?php esc_html_e( 'Let submissions through (recommended)', 'hostsherlock-email-guard' ); ?>
							</label>
							<p class="description"><?php esc_html_e( 'Local checks keep working either way. Unchecking this rejects every submission the API cannot answer, which blocks real visitors during an outage.', 'hostsherlock-email-guard' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="hostsherlock-email-guard-blocked-message"><?php esc_html_e( 'Message on a blocked address', 'hostsherlock-email-guard' ); ?></label></th>
						<td>
							<input type="text" id="hostsherlock-email-guard-blocked-message" class="large-text"
								name="<?php echo esc_attr( Settings::OPTION ); ?>[blocked_message]"
								value="<?php echo esc_attr( $settings['blocked_message'] ); ?>"
								placeholder="<?php echo esc_attr( $this->plugin->settings()->blocked_message() ); ?>">
							<p class="description"><?php esc_html_e( 'Leave empty for the default message.', 'hostsherlock-email-guard' ); ?></p>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Decision log', 'hostsherlock-email-guard' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Local log', 'hostsherlock-email-guard' ); ?></th>
						<td>
							<label>
								<input type="checkbox" value="1" name="<?php echo esc_attr( Settings::OPTION ); ?>[log_enabled]" <?php checked( ! empty( $settings['log_enabled'] ) ); ?>>
								<?php esc_html_e( 'Keep a local log of the last decisions', 'hostsherlock-email-guard' ); ?>
							</label>
							<p class="description"><?php esc_html_e( 'Stores the domain of each checked address, never the address itself.', 'hostsherlock-email-guard' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="hostsherlock-email-guard-log-size"><?php esc_html_e( 'Entries to keep', 'hostsherlock-email-guard' ); ?></label></th>
						<td>
							<input type="number" id="hostsherlock-email-guard-log-size" min="1" max="200" class="small-text"
								name="<?php echo esc_attr( Settings::OPTION ); ?>[log_size]"
								value="<?php echo esc_attr( (string) (int) $settings['log_size'] ); ?>">
						</td>
					</tr>
				</table>

				<?php submit_button(); ?>
			</form>

			<?php $this->render_log_table(); ?>
		</div>
		<?php
	}

	/**
	 * The free mail row: one action per detected form. A form whose plugin is
	 * not detected keeps its stored action in a hidden field.
	 */
	private function render_free_email_row() {
		$settings = $this->plugin->settings();
		$detected = array();
		$hidden   = array();
		foreach ( $this->plugin->adapters() as $adapter ) {
			if ( $adapter->is_available() ) {
				$detected[] = $adapter;
			} else {
				$hidden[] = $adapter;
			}
		}
		?>
		<tr>
			<th scope="row"><?php esc_html_e( 'Free email addresses', 'hostsherlock-email-guard' ); ?></th>
			<td>
				<?php foreach ( $hidden as $adapter ) : ?>
					<input type="hidden" name="<?php echo esc_attr( Settings::OPTION . '[free_email_actions][' . $adapter->id() . ']' ); ?>" value="<?php echo esc_attr( $settings->free_email_action( $adapter->id() ) ); ?>">
				<?php endforeach; ?>
				<table role="presentation">
					<?php foreach ( $detected as $adapter ) : ?>
						<?php $field_id = 'hostsherlock-email-guard-free-email-' . $adapter->id(); ?>
						<tr>
							<td style="padding:4px 24px 4px 0;"><label for="<?php echo esc_attr( $field_id ); ?>"><?php echo esc_html( $adapter->label() ); ?></label></td>
							<td style="padding:4px 0;"><?php $this->render_action_select( $field_id, '[free_email_actions][' . $adapter->id() . ']', $settings->free_email_action( $adapter->id() ) ); ?></td>
						</tr>
					<?php endforeach; ?>
				</table>
				<p class="description"><?php esc_html_e( 'Addresses at providers like Gmail or web.de. Most private people use one, so block or flag them only on a form that expects business addresses. Needs an API key.', 'hostsherlock-email-guard' ); ?></p>
			</td>
		</tr>
		<?php
	}

	/**
	 * One Block / Flag / Allow select.
	 *
	 * @param string $id       Element id, the target of its label.
	 * @param string $field    Field path below the settings option, in brackets.
	 * @param string $selected Stored action.
	 */
	private function render_action_select( $id, $field, $selected ) {
		?>
		<select id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( Settings::OPTION . $field ); ?>">
			<?php foreach ( $this->action_choices() as $value => $label ) : ?>
				<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $selected, $value ); ?>><?php echo esc_html( $label ); ?></option>
			<?php endforeach; ?>
		</select>
		<?php
	}

	/**
	 * Recent decisions plus the clear button (its own form, admin-post).
	 */
	private function render_log_table() {
		$log     = new DecisionLog( $this->plugin->settings() );
		$entries = $log->entries();
		?>
		<h2><?php esc_html_e( 'Recent decisions', 'hostsherlock-email-guard' ); ?></h2>
		<?php if ( array() === $entries ) : ?>
			<p><?php esc_html_e( 'No decisions recorded yet.', 'hostsherlock-email-guard' ); ?></p>
			<?php return; ?>
		<?php endif; ?>
		<table class="widefat striped" style="max-width:900px;">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Time', 'hostsherlock-email-guard' ); ?></th>
					<th><?php esc_html_e( 'Form', 'hostsherlock-email-guard' ); ?></th>
					<th><?php esc_html_e( 'Domain', 'hostsherlock-email-guard' ); ?></th>
					<th><?php esc_html_e( 'Verdict', 'hostsherlock-email-guard' ); ?></th>
					<th><?php esc_html_e( 'Action', 'hostsherlock-email-guard' ); ?></th>
					<th><?php esc_html_e( 'Reasons', 'hostsherlock-email-guard' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $entries as $entry ) : ?>
					<tr>
						<td><?php echo esc_html( wp_date( 'Y-m-d H:i', isset( $entry['time'] ) ? (int) $entry['time'] : 0 ) ); ?></td>
						<td><?php echo esc_html( isset( $entry['form'] ) ? $entry['form'] : '' ); ?></td>
						<td><?php echo esc_html( isset( $entry['domain'] ) && null !== $entry['domain'] ? $entry['domain'] : '-' ); ?></td>
						<td><?php echo esc_html( isset( $entry['verdict'] ) ? $entry['verdict'] : '' ); ?></td>
						<td><?php echo esc_html( isset( $entry['action'] ) ? $entry['action'] : '' ); ?></td>
						<td><?php echo esc_html( implode( ', ', isset( $entry['reasons'] ) && is_array( $entry['reasons'] ) ? $entry['reasons'] : array() ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:8px;">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::CLEAR_ACTION ); ?>">
			<?php wp_nonce_field( self::CLEAR_ACTION ); ?>
			<?php submit_button( __( 'Clear log', 'hostsherlock-email-guard' ), 'secondary', 'submit', false ); ?>
		</form>
		<?php
	}

	/**
	 * @return array<string, array{label: string, description: string}>
	 */
	private function policy_rows() {
		return array(
			'invalid'        => array(
				'label'       => __( 'Invalid addresses', 'hostsherlock-email-guard' ),
				'description' => __( 'Bad syntax, reserved domains, or a mailbox the API proved undeliverable.', 'hostsherlock-email-guard' ),
			),
			'disposable'     => array(
				'label'       => __( 'Disposable addresses', 'hostsherlock-email-guard' ),
				'description' => __( 'Throwaway providers like Mailinator. Checked against a bundled list; a key adds the live list.', 'hostsherlock-email-guard' ),
			),
			'role'           => array(
				'label'       => __( 'Role addresses', 'hostsherlock-email-guard' ),
				'description' => __( 'Shared inboxes like info@ or support@. Often legitimate. Needs an API key.', 'hostsherlock-email-guard' ),
			),
			'catch_all'      => array(
				'label'       => __( 'Catch-all domains', 'hostsherlock-email-guard' ),
				'description' => __( 'The mail server accepts everything, so the mailbox cannot be proven. Needs an API key.', 'hostsherlock-email-guard' ),
			),
			'unknown'        => array(
				'label'       => __( 'Unverifiable addresses', 'hostsherlock-email-guard' ),
				'description' => __( 'The check could not settle on an answer, for example greylisting. Blocking these also blocks every address when no API key is set.', 'hostsherlock-email-guard' ),
			),
			'relay'          => array(
				'label'       => __( 'Relay and forwarding services', 'hostsherlock-email-guard' ),
				'description' => __( 'Masked addresses from services like Apple Hide My Email or SimpleLogin. They reach a real person. Needs an API key.', 'hostsherlock-email-guard' ),
			),
			'spam_trap'      => array(
				'label'       => __( 'Spam traps', 'hostsherlock-email-guard' ),
				'description' => __( 'The mail server is a known or suspected spam trap. Mail sent there hurts your sender reputation. Part of the detection is a heuristic that can misjudge a real mailbox, so flag is the safer choice. Needs an API key.', 'hostsherlock-email-guard' ),
			),
			'blocked_domain' => array(
				'label'       => __( 'Blocklisted domains', 'hostsherlock-email-guard' ),
				'description' => __( 'The domain is on the HostSherlock blocklist of malicious or impersonation domains. Needs an API key.', 'hostsherlock-email-guard' ),
			),
			'parked'         => array(
				'label'       => __( 'Parked domains', 'hostsherlock-email-guard' ),
				'description' => __( 'The domain is parked or for sale and rarely runs a real mailbox. Needs an API key.', 'hostsherlock-email-guard' ),
			),
		);
	}

	/**
	 * @return array<string, string>
	 */
	private function action_choices() {
		return array(
			Settings::ACTION_BLOCK => __( 'Block', 'hostsherlock-email-guard' ),
			Settings::ACTION_FLAG  => __( 'Flag', 'hostsherlock-email-guard' ),
			Settings::ACTION_ALLOW => __( 'Allow', 'hostsherlock-email-guard' ),
		);
	}
}
