<?php
/**
 * What the plugin remembers about the saved API key.
 *
 * @package HostSherlock\EmailGuardWp
 */

namespace HostSherlock\EmailGuardWp;

use HostSherlock\EmailGuardWp\Guard\Result;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Two transients, both tied to the key and client ID they were read with, so
 * a change of either never shows the state of the old account:
 *
 * - the payment refusal: set when a verify call is answered with HTTP 402,
 *   removed by the next verify call that gets a real answer;
 * - the account snapshot (credit balance and plan) of the last connection test.
 */
class KeyStatus {

	const REFUSAL_TRANSIENT = 'hostsherlock_email_guard_refusal';
	const ACCOUNT_TRANSIENT = 'hostsherlock_email_guard_account';

	/** @var Settings */
	private $settings;

	/**
	 * @param Settings $settings Plugin settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Learn from one fresh guard result. A timeout, an outage or a degrade the
	 * server signals says nothing about payment and changes nothing.
	 *
	 * @param Result $result The guard decision.
	 */
	public function record_check( Result $result ) {
		if ( ! $result->api_called ) {
			return;
		}

		$known = $this->refusal();
		if ( null !== $result->payment_refusal ) {
			// Written once per reason, not on every refused submission, so
			// `time` is the first refusal.
			if ( null === $known || $known['code'] !== $result->payment_refusal ) {
				set_transient(
					self::REFUSAL_TRANSIENT,
					array(
						'key'  => self::fingerprint( (string) $this->settings->api_key(), $this->settings->client_id() ),
						'code' => $result->payment_refusal,
						'time' => time(),
					),
					MONTH_IN_SECONDS
				);
			}
		} elseif ( null !== $known && ! $result->degraded ) {
			delete_transient( self::REFUSAL_TRANSIENT );
		}
	}

	/**
	 * Store the account behind a key from the body of GET /v1/credits.
	 *
	 * @param string      $api_key   The key the account was read with.
	 * @param string      $body      Raw response body.
	 * @param string|null $client_id The client ID it was read with, null for none.
	 * @return array|null The snapshot (total, plan, time), null when the body is not an account status.
	 */
	public function record_account( $api_key, $body, $client_id = null ) {
		$data = json_decode( $body, true );
		if ( ! is_array( $data ) || ! isset( $data['credits']['total'] ) || ! is_int( $data['credits']['total'] ) ) {
			return null;
		}

		$account = array(
			'key'   => self::fingerprint( $api_key, $client_id ),
			'total' => $data['credits']['total'],
			'plan'  => isset( $data['plan'] ) && is_string( $data['plan'] ) ? sanitize_text_field( $data['plan'] ) : '',
			'time'  => time(),
		);
		set_transient( self::ACCOUNT_TRANSIENT, $account, MONTH_IN_SECONDS );

		// Credits are back. Should they not cover a check after all, the next
		// refused one sets the refusal again.
		if ( $account['total'] > 0 && $api_key === $this->settings->api_key() && $client_id === $this->settings->client_id() ) {
			delete_transient( self::REFUSAL_TRANSIENT );
		}

		return $account;
	}

	/**
	 * @return array|null The refusal (code, time) of the saved key.
	 */
	public function refusal() {
		return $this->read( self::REFUSAL_TRANSIENT );
	}

	/**
	 * @return array|null The account snapshot (total, plan, time) of the saved key.
	 */
	public function account() {
		return $this->read( self::ACCOUNT_TRANSIENT );
	}

	/**
	 * @param string $transient One of the *_TRANSIENT constants.
	 * @return array|null Null when nothing is stored or it belongs to another key or client.
	 */
	private function read( $transient ) {
		$api_key = $this->settings->api_key();
		if ( null === $api_key ) {
			return null;
		}
		$stored = get_transient( $transient );

		return is_array( $stored ) && isset( $stored['key'] ) && self::fingerprint( $api_key, $this->settings->client_id() ) === $stored['key'] ? $stored : null;
	}

	/**
	 * @param string      $api_key   API key.
	 * @param string|null $client_id Client account the key works in, null for its own.
	 * @return string A hash, so the key itself is stored in the settings only.
	 */
	public static function fingerprint( $api_key, $client_id = null ) {
		return hash( 'sha256', null !== $client_id ? $api_key . "\n" . $client_id : $api_key );
	}
}
