<?php
/**
 * Plugin settings: one option, sane defaults, policy mapping.
 *
 * @package HostSherlock\EmailGuardWp
 */

namespace HostSherlock\EmailGuardWp;

use HostSherlock\EmailGuardWp\Guard\Guard;
use HostSherlock\EmailGuardWp\Guard\Signal;
use HostSherlock\EmailGuardWp\Guard\Verdict;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Policy belongs to you, the site owner, not to the server: every threshold
 * and toggle lives here (email-guard design principle). The per-verdict
 * actions map onto the spec's block_on / review_on lists.
 */
class Settings {

	const OPTION = 'hostsherlock_email_guard_settings';

	/** Per-verdict actions the UI offers. */
	const ACTION_BLOCK = 'block';
	const ACTION_FLAG  = 'flag';
	const ACTION_ALLOW = 'allow';

	/**
	 * Decision tokens you can act on: verdicts (minus `valid`, which is
	 * always allowed) plus the signals (spec 6.5).
	 */
	const POLICY_TOKENS = array( 'invalid', 'disposable', 'role', 'catch_all', 'unknown', Signal::RELAY, Signal::SPAM_TRAP );

	/** What a client ID looks like: the number of a client account. */
	const CLIENT_ID_PATTERN = '/^[1-9][0-9]{0,9}$/D';

	/** @var array|null Cached merged settings. */
	private $settings = null;

	/**
	 * @return array Default settings.
	 */
	public static function defaults() {
		return array(
			'api_key'         => '',
			'site_key'        => '',
			'client_id'       => '',
			'send_events'     => false,
			'fail_open'       => true,
			'verdict_actions' => array(
				'invalid'    => self::ACTION_BLOCK,
				'disposable' => self::ACTION_BLOCK,
				'role'       => self::ACTION_ALLOW,
				'catch_all'  => self::ACTION_ALLOW,
				'unknown'    => self::ACTION_ALLOW,
				'relay'      => self::ACTION_FLAG,
				'spam_trap'  => self::ACTION_FLAG,
			),
			'forms'           => array(
				'comments'         => true,
				'registration'     => true,
				'woocommerce'      => true,
				'contact_form_7'   => true,
				'wpforms'          => true,
				'gravity_forms'    => true,
				'elementor_forms'  => true,
				'fluent_forms'     => true,
				'ninja_forms'      => true,
				'formidable_forms' => true,
			),
			'blocked_message' => '',
			'log_enabled'     => true,
			'log_size'        => 20,
		);
	}

	/**
	 * @return array Stored settings merged over the defaults.
	 */
	public function all() {
		if ( null === $this->settings ) {
			$stored   = get_option( self::OPTION, array() );
			$defaults = self::defaults();
			if ( ! is_array( $stored ) ) {
				$stored = array();
			}
			$merged = array_merge( $defaults, $stored );
			// Nested maps merge key-wise so a partial save keeps defaults.
			foreach ( array( 'verdict_actions', 'forms' ) as $map ) {
				$merged[ $map ] = array_merge(
					$defaults[ $map ],
					isset( $stored[ $map ] ) && is_array( $stored[ $map ] ) ? $stored[ $map ] : array()
				);
			}
			$this->settings = $merged;
		}

		return $this->settings;
	}

