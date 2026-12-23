<?php
/**
 * Admin-ajax connection test for the settings screen.
 *
 * @package HostSherlock\EmailGuardWp
 */

namespace HostSherlock\EmailGuardWp\Admin;

use HostSherlock\EmailGuardWp\Guard\Guard;
use HostSherlock\EmailGuardWp\Guard\TransportException;
use HostSherlock\EmailGuardWp\Guard\TransportResponse;
use HostSherlock\EmailGuardWp\KeyStatus;
use HostSherlock\EmailGuardWp\Settings;
use HostSherlock\EmailGuardWp\WpTransport;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tests the key the admin typed (falling back to the saved one). Both ways
 * are free and send no address:
 *
 * - Decision events off (the default): GET /v1/credits, which only reads the
 *   account status. Nothing goes to /v1/guard/events without the opt-in.
 * - Decision events on: one event to POST /v1/guard/events, the path the
 *   plugin uses in production, including the site key. It carries no domain,
 *   only the reason tag "connection_test". Once it is accepted, GET
 *   /v1/credits is read as well.
 *
 * The account status feeds the card on the settings screen (AccountCard).
 *
 * The saved setting decides, so a box ticked but not saved sends no event.
 */
class ConnectionTest {

	const ACTION = 'hostsherlock_email_guard_test';

	const TIMEOUT_MS = 5000;

	/** @var Settings */
	private $settings;

	/**
	 * @param Settings $settings Plugin settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Attach the ajax handler.
	 */
	public function register() {
		add_action( 'wp_ajax_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * Handle the ajax request.
	 */
	public function handle() {
		check_ajax_referer( self::ACTION, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do that.', 'hostsherlock-email-guard' ) ), 403 );
		}

		$api_key = isset( $_POST['api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) : '';
		if ( '' === $api_key ) {
			$api_key = (string) $this->settings->api_key();
		}
		$site_key = isset( $_POST['site_key'] ) ? sanitize_text_field( wp_unslash( $_POST['site_key'] ) ) : '';
		if ( '' === $site_key ) {
			$site_key = (string) $this->settings->site_key();
		}

		if ( '' === $api_key ) {
			wp_send_json_error(
				array( 'message' => __( 'Enter an API key first. Local checks run without one, but the connection test needs a key.', 'hostsherlock-email-guard' ) )
			);
		}

		$base_url = rtrim( (string) apply_filters( 'hostsherlock_email_guard_base_url', Guard::DEFAULT_BASE_URL ), '/' );

		try {
			$response = $this->settings->send_events()
				? $this->send_test_event( $base_url, $api_key, $site_key )
				: $this->read_account( $base_url, $api_key );
		} catch ( TransportException $exception ) {
			wp_send_json_error(
				array(
					'message' => sprintf(
						/* translators: %s: transport error detail. */
						__( 'Could not reach the API: %s', 'hostsherlock-email-guard' ),
						$exception->getMessage()
					),
				)
			);

			return;
		}

		if ( 202 === $response->status_code ) {
			$this->send_success(
				__( 'Connected. The key works and a test event reached your dashboard.', 'hostsherlock-email-guard' ),
				$api_key,
				$this->read_account_after_event( $base_url, $api_key )
			);
		} elseif ( 200 === $response->status_code ) {
			$this->send_success(
				__( 'Connected. The key works. Decision events are off, so no test event was sent.', 'hostsherlock-email-guard' ),
				$api_key,
				$response
			);
		} elseif ( 401 === $response->status_code ) {
			wp_send_json_error( array( 'message' => __( 'The API rejected this key. Check it in your HostSherlock dashboard.', 'hostsherlock-email-guard' ) ) );
		} elseif ( 403 === $response->status_code ) {
			wp_send_json_error(
				array(
					'message' => $this->settings->send_events()
						? __( 'The key is valid but is not granted the guard:events scope.', 'hostsherlock-email-guard' )
						: __( 'The key is valid, but the test was refused. Either the key lacks the account:read scope, which every Guard key has, or the email address of your HostSherlock account is not confirmed yet.', 'hostsherlock-email-guard' ),
				)
			);
		} else {
			wp_send_json_error(
				array(
					'message' => sprintf(
						/* translators: %d: HTTP status code. */
						__( 'Unexpected answer from the API: HTTP %d.', 'hostsherlock-email-guard' ),
						$response->status_code
					),
				)
			);
		}
	}

	/**
	 * Answer a passed test, with the account fields when they could be read.
	 *
	 * @param string                 $message Text for the admin.
	 * @param string                 $api_key The tested key.
	 * @param TransportResponse|null $account Answer of GET /v1/credits.
	 */
	private function send_success( $message, $api_key, $account ) {
		$data = array( 'message' => $message );
		if ( null !== $account && 200 === $account->status_code ) {
			$status   = new KeyStatus( $this->settings );
			$snapshot = $status->record_account( $api_key, $account->body );
			if ( null !== $snapshot ) {
				$data['account'] = AccountCard::fields( $snapshot );
			}
		}

		wp_send_json_success( $data );
	}

	/**
	 * The test already passed when this runs, so a failed read only leaves the
	 * card as it was.
	 *
	 * @param string $base_url API base URL without a trailing slash.
	 * @param string $api_key  The tested key.
	 * @return TransportResponse|null Null when the API could not be reached.
	 */
	private function read_account_after_event( $base_url, $api_key ) {
		try {
			return $this->read_account( $base_url, $api_key );
		} catch ( TransportException $exception ) {
			return null;
		}
	}

	/**
	 * @param string $base_url API base URL without a trailing slash.
	 * @param string $api_key  The key to test.
	 * @return TransportResponse
	 * @throws TransportException On connection failure or timeout.
	 */
	private function read_account( $base_url, $api_key ) {
		$transport = new WpTransport();

		return $transport->get(
			$base_url . '/v1/credits',
			array(
				'X-API-Key' => $api_key,
				'Accept'    => 'application/json',
			),
			self::TIMEOUT_MS
		);
	}

	/**
	 * @param string $base_url API base URL without a trailing slash.
	 * @param string $api_key  The key to test.
	 * @param string $site_key Site key of the Guard property, '' when not set.
	 * @return TransportResponse
	 * @throws TransportException On connection failure or timeout.
	 */
	private function send_test_event( $base_url, $api_key, $site_key ) {
		$event = array(
			'domain'       => null,
			'verdict'      => 'unknown',
			'action'       => 'allow',
			'reasons'      => array( 'connection_test' ),
			'degraded'     => false,
			'source'       => 'local',
			'integration'  => 'wordpress-plugin',
			'lib_version'  => Guard::VERSION,
			'spec_version' => Guard::SPEC_VERSION,
		);
		if ( '' !== $site_key ) {
			$event['property_key'] = $site_key;
		}

		$transport = new WpTransport();

		return $transport->post(
			$base_url . '/v1/guard/events',
			array(
				'X-API-Key'    => $api_key,
				'Content-Type' => 'application/json',
				'Accept'       => 'application/json',
			),
			(string) wp_json_encode( array( 'events' => array( $event ) ) ),
			self::TIMEOUT_MS
		);
	}
}
