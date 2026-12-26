<?php
/**
 * Admin-ajax connection test for the settings screen.
 *
 * @package HostSherlock\EmailGuardWp
 */

namespace HostSherlock\EmailGuardWp\Admin;

use HostSherlock\EmailGuardWp\Guard\Guard;
use HostSherlock\EmailGuardWp\Guard\RequestHeaders;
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
 * Every request carries the client ID in the field, so the test asks the
 * account the site will work in.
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

		// An emptied field is tested as empty, not as the saved ID: with and
		// without a client are two different accounts.
		$client_id = isset( $_POST['client_id'] ) ? sanitize_text_field( wp_unslash( $_POST['client_id'] ) ) : (string) $this->settings->client_id();
		$client_id = '' !== $client_id ? $client_id : null;

		if ( '' === $api_key ) {
			wp_send_json_error(
				array( 'message' => __( 'Enter an API key first. Local checks run without one, but the connection test needs a key.', 'hostsherlock-email-guard' ) )
			);
		}

		if ( null !== $client_id && 1 !== preg_match( Settings::CLIENT_ID_PATTERN, $client_id ) ) {
			wp_send_json_error( array( 'message' => __( 'The client ID is a number, without spaces or other characters. Nothing was sent.', 'hostsherlock-email-guard' ) ) );
		}

		$base_url = rtrim( (string) apply_filters( 'hostsherlock_email_guard_base_url', Guard::DEFAULT_BASE_URL ), '/' );

		try {
			$response = $this->settings->send_events()
				? $this->send_test_event( $base_url, $api_key, $client_id, $site_key )
				: $this->read_account( $base_url, $api_key, $client_id );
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
				$client_id,
				$this->read_account_after_event( $base_url, $api_key, $client_id )
			);
		} elseif ( 200 === $response->status_code ) {
			$this->send_success(
				__( 'Connected. The key works. Decision events are off, so no test event was sent.', 'hostsherlock-email-guard' ),
				$api_key,
				$client_id,
				$response
			);
		} elseif ( null !== ApiRefusal::client_id_text( $response->error_field( 'code' ) ) ) {
			wp_send_json_error( array( 'message' => ApiRefusal::client_id_text( $response->error_field( 'code' ) ) ) );
		} elseif ( 401 === $response->status_code ) {
			wp_send_json_error( array( 'message' => __( 'The API rejected this key. Check it in your HostSherlock dashboard.', 'hostsherlock-email-guard' ) ) );
		} elseif ( 403 === $response->status_code && null !== $client_id && null === $response->error_field( 'required_scope' ) && null !== $response->error_field( 'message' ) ) {
			// Not a missing scope, so it is the client account or the agency's
			// own one that is closed to the API. Only the API's sentence says which.
			wp_send_json_error(
				array(
					'message' => sprintf(
						/* translators: 1: client ID, 2: sentence from the API. */
						__( 'The API refused the call for client ID %1$s: %2$s', 'hostsherlock-email-guard' ),
						$client_id,
						sanitize_text_field( $response->error_field( 'message' ) )
					),
				)
			);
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
	 * @param string                 $message   Text for the admin.
	 * @param string                 $api_key   The tested key.
	 * @param string|null            $client_id The tested client ID.
	 * @param TransportResponse|null $account   Answer of GET /v1/credits.
	 */
	private function send_success( $message, $api_key, $client_id, $account ) {
		if ( null !== $client_id ) {
			/* translators: %s: client ID. */
			$message .= ' ' . sprintf( __( 'Tested in the client with ID %s.', 'hostsherlock-email-guard' ), $client_id );
		}
		$data = array( 'message' => $message );
		if ( null !== $account && 200 === $account->status_code ) {
			$status   = new KeyStatus( $this->settings );
			$snapshot = $status->record_account( $api_key, $account->body, $client_id );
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
	 * @param string      $base_url  API base URL without a trailing slash.
	 * @param string      $api_key   The tested key.
	 * @param string|null $client_id The tested client ID.
	 * @return TransportResponse|null Null when the API could not be reached.
	 */
	private function read_account_after_event( $base_url, $api_key, $client_id ) {
		try {
			return $this->read_account( $base_url, $api_key, $client_id );
		} catch ( TransportException $exception ) {
			return null;
		}
	}

	/**
	 * @param string      $base_url  API base URL without a trailing slash.
	 * @param string      $api_key   The key to test.
	 * @param string|null $client_id The client ID to test.
	 * @return TransportResponse
	 * @throws TransportException On connection failure or timeout.
	 */
	private function read_account( $base_url, $api_key, $client_id ) {
		$transport = new WpTransport();

		return $transport->get(
			$base_url . '/v1/credits',
			RequestHeaders::build( $api_key, $client_id ),
			self::TIMEOUT_MS
		);
	}

	/**
	 * @param string      $base_url  API base URL without a trailing slash.
	 * @param string      $api_key   The key to test.
	 * @param string|null $client_id The client ID to test.
	 * @param string      $site_key  Site key of the Guard property, '' when not set.
	 * @return TransportResponse
	 * @throws TransportException On connection failure or timeout.
	 */
	private function send_test_event( $base_url, $api_key, $client_id, $site_key ) {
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
			RequestHeaders::build_json( $api_key, $client_id ),
			(string) wp_json_encode( array( 'events' => array( $event ) ) ),
			self::TIMEOUT_MS
		);
	}
}
