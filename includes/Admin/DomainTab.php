<?php
/**
 * The "Your domain" tab of the settings screen.
 *
 * @package HostSherlock\EmailGuardWp
 */

namespace HostSherlock\EmailGuardWp\Admin;

use HostSherlock\EmailGuardWp\DomainMonitor;
use HostSherlock\EmailGuardWp\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * DMARC setup, next steps and recent changes for the site's own domain. The
 * two buttons go through admin-post with a nonce each. Opening the tab calls
 * the API only after "Start DMARC monitoring" was pressed, and then at most
 * once an hour per box.
 */
class DomainTab {

	const TAB          = 'domain';
	const START_ACTION = 'hostsherlock_email_guard_domain_start';
	const CHECK_ACTION = 'hostsherlock_email_guard_domain_check';

	/** @var Settings */
	private $settings;

	/** @var DomainMonitor */
	private $monitor;

	/**
	 * @param Settings $settings Plugin settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
		$this->monitor  = new DomainMonitor( $settings );
	}

	/**
	 * Attach the handlers of the two buttons.
	 */
	public function register() {
		add_action( 'admin_post_' . self::START_ACTION, array( $this, 'handle_start' ) );
		add_action( 'admin_post_' . self::CHECK_ACTION, array( $this, 'handle_check' ) );
	}

	/**
	 * @return string Address of the tab.
	 */
	public static function url() {
		return add_query_arg(
			array(
				'page' => SettingsPage::PAGE_SLUG,
				'tab'  => self::TAB,
			),
			admin_url( 'options-general.php' )
		);
	}

	/**
	 * "Start DMARC monitoring" (admin-post).
	 */
	public function handle_start() {
		$this->authorize( self::START_ACTION );
		$this->monitor->start();
		$this->return_to_tab();
	}

	/**
	 * "Check the record now" (admin-post).
	 */
	public function handle_check() {
		$this->authorize( self::CHECK_ACTION );
		$this->monitor->check();
		$this->return_to_tab();
	}

	/**
	 * Print the tab.
	 */
	public function render() {
		$domain = $this->monitor->domain();
		?>
		<div class="hostsherlock-email-guard-domain">
			<p class="hostsherlock-email-guard-domain-name"><?php echo esc_html( $domain ); ?></p>
			<?php if ( $domain === $this->monitor->site_host() ) : ?>
				<p class="description"><?php esc_html_e( 'Taken from your site address.', 'hostsherlock-email-guard' ); ?></p>
			<?php endif; ?>
			<?php
			if ( ! $this->monitor->is_public_domain() ) {
				$this->render_not_public( $domain );
			} elseif ( null === $this->settings->api_key() ) {
				$this->render_without_key( $domain );
			} else {
				$this->render_with_key( $domain );
			}
			?>
		</div>
		<?php
	}

