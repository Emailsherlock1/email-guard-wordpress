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
	 * always allowed) plus the signals (spec 6.5). One action per token for
	 * the whole site; Signal::FREE_EMAIL is missing here because it is set per
	 * form (free_email_action()).
	 */
	const POLICY_TOKENS = array( 'invalid', 'disposable', 'role', 'catch_all', 'unknown', Signal::RELAY, Signal::SPAM_TRAP, Signal::BLOCKED_DOMAIN, Signal::PARKED );

	/** What a client ID looks like: the number of a client account. */
	const CLIENT_ID_PATTERN = '/^[1-9][0-9]{0,9}$/D';

	/** @var array|null Cached merged settings. */
	private $settings = null;

	/**
	 * @return array Default settings.
	 */
	public static function defaults() {
		$forms = array(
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
		);

		return array(
			'api_key'            => '',
			'site_key'           => '',
			'client_id'          => '',
			'send_events'        => false,
			'fail_open'          => true,
			'verdict_actions'    => array(
				'invalid'        => self::ACTION_BLOCK,
				'disposable'     => self::ACTION_BLOCK,
				'role'           => self::ACTION_ALLOW,
				'catch_all'      => self::ACTION_ALLOW,
				'unknown'        => self::ACTION_ALLOW,
				'relay'          => self::ACTION_FLAG,
				'spam_trap'      => self::ACTION_FLAG,
				'blocked_domain' => self::ACTION_BLOCK,
				'parked'         => self::ACTION_FLAG,
			),
			'forms'              => $forms,
			// Free mail providers, one action per form. Off everywhere: most
			// private visitors use one, only a business form may object.
			'free_email_actions' => array_fill_keys( array_keys( $forms ), self::ACTION_ALLOW ),
			'blocked_message'    => '',
			'log_enabled'        => true,
			'log_size'           => 20,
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
			foreach ( array( 'verdict_actions', 'forms', 'free_email_actions' ) as $map ) {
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
	 * @param string|null $form_id Adapter id, to include what is set per form.
	 * @return string[]
	 */
	public function block_on( $form_id = null ) {
		return $this->tokens_with_action( self::ACTION_BLOCK, $form_id );
	}

	/**
	 * Tokens whose configured action is "flag" (spec review_on).
	 *
	 * @param string|null $form_id Adapter id, to include what is set per form.
	 * @return string[]
	 */
	public function review_on( $form_id = null ) {
		return $this->tokens_with_action( self::ACTION_FLAG, $form_id );
	}

	/**
	 * What one form does with an address at a free mail provider.
	 *
	 * @param string $form_id Adapter id.
	 * @return string One of the ACTION_* constants; allow for a form without a setting.
	 */
	public function free_email_action( $form_id ) {
		$actions = $this->get( 'free_email_actions' );

		return isset( $actions[ $form_id ] ) ? $actions[ $form_id ] : self::ACTION_ALLOW;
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
	 * Guard engine config derived from these settings (spec section 6.3), with
	 * the site-wide policy. GuardService puts the per-form policy on top.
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
	 * @param bool $free_email_only Whether the address was blocked only for being at a free mail provider.
	 * @return string The site owner's own message, or the default for the case.
	 */
	public function blocked_message( $free_email_only = false ) {
		$custom = trim( (string) $this->get( 'blocked_message' ) );
		if ( '' !== $custom ) {
			return $custom;
		}

		if ( $free_email_only ) {
			return __( 'Use your business email address for this form.', 'hostsherlock-email-guard' );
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
		$clean['verdict_actions']    = self::action_map( $raw, 'verdict_actions', $defaults['verdict_actions'] );
		$clean['free_email_actions'] = self::action_map( $raw, 'free_email_actions', $defaults['free_email_actions'] );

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
	 * One submitted map of actions, reduced to the known keys.
	 *
	 * @param array  $raw      Raw submitted settings.
	 * @param string $key      Field name.
	 * @param array  $defaults Known keys => default action.
	 * @return array
	 */
	private static function action_map( array $raw, $key, array $defaults ) {
		$submitted = isset( $raw[ $key ] ) && is_array( $raw[ $key ] ) ? $raw[ $key ] : array();
		$allowed   = array( self::ACTION_BLOCK, self::ACTION_FLAG, self::ACTION_ALLOW );
		$clean     = array();
		foreach ( $defaults as $name => $default ) {
			$action         = isset( $submitted[ $name ] ) && is_string( $submitted[ $name ] ) ? sanitize_key( $submitted[ $name ] ) : '';
			$clean[ $name ] = in_array( $action, $allowed, true ) ? $action : $default;
		}

		return $clean;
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
	 * @param string      $action  One of the ACTION_* constants.
	 * @param string|null $form_id Adapter id, or null for the site-wide tokens only.
	 * @return string[] Policy tokens configured to that action.
	 */
	private function tokens_with_action( $action, $form_id ) {
		$actions = $this->get( 'verdict_actions' );
		$tokens  = array();
		foreach ( self::POLICY_TOKENS as $token ) {
			if ( isset( $actions[ $token ] ) && $actions[ $token ] === $action ) {
				$tokens[] = $token;
			}
		}
		if ( null !== $form_id && $this->free_email_action( $form_id ) === $action ) {
			$tokens[] = Signal::FREE_EMAIL;
		}

		return $tokens;
	}
}