	/**
	 * @param string $key Settings key.
	 * @return mixed
	 */
	public function get( $key ) {
		$all = $this->all();

		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * @return string|null Trimmed API key, null when not configured.
	 */
	public function api_key() {
		$key = trim( (string) $this->get( 'api_key' ) );

		return '' !== $key ? $key : null;
	}

	/**
	 * @return string|null Trimmed site key (Guard property), null when not set.
	 */
	public function site_key() {
		$key = trim( (string) $this->get( 'site_key' ) );

		return '' !== $key ? $key : null;
	}

	/**
	 * @return string|null Client account the key works in, null when not set.
	 */
	public function client_id() {
		$client_id = trim( (string) $this->get( 'client_id' ) );

		return '' !== $client_id ? $client_id : null;
	}

	/**
	 * Whether the site owner opted in to decision events. Off by default, and
	 * off for settings stored before the option existed.
	 *
	 * @return bool
	 */
	public function send_events() {
		return (bool) $this->get( 'send_events' );
	}

	/**
	 * The key decision events are sent with. An API key alone turns on the
	 * verify call only.
	 *
	 * @return string|null Null when there is no key or the owner has not opted in.
	 */
	public function events_api_key() {
		return $this->send_events() ? $this->api_key() : null;
	}

	/**
	 * Tokens whose configured action is "block" (spec block_on).
	 *
	 * @return string[]
	 */
	public function block_on() {
		return $this->tokens_with_action( self::ACTION_BLOCK );
	}

	/**
	 * Tokens whose configured action is "flag" (spec review_on).
	 *
	 * @return string[]
	 */
	public function review_on() {
		return $this->tokens_with_action( self::ACTION_FLAG );
	}

	/**
	 * @param string $form_id Adapter id.
	 * @return bool Whether protection is on for that form.
	 */
	public function form_enabled( $form_id ) {
		$forms = $this->get( 'forms' );

		return ! empty( $forms[ $form_id ] );
	}

	/**
	 * Guard engine config derived from these settings (spec section 6.3).
	 *
	 * @return array
	 */
	public function guard_config() {
		$config = array(
			'api_key'    => $this->api_key(),
			'client_id'  => $this->client_id(),
			'block_on'   => $this->block_on(),
			'review_on'  => $this->review_on(),
			'fail_open'  => (bool) $this->get( 'fail_open' ),
			'timeout_ms' => (int) apply_filters( 'hostsherlock_email_guard_timeout_ms', 800 ),
			'base_url'   => (string) apply_filters( 'hostsherlock_email_guard_base_url', Guard::DEFAULT_BASE_URL ),
		);

		return $config;
	}

	/**
	 * The message a visitor sees on a blocked submission.
	 *
	 * @return string
	 */
	public function blocked_message() {
		$custom = trim( (string) $this->get( 'blocked_message' ) );
		if ( '' !== $custom ) {
			return $custom;
		}

		return __( 'This email address can\'t receive mail. Check it for typos.', 'hostsherlock-email-guard' );
	}

	/**
	 * Sanitize callback for register_setting.
	 *
	 * @param mixed $raw Raw submitted value.
	 * @return array Clean settings array.
	 */
	public function sanitize( $raw ) {
		$defaults = self::defaults();
		if ( ! is_array( $raw ) ) {
			return $defaults;
		}

		$clean             = array();
		$clean['api_key']  = self::text_field( $raw, 'api_key' );
		$clean['site_key'] = self::text_field( $raw, 'site_key' );

		$clean['client_id'] = $this->clean_client_id( $raw );

		// Checkboxes: absent means unchecked.
		$clean['send_events'] = ! empty( $raw['send_events'] );
		$clean['fail_open']   = ! empty( $raw['fail_open'] );
		$clean['log_enabled'] = ! empty( $raw['log_enabled'] );

		// Every action is checked against a fixed allow-list; anything else falls back to the default.
		$raw_actions              = isset( $raw['verdict_actions'] ) && is_array( $raw['verdict_actions'] ) ? $raw['verdict_actions'] : array();
		$clean['verdict_actions'] = array();
		$allowed_actions          = array( self::ACTION_BLOCK, self::ACTION_FLAG, self::ACTION_ALLOW );
		foreach ( self::POLICY_TOKENS as $token ) {
			$action = isset( $raw_actions[ $token ] ) && is_string( $raw_actions[ $token ] ) ? sanitize_key( $raw_actions[ $token ] ) : '';
			if ( ! in_array( $action, $allowed_actions, true ) ) {
				$action = $defaults['verdict_actions'][ $token ];
			}
			$clean['verdict_actions'][ $token ] = $action;
		}

		// Only the known form ids survive, each as a boolean.
		$raw_forms      = isset( $raw['forms'] ) && is_array( $raw['forms'] ) ? $raw['forms'] : array();
		$clean['forms'] = array();
		foreach ( array_keys( $defaults['forms'] ) as $form_id ) {
			$clean['forms'][ $form_id ] = ! empty( $raw_forms[ $form_id ] );
		}

		$clean['blocked_message'] = self::text_field( $raw, 'blocked_message' );

		$size              = isset( $raw['log_size'] ) && is_scalar( $raw['log_size'] ) ? absint( $raw['log_size'] ) : $defaults['log_size'];
		$clean['log_size'] = max( 1, min( 200, $size ) );

		// Bust the in-memory cache so a save is visible immediately.
		$this->settings = null;

		return $clean;
	}

	/**
	 * The submitted client ID. Something that is no client ID keeps the saved
	 * one: dropping it would book the site on the agency's own account.
	 *
	 * @param array $raw Raw submitted settings.
	 * @return string '' for none.
	 */
	private function clean_client_id( array $raw ) {
		$client_id = self::text_field( $raw, 'client_id' );
		if ( '' === $client_id || 1 === preg_match( self::CLIENT_ID_PATTERN, $client_id ) ) {
			return $client_id;
		}

		add_settings_error(
			self::OPTION,
			'client_id',
			__( 'The client ID was not changed: it is a number, without spaces or other characters.', 'hostsherlock-email-guard' )
		);

		return (string) $this->client_id();
	}

	/**
	 * One submitted text field through sanitize_text_field(); a missing or
	 * non-string value (an array smuggled into the field) becomes ''.
	 *
	 * @param array  $raw Raw submitted settings.
	 * @param string $key Field name.
	 * @return string
	 */
	private static function text_field( array $raw, $key ) {
		return isset( $raw[ $key ] ) && is_string( $raw[ $key ] ) ? sanitize_text_field( $raw[ $key ] ) : '';
	}

	/**
	 * @param string $action One of the ACTION_* constants.
	 * @return string[] Policy tokens configured to that action.
	 */
	private function tokens_with_action( $action ) {
		$actions = $this->get( 'verdict_actions' );
		$tokens  = array();
		foreach ( self::POLICY_TOKENS as $token ) {
			if ( isset( $actions[ $token ] ) && $actions[ $token ] === $action ) {
				$tokens[] = $token;
			}
		}

		return $tokens;
	}
}
