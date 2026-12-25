<?php
/**
 * Outcome of one guard check (email-guard-spec, section 7).
 *
 * @package HostSherlock\EmailGuardWp
 */

namespace HostSherlock\EmailGuardWp\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The four spec fields plus the extras the spec allows: the raw API
 * response, the signals with their details, and the domain (for domain-only
 * telemetry).
 */
class Result {

	/** $payment_refusal of a 402 answer whose body names no error code. */
	const PAYMENT_REQUIRED = 'payment_required';

	/** @var string One of the Verdict constants. */
	public $verdict;

	/** @var string One of the Action constants. */
	public $action;

	/** @var string[] Ordered reason codes, possibly empty. */
	public $reasons;

	/**
	 * True only when a wanted API call failed, or the API answered that it
	 * deliberately did not check (`degraded: true`, spec 5.2 since 1.7.0).
	 *
	 * @var bool
	 */
	public $degraded;

	/** @var bool Whether the transport was hit at all. */
	public $api_called;

	/** @var array|null Raw decoded API response, informational only. */
	public $api_response;

	/**
	 * The relay signal (spec 6.5): the address sits on a relay / forwarding /
	 * alias-masking service. Only ever set by the remote check.
	 *
	 * @var bool
	 */
	public $relay;

	/** @var string|null Service name when $relay is true, informational. */
	public $relay_provider;

	/**
	 * The spam_trap signal (spec 6.5): the mail host is a known or suspected
	 * spam trap. Only ever set by the remote check, never on a degraded one.
	 *
	 * @var bool
	 */
	public $spam_trap;

	/**
	 * How the trap was identified when $spam_trap is true
	 * (`known_trap_domain`, `reputation_heuristic`), informational.
	 *
	 * @var string|null
	 */
	public $spam_trap_type;

	/**
	 * Lowercased domain part of the checked address, or null when the input
	 * had no usable domain. The only address-derived value telemetry and the
	 * decision log may ever see.
	 *
	 * @var string|null
	 */
	public $domain;

	/**
	 * Why the API refused the check with HTTP 402, as its error code
	 * (`verify_allowance_exhausted`, `insufficient_credits`), or null when it
	 * did not. Informational: the decision is that of any degraded check.
	 *
	 * @var string|null
	 */
	public $payment_refusal;

	/**
	 * The blocked_domain signal (spec 6.5): the domain is on the API's curated
	 * blocklist. Only ever set by the remote check, never on a degraded one.
	 *
	 * @var bool
	 */
	public $blocked_domain;

	/** @var string|null Public label of the block when $blocked_domain is true and one was recorded, informational. */
	public $blocked_domain_label;

	/**
	 * The free_email signal (spec 6.5): the domain is a freemail provider.
	 * False also while the API has not classified the domain.
	 *
	 * @var bool
	 */
	public $free_email;

	/** @var bool The parked signal (spec 6.5): the domain is parked or for sale. */
	public $parked;

	/**
	 * @param string      $verdict        Verdict constant.
	 * @param string      $action         Action constant.
	 * @param string[]    $reasons        Ordered reason codes.
	 * @param bool        $degraded       Degraded flag.
	 * @param bool        $api_called     Whether the transport was hit.
	 * @param array|null  $api_response   Raw API response.
	 * @param bool        $relay          Relay signal.
	 * @param string|null $relay_provider Relay service name.
	 * @param string|null $domain         Lowercased domain part.
	 * @param bool        $spam_trap      Spam-trap signal.
	 * @param string|null $spam_trap_type How the trap was identified.
	 * @param string|null $payment_refusal Error code of a 402 answer.
	 * @param bool        $blocked_domain Blocked-domain signal.
	 * @param string|null $blocked_domain_label Public label of the block.
	 * @param bool        $free_email     Free-email signal.
	 * @param bool        $parked         Parked signal.
	 */
	public function __construct( $verdict, $action, $reasons, $degraded, $api_called, $api_response = null, $relay = false, $relay_provider = null, $domain = null, $spam_trap = false, $spam_trap_type = null, $payment_refusal = null, $blocked_domain = false, $blocked_domain_label = null, $free_email = false, $parked = false ) {
		$this->verdict        = $verdict;
		$this->action         = $action;
		$this->reasons        = $reasons;
		$this->degraded       = $degraded;
		$this->api_called     = $api_called;
		$this->api_response   = $api_response;
		$this->relay          = $relay;
		$this->relay_provider = $relay_provider;
		$this->domain         = $domain;
		$this->spam_trap      = $spam_trap;
		$this->spam_trap_type = $spam_trap_type;

		$this->payment_refusal = $payment_refusal;

		$this->blocked_domain       = $blocked_domain;
		$this->blocked_domain_label = $blocked_domain_label;
		$this->free_email           = $free_email;
		$this->parked               = $parked;
	}

	/** @return bool */
	public function is_allowed() {
		return Action::ALLOW === $this->action;
	}

	/** @return bool */
	public function is_denied() {
		return Action::DENY === $this->action;
	}

	/** @return bool */
	public function needs_review() {
		return Action::REVIEW === $this->action;
	}
}