	/**
	 * @param string $action Nonce action.
	 */
	private function authorize( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'hostsherlock-email-guard' ) );
		}
		check_admin_referer( $action );
	}

	/**
	 * Back to the tab, which shows what the call stored.
	 */
	private function return_to_tab() {
		wp_safe_redirect( self::url() );
		exit;
	}

	/**
	 * @param string $domain The site's domain.
	 */
	private function render_not_public( $domain ) {
		?>
		<div class="notice notice-warning inline"><p>
			<?php
			/* translators: %s: host name of the site, for example localhost. */
			echo esc_html( sprintf( __( 'This tab would work on %s, which is not a public domain. DMARC can only be set up for a domain on the internet.', 'hostsherlock-email-guard' ), $domain ) );
			?>
		</p></div>
		<?php
	}

	/**
	 * @param string $domain The site's domain.
	 */
	private function render_without_key( $domain ) {
		?>
		<div class="card">
			<h2 class="title"><?php esc_html_e( 'DMARC', 'hostsherlock-email-guard' ); ?></h2>
			<p>
				<?php
				/* translators: %s: domain name. */
				echo esc_html( sprintf( __( 'This tab needs a HostSherlock API key. With one you can start DMARC monitoring for %s, get the DNS record to publish, and see changes to the domain here.', 'hostsherlock-email-guard' ), $domain ) );
				?>
			</p>
			<p><?php esc_html_e( 'Create a Guard key with "Allow domain monitoring" ticked and enter it under Settings. Without a key this tab sends nothing.', 'hostsherlock-email-guard' ); ?></p>
			<div class="hostsherlock-email-guard-actions">
				<a class="button button-primary" href="<?php echo esc_url( add_query_arg( 'page', SettingsPage::PAGE_SLUG, admin_url( 'options-general.php' ) ) ); ?>"><?php esc_html_e( 'Enter a key', 'hostsherlock-email-guard' ); ?></a>
				<?php $this->link( __( 'Create a Guard key', 'hostsherlock-email-guard' ), ApiRefusal::DASHBOARD_URL . '/guard/properties' ); ?>
			</div>
		</div>
		<?php
	}

	/**
	 * @param string $domain The site's domain.
	 */
	private function render_with_key( $domain ) {
		// Read first: a domain the account stopped watching sends us back to the start.
		$changes = $this->monitor->changes();
		$steps   = null !== $changes ? $this->monitor->next_steps() : null;
		$state   = $this->monitor->state();
		$error   = null !== $state ? $state['error'] : null;

		if ( null === $state || null === $state['setup'] ) {
			$this->render_start( $domain, $error );

			return;
		}

		?>
		<div class="hostsherlock-email-guard-columns">
			<div>
				<div class="postbox">
					<h2 class="hndle"><?php esc_html_e( 'DMARC record', 'hostsherlock-email-guard' ); ?></h2>
					<div class="inside"><?php $this->render_record( $domain, $state ); ?></div>
				</div>
				<div class="postbox">
					<h2 class="hndle"><?php esc_html_e( 'Next steps', 'hostsherlock-email-guard' ); ?></h2>
					<div class="inside"><?php $this->render_steps( $domain, $steps ); ?></div>
				</div>
			</div>
			<div>
				<div class="postbox">
					<h2 class="hndle"><?php esc_html_e( 'Recent changes', 'hostsherlock-email-guard' ); ?></h2>
					<div class="inside"><?php $this->render_changes( $domain, $changes ); ?></div>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * @param string     $domain The site's domain.
	 * @param array|null $error  Refusal of the last attempt.
	 */
	private function render_start( $domain, $error ) {
		?>
		<div class="card">
			<h2 class="title"><?php esc_html_e( 'DMARC', 'hostsherlock-email-guard' ); ?></h2>
			<?php $this->render_refusal( $error, $domain ); ?>
			<p>
				<?php
				/* translators: %s: domain name. */
				echo esc_html( sprintf( __( 'A DMARC record asks receiving mail servers to report who sends mail as %s. HostSherlock looks up your record, tells you what to publish, and reads the reports for you.', 'hostsherlock-email-guard' ), $domain ) );
				?>
			</p>
			<div class="hostsherlock-email-guard-actions">
				<?php $this->button( self::START_ACTION, __( 'Start DMARC monitoring', 'hostsherlock-email-guard' ), true ); ?>
			</div>
			<p class="description"><?php esc_html_e( 'Sends the domain name to HostSherlock and adds it to the domains your account watches, until you remove it in your HostSherlock dashboard. Your DNS is not changed.', 'hostsherlock-email-guard' ); ?></p>
		</div>
		<?php
	}

	/**
	 * @param string $domain The site's domain.
	 * @param array  $state  Stored state with a setup answer.
	 */
	private function render_record( $domain, array $state ) {
		$setup = $state['setup'];
		$live  = 'found' === $setup['status'];

		$this->render_refusal( $state['error'], $domain );
		if ( $live ) {
			$this->badge( __( 'Record is live', 'hostsherlock-email-guard' ), true );
			/* translators: %s: domain name. */
			$text = sprintf( __( 'The DMARC record of %s carries your report address, so its reports reach your HostSherlock account.', 'hostsherlock-email-guard' ), $domain );
		} elseif ( 'not_found' === $setup['status'] ) {
			$this->badge( __( 'No DMARC record found', 'hostsherlock-email-guard' ), false );
			$text = '';
		} elseif ( 'wrong_record' === $setup['status'] ) {
			$this->badge( __( 'Your report address is missing', 'hostsherlock-email-guard' ), false );
			$text = '';
		} else {
			$this->badge( __( 'Record not looked up', 'hostsherlock-email-guard' ), false );
			$text = __( 'HostSherlock could not look up the record just now. The domain is watched. Check again in a few minutes.', 'hostsherlock-email-guard' );
		}
		if ( '' !== $text ) {
			echo '<p>' . esc_html( $text ) . '</p>';
		}
		if ( null !== $setup['record'] ) {
			$this->render_dns_entry( $domain, $setup['record'], $setup['provider'] );
		}
		?>
		<div class="hostsherlock-email-guard-actions">
			<?php
			$this->button( self::CHECK_ACTION, __( 'Check the record now', 'hostsherlock-email-guard' ), ! $live );
			if ( null !== $setup['record'] ) {
				?>
				<button type="button" class="button" data-hostsherlock-email-guard-copy="hostsherlock-email-guard-record-value"><?php esc_html_e( 'Copy value', 'hostsherlock-email-guard' ); ?></button>
				<?php
			}
			if ( $live ) {
				$this->link( __( 'Open the DMARC reports', 'hostsherlock-email-guard' ), ApiRefusal::DASHBOARD_URL . '/dmarc' );
			}
			?>
		</div>
		<p class="description">
			<?php
			/* translators: %s: date and time. */
			echo esc_html( sprintf( __( 'Last checked %s.', 'hostsherlock-email-guard' ), $this->date( $state['checked'] ) ) );
			?>
		</p>
		<?php
	}

	/**
	 * The one DNS change to make.
	 *
	 * @param string $domain   The site's domain.
	 * @param array  $record   Record from DomainMonitor.
	 * @param string $provider Name of the DNS provider, '' when unknown.
	 */
	private function render_dns_entry( $domain, array $record, $provider ) {
		if ( 'replace' === $record['action'] ) {
			$text  = __( 'Change your existing DMARC record to this value. Do not add a second one: with two DMARC records, neither counts.', 'hostsherlock-email-guard' );
			$label = __( 'New value', 'hostsherlock-email-guard' );
		} elseif ( 'add_address' === $record['action'] ) {
			$text  = __( 'Add this address to the rua tag of your existing DMARC record and leave the rest as it is.', 'hostsherlock-email-guard' );
			$label = __( 'Address', 'hostsherlock-email-guard' );
		} else {
			$text  = __( 'Add this record where you manage your DNS.', 'hostsherlock-email-guard' );
			$label = __( 'Value', 'hostsherlock-email-guard' );
		}
		if ( '' !== $provider ) {
			/* translators: 1: domain name, 2: name of a DNS provider. */
			$text .= ' ' . sprintf( __( 'For %1$s that is at %2$s.', 'hostsherlock-email-guard' ), $domain, $provider );
		}
		?>
		<p><?php echo esc_html( $text ); ?></p>
		<table class="hostsherlock-email-guard-record">
			<tr><th scope="row"><?php esc_html_e( 'Type', 'hostsherlock-email-guard' ); ?></th><td><code><?php echo esc_html( $record['type'] ); ?></code></td></tr>
			<tr><th scope="row"><?php esc_html_e( 'Name', 'hostsherlock-email-guard' ); ?></th><td><code><?php echo esc_html( $record['host'] ); ?></code></td></tr>
			<?php if ( '' !== $record['current'] ) : ?>
				<tr><th scope="row"><?php esc_html_e( 'Today', 'hostsherlock-email-guard' ); ?></th><td><code><?php echo esc_html( $record['current'] ); ?></code></td></tr>
			<?php endif; ?>
			<tr><th scope="row"><?php echo esc_html( $label ); ?></th><td><code id="hostsherlock-email-guard-record-value"><?php echo esc_html( $record['value'] ); ?></code></td></tr>
		</table>
		<?php if ( array() !== $record['authorization_names'] ) : ?>
			<p>
				<?php
				/* translators: %s: comma-separated DNS names. */
				echo esc_html( sprintf( __( 'The record also names other report addresses. Whoever runs them has to authorize this domain at these DNS names, or their reports stop: %s', 'hostsherlock-email-guard' ), implode( ', ', $record['authorization_names'] ) ) );
				?>
			</p>
		<?php endif; ?>
		<?php
	}

	/**
	 * @param string     $domain The site's domain.
	 * @param array|null $steps  Next steps, null while the record is not confirmed.
	 */
	private function render_steps( $domain, $steps ) {
		if ( null === $steps ) {
			echo '<p>' . esc_html__( 'Next steps appear once your report address is in the DMARC record.', 'hostsherlock-email-guard' ) . '</p>';

			return;
		}
		if ( null !== $steps['error'] ) {
			$this->render_refusal( $steps['error'], $domain );

			return;
		}

		if ( null !== $steps['step'] ) {
			?>
			<p>
				<strong>
					<?php
					/* translators: 1: number of the step, 2: number of steps, 3: name of the step. */
					echo esc_html( sprintf( __( 'Step %1$d of %2$d: %3$s', 'hostsherlock-email-guard' ), $steps['step']['number'], $steps['total'], $steps['step']['label'] ) );
					?>
				</strong><br>
				<?php echo esc_html( $steps['step']['description'] ); ?>
			</p>
			<?php
		} elseif ( $steps['total'] > 0 ) {
			/* translators: %d: number of steps. */
			echo '<p>' . esc_html( sprintf( __( 'All %d DMARC steps are done.', 'hostsherlock-email-guard' ), $steps['total'] ) ) . '</p>';
		}

		if ( array() !== $steps['sources'] ) {
			echo '<ul class="hostsherlock-email-guard-list">';
			foreach ( $steps['sources'] as $source ) {
				?>
				<li>
					<strong><?php echo esc_html( $source['name'] ); ?></strong>
					<span class="description">
						<?php
						/* translators: 1: number of messages, 2: number of messages that passed DMARC. */
						echo esc_html( sprintf( __( 'Messages: %1$s, passed DMARC: %2$s', 'hostsherlock-email-guard' ), number_format_i18n( $source['messages'] ), number_format_i18n( $source['aligned'] ) ) );
						?>
					</span>
					<p><?php echo esc_html( $source['fix'] ); ?></p>
				</li>
				<?php
			}
			echo '</ul>';
		}
		if ( $steps['more_sources'] > 0 ) {
			/* translators: %d: number of mail sources. */
			echo '<p>' . esc_html( sprintf( __( 'More sources to fix in your dashboard: %d', 'hostsherlock-email-guard' ), $steps['more_sources'] ) ) . '</p>';
		}

		if ( array() !== $steps['findings'] ) {
			?>
			<p>
				<?php
				/* translators: %s: comma-separated names of open findings, for example SPF, TLS. */
				echo esc_html( sprintf( __( 'Open in the Fix Guide: %s.', 'hostsherlock-email-guard' ), implode( ', ', $steps['findings'] ) ) );
				?>
				<?php $this->link( __( 'See the fixes', 'hostsherlock-email-guard' ), ApiRefusal::DASHBOARD_URL . '/monitoring' ); ?>
			</p>
			<?php
		} elseif ( null === $steps['step'] && 0 === $steps['total'] && array() === $steps['sources'] ) {
			echo '<p>' . esc_html__( 'HostSherlock has no next step for this domain right now.', 'hostsherlock-email-guard' ) . '</p>';
		}
		$this->render_read_time( $steps['time'] );
	}

	/**
	 * @param string $domain  The site's domain.
	 * @param array  $changes Changes from DomainMonitor.
	 */
	private function render_changes( $domain, array $changes ) {
		if ( null !== $changes['error'] ) {
			$this->render_refusal( $changes['error'], $domain );

			return;
		}

		if ( array() === $changes['entries'] ) {
			echo '<p>' . esc_html( $this->no_changes( $changes ) ) . '</p>';
		} else {
			echo '<ul class="hostsherlock-email-guard-list">';
			foreach ( $changes['entries'] as $entry ) {
				?>
				<li>
					<span class="description"><?php echo esc_html( $this->date( $entry['time'] ) ); ?></span><br>
					<strong><?php echo esc_html( $entry['title'] ); ?></strong>
					<?php if ( '' !== $entry['description'] ) : ?>
						<p><?php echo esc_html( $entry['description'] ); ?></p>
					<?php endif; ?>
				</li>
				<?php
			}
			echo '</ul>';
		}
		?>
		<p>
			<?php
			if ( $changes['technology'] > 0 ) {
				/* translators: %s: number of changes. */
				echo esc_html( sprintf( __( 'Changes to detected website technology left out here: %s.', 'hostsherlock-email-guard' ), number_format_i18n( $changes['technology'] ) ) ) . ' ';
			}
			$this->link( __( 'Full timeline', 'hostsherlock-email-guard' ), ApiRefusal::DASHBOARD_URL . '/monitoring' );
			?>
		</p>
		<?php
		$this->render_read_time( $changes['time'] );
	}

	/**
	 * @param array $changes Changes without an entry to show.
	 * @return string
	 */
	private function no_changes( array $changes ) {
		// Older or left-out rows exist, so "no changes" would claim too much.
		$latest_only = $changes['technology'] > 0 || $changes['more'];
		if ( null === $changes['since'] ) {
			return $latest_only
				? __( 'No other changes among the latest entries.', 'hostsherlock-email-guard' )
				: __( 'No changes recorded yet.', 'hostsherlock-email-guard' );
		}

		return sprintf(
			/* translators: %s: date. */
			$latest_only ? __( 'No other changes among the latest entries since %s.', 'hostsherlock-email-guard' ) : __( 'No changes recorded since %s.', 'hostsherlock-email-guard' ),
			wp_date( 'Y-m-d', $changes['since'] )
		);
	}

	/**
	 * @param int $time When the box was read.
	 */
	private function render_read_time( $time ) {
		?>
		<p class="description">
			<?php
			/* translators: %s: date and time. */
			echo esc_html( sprintf( __( 'Read from HostSherlock at most once an hour, last %s.', 'hostsherlock-email-guard' ), $this->date( $time ) ) );
			?>
		</p>
		<?php
	}

	/**
	 * @param array|null $error  Error from DomainMonitor, null for none.
	 * @param string     $domain The site's domain.
	 */
	private function render_refusal( $error, $domain ) {
		if ( null === $error ) {
			return;
		}
		$refusal = ApiRefusal::explain( $error, $domain );
		?>
		<div class="notice notice-warning inline"><p>
			<?php echo esc_html( $refusal['text'] ); ?>
			<?php
			if ( '' !== $refusal['link'] ) {
				$this->link( $refusal['link'], $refusal['url'] );
			}
			?>
		</p></div>
		<?php
	}

	/**
	 * @param string $action  Action name, also of the nonce.
	 * @param string $label   Button text.
	 * @param bool   $primary Whether it is the main button of its box.
	 */
	private function button( $action, $label, $primary ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( $action ); ?>">
			<?php wp_nonce_field( $action ); ?>
			<button type="submit" class="button <?php echo $primary ? 'button-primary' : ''; ?>"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}

	/**
	 * @param string $text Text of the state.
	 * @param bool   $good Whether nothing is left to do.
	 */
	private function badge( $text, $good ) {
		?>
		<p><span class="hostsherlock-email-guard-badge <?php echo $good ? 'is-good' : 'is-open'; ?>"><?php echo esc_html( $text ); ?></span></p>
		<?php
	}

	/**
	 * @param string $text Link text.
	 * @param string $url  Address in the HostSherlock dashboard.
	 */
	private function link( $text, $url ) {
		?>
		<a href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $text ); ?></a>
		<?php
	}

	/**
	 * @param int $time Unix time.
	 * @return string
	 */
	private function date( $time ) {
		return wp_date( 'Y-m-d H:i', $time );
	}
}
