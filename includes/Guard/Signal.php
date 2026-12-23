<?php
/**
 * The signal vocabulary (email-guard-spec, section 6.5).
 *
 * @package HostSherlock\EmailGuardWp
 */

namespace HostSherlock\EmailGuardWp\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A signal is a boolean property of the remote response that overlays the
 * verdict instead of replacing it, and that a policy can list in block_on /
 * review_on next to verdicts. Signal names are reserved by the spec, so this
 * list is the whole vocabulary.
 *
 * Everything in the guard that decides on a signal reads FIELDS. Adding the
 * next signal is a row here plus its two properties on Result.
 */
final class Signal {

	/** The address sits on a relay / forwarding / alias-masking service (spec 1.2.0). */
	const RELAY = 'relay';

	/** The mail host is a known or suspected spam trap (spec 1.5.0). */
	const SPAM_TRAP = 'spam_trap';

	/**
	 * Signal name => array( boolean source field, detail field ) in the API
	 * response.
	 *
	 * The order is the order in which active signals append their reasons
	 * (spec 6.4), and the conformance vectors compare reason lists as
	 * sequences, so reordering this array changes behaviour.
	 *
	 * The detail field is informational and never influences the action.
	 */
	const FIELDS = array(
		self::RELAY     => array( 'relay', 'relay_provider' ),
		self::SPAM_TRAP => array( 'spam_trap', 'spam_trap_type' ),
	);

	/**
	 * Every signal name this plugin knows, in spec-table order. An unknown
	 * token in block_on / review_on is inert (spec 6.3), so this list is how a
	 * typo is told apart from a signal the installed version predates.
	 *
	 * @return string[]
	 */
	public static function names() {
		return array_keys( self::FIELDS );
	}

	/**
	 * Static members only, never instantiated.
	 */
	private function __construct() {
	}
}
