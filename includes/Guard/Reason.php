<?php
/**
 * Reason codes produced by the local checks (email-guard-spec, section 6.2).
 *
 * @package HostSherlock\EmailGuardWp
 */

namespace HostSherlock\EmailGuardWp\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reasons from the Verify API pass through verbatim and are not enumerated
 * here; the spec requires unrecognized strings to survive untouched.
 */
final class Reason {

	const BAD_SYNTAX          = 'bad_syntax';
	const RESERVED_TLD        = 'reserved_tld';
	const DISPOSABLE_PROVIDER = 'disposable_provider';

	/**
	 * Umbrella reason for a degraded check caused by a transport failure
	 * (spec 5.2). Always present when a wanted API call failed, regardless of
	 * cause. A degrade the server signals (QUOTA_EXHAUSTED) does not carry
	 * it; count every degraded check by Result::$degraded.
	 */
	const API_UNAVAILABLE = 'api_unavailable';

	/** Total or connect timeout budget exceeded (spec 5.2). */
	const API_TIMEOUT = 'api_timeout';

	/** DNS, TLS, or connection failure before any HTTP status (spec 5.2). */
	const API_UNREACHABLE = 'api_unreachable';

	/** The API answered a 4xx status: bad key, rate limit (spec 5.2). */
	const API_HTTP_4XX = 'api_http_4xx';

	/** The API answered a 5xx status (spec 5.2). */
	const API_HTTP_5XX = 'api_http_5xx';

	/** A 2xx answer whose body was not the expected JSON (spec 5.2). */
	const API_BAD_RESPONSE = 'api_bad_response';

	/**
	 * The API answered `degraded: true` because the account's monthly guard
	 * quota is used up (spec 5.2 and 6.2, since 1.7.0). The guard does not
	 * mint it: it passes through from the body's `decision.reasons`, as any
	 * later degrade reason the server sends would.
	 */
	const QUOTA_EXHAUSTED = 'quota_exhausted';

	/**
	 * Appended when the `relay` signal is active (spec 6.5), so telemetry can
	 * attribute a relay-driven decision. A signal's reason is its own name.
	 */
	const RELAY = Signal::RELAY;

	/**
	 * Appended when the `spam_trap` signal is active (spec 6.5): the mail
	 * host is a known or suspected spam trap.
	 */
	const SPAM_TRAP = Signal::SPAM_TRAP;

	/**
	 * Appended when the `blocked_domain` signal is active (spec 6.5): the
	 * domain is on the API's curated blocklist of malicious or impersonation
	 * domains.
	 */
	const BLOCKED_DOMAIN = Signal::BLOCKED_DOMAIN;

	/** Appended when the `free_email` signal is active (spec 6.5): a freemail provider. */
	const FREE_EMAIL = Signal::FREE_EMAIL;

	/** Appended when the `parked` signal is active (spec 6.5): a parked or for-sale domain. */
	const PARKED = Signal::PARKED;

	/**
	 * Static members only, never instantiated.
	 */
	private function __construct() {
	}
}
