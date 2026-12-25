<?php
/**
 * The Email-Guard decision engine, ported from email-guard-core-php for
 * WordPress (PHP 7.4, no composer at runtime).
 *
 * @package HostSherlock\EmailGuardWp
 */

namespace HostSherlock\EmailGuardWp\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Implements email-guard-spec 1.8.0. Local checks run first and cost
 * nothing. Only addresses that pass them escalate to the Verify API, and
 * only when an api_key is configured. The guard fails open by default: an
 * API outage never blocks a signup.
 */
class Guard {

	const VERSION      = '0.5.0';
	const SPEC_VERSION = '1.8.0';

	/** API host every remote call goes to unless the base_url filter changes it. */
	const DEFAULT_BASE_URL = 'https://api.hostsherlock.com';

	const DEFAULTS = array(
		'api_key'    => null,
		'block_on'   => array( 'invalid', 'disposable', Signal::BLOCKED_DOMAIN ),
		'review_on'  => array(),
		'fail_open'  => true,
		'timeout_ms' => 800,
		'base_url'   => self::DEFAULT_BASE_URL,
	);

	/** @var array Merged configuration (spec section 6.3 plus base_url). */
	private $config;

	/** @var TransportInterface */
	private $transport;

	/** @var DisposableSnapshot */
	private $snapshot;

	/**
	 * @param array                   $config    Keys as in spec section 6.3, plus base_url.
	 * @param TransportInterface|null $transport HTTP transport; defaults to WpTransport.
	 * @param DisposableSnapshot|null $snapshot  Disposable snapshot; defaults to the bundled one.
	 * @throws \InvalidArgumentException On unknown config keys.
	 */
	public function __construct( $config = array(), $transport = null, $snapshot = null ) {
		$unknown = array_diff_key( $config, self::DEFAULTS );
		if ( array() !== $unknown ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- developer-facing construction guard; static message plus config key names, never rendered to a visitor.
			throw new \InvalidArgumentException( 'Unknown config keys: ' . implode( ', ', array_keys( $unknown ) ) );
		}
		if ( isset( $config['api_key'] ) && '' === $config['api_key'] ) {
			// An empty option reads as "", not null. Treating it as a
			// configured key would send a doomed API call per check.
			$config['api_key'] = null;
		}
		$this->config    = array_merge( self::DEFAULTS, $config );
		$this->transport = null !== $transport ? $transport : new \HostSherlock\EmailGuardWp\WpTransport();
		$this->snapshot  = null !== $snapshot ? $snapshot : new DisposableSnapshot();
	}

	/**
	 * The same guard (key, transport, snapshot) with another policy, for a
	 * form that treats some tokens differently from the rest of the site.
	 *
	 * @param string[] $block_on  Tokens that deny.
	 * @param string[] $review_on Tokens that flag.
	 * @return Guard
	 */
	public function with_policy( array $block_on, array $review_on ) {
		$guard = clone $this;

		$guard->config['block_on']  = $block_on;
		$guard->config['review_on'] = $review_on;

		return $guard;
	}

	/**
	 * Check one address and decide what the form should do with it.
	 *
	 * @param string $email Raw form input.
	 * @return Result
	 */
	public function check( $email ) {
		$address = trim( $email, " \t\r\n" );

		// Domain for telemetry (spec section 11): null when there is no @
		// (syntax failed). Reused by the reserved-TLD / disposable checks.
		$at_position = strrpos( $address, '@' );
		$domain      = false !== $at_position ? strtolower( substr( $address, $at_position + 1 ) ) : null;
		if ( '' === $domain ) {
			$domain = null;
		}

		$verdict = null;
		$reasons = array();

		if ( ! SyntaxChecker::is_valid( $address ) ) {
			$verdict = Verdict::INVALID;
			$reasons = array( Reason::BAD_SYNTAX );
		} elseif ( null !== $domain ) {
			if ( ReservedTld::is_reserved( $domain ) ) {
				$verdict = Verdict::INVALID;
				$reasons = array( Reason::RESERVED_TLD );
			} elseif ( $this->snapshot_says_disposable( $domain ) ) {
				$verdict = Verdict::DISPOSABLE;
				$reasons = array( Reason::DISPOSABLE_PROVIDER );
			}
		}

		$degraded        = false;
		$api_called      = false;
		$api_response    = null;
		$payment_refusal = null;
		// Signals (spec 6.5): boolean response properties that overlay the
		// verdict. Only the remote check can set them; a local verdict or a
		// degraded check leaves every signal false. Keyed by signal name, in
		// the spec-table order Signal::FIELDS carries.
		$signals        = array_fill_keys( Signal::names(), false );
		$signal_details = array_fill_keys( Signal::names(), null );

		if ( null === $verdict && null !== $this->config['api_key'] ) {
			$api_called = true;
			try {
				$api_response = $this->call_api( $address );
				if ( ( isset( $api_response['degraded'] ) ? $api_response['degraded'] : null ) === true ) {
					// Server-signalled degrade (spec 5.2, since 1.7.0): the API
					// answered but deliberately did not check, e.g. a used-up
					// monthly quota. No other body field feeds the result, so
					// result, reason and every signal stay unread and the
					// signals keep their false default.
					$verdict  = Verdict::UNKNOWN;
					$reasons  = self::server_degrade_reasons( $api_response );
					$degraded = true;
				} else {
					$verdict = Verdict::from_api( isset( $api_response['result'] ) ? $api_response['result'] : null );
					$reason  = isset( $api_response['reason'] ) ? $api_response['reason'] : null;
					if ( is_string( $reason ) && '' !== $reason ) {
						$reasons[] = $reason;
					}
					list( $signals, $signal_details ) = self::read_signals( $api_response );
				}
			} catch ( TransportException $exception ) {
				$verdict = Verdict::UNKNOWN;
				// api_unavailable is the stable umbrella for any degraded
				// check caused by a transport failure (spec 5.2); a
				// server-signalled degrade above does not carry it. The
				// attributed cause rides after it so telemetry can separate a
				// slow API from an errored one.
				$reasons  = array( Reason::API_UNAVAILABLE );
				$granular = self::degraded_reason( $exception );
				if ( null !== $granular ) {
					$reasons[] = $granular;
				}
				$degraded = true;
				if ( 402 === $exception->status_code ) {
					$payment_refusal = null !== $exception->error_code ? $exception->error_code : Result::PAYMENT_REQUIRED;
				}
			}
		}

		if ( null === $verdict ) {
			$verdict = Verdict::UNKNOWN;
		}

		// An active signal (true AND listed in block_on/review_on) appends
		// its reason so telemetry can attribute the decision, even when a
		// verdict independently produced the same action (spec 6.5). A
		// signal's reason is its name, appended in Signal::FIELDS order,
		// which the vectors compare as a sequence.
		foreach ( $signals as $name => $is_set ) {
			if ( $is_set && $this->signal_listed( $name ) ) {
				$reasons[] = $name;
			}
		}

		return new Result(
			$verdict,
			$this->resolve_action( $verdict, $degraded, $signals ),
			$reasons,
			$degraded,
			$api_called,
			$api_response,
			$signals[ Signal::RELAY ],
			$signal_details[ Signal::RELAY ],
			$domain,
			$signals[ Signal::SPAM_TRAP ],
			$signal_details[ Signal::SPAM_TRAP ],
			$payment_refusal,
			$signals[ Signal::BLOCKED_DOMAIN ],
			$signal_details[ Signal::BLOCKED_DOMAIN ],
			$signals[ Signal::FREE_EMAIL ],
			$signals[ Signal::PARKED ]
		);
	}

	/**
	 * A broken bundled snapshot must not take the form down: the guard's
	 * whole promise is that it never blocks or breaks a signup because of
	 * its own infrastructure. Skip the check, warn, let syntax,
	 * reserved-TLD and the API keep working.
	 *
	 * @param string $domain Lowercased domain part.
	 * @return bool
	 */
	private function snapshot_says_disposable( $domain ) {
		try {
			return $this->snapshot->is_disposable( $domain );
		} catch ( SnapshotException $exception ) {
			trigger_error( 'email-guard: disposable check skipped: ' . esc_html( $exception->getMessage() ), E_USER_WARNING ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error -- deliberate: a broken snapshot is a packaging defect worth surfacing.

			return false;
		}
	}

	/**
	 * @param string $address Trimmed address.
	 * @return array Decoded API response.
	 * @throws TransportException On any failure that makes the check degraded.
	 */
	private function call_api( $address ) {
		$response = $this->transport->post(
			rtrim( $this->config['base_url'], '/' ) . '/v1/verify/single',
			array(
				'X-API-Key'    => (string) $this->config['api_key'],
				'Content-Type' => 'application/json',
				'Accept'       => 'application/json',
			),
			(string) wp_json_encode( array( 'email' => $address ) ),
			(int) $this->config['timeout_ms']
		);

		// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- internal TransportException, caught by the guard's fail-open path, never rendered to a visitor.
		if ( $response->status_code < 200 || $response->status_code >= 300 ) {
			throw new TransportException(
				'Verify API answered HTTP ' . $response->status_code,
				TransportException::KIND_HTTP,
				$response->status_code,
				null,
				self::error_code( $response->body )
			);
		}
		$data = json_decode( $response->body, true );
		if ( ! is_array( $data ) ) {
			throw new TransportException(
				'Verify API answered with a non-JSON body',
				TransportException::KIND_BAD_RESPONSE
			);
		}

		// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		return $data;
	}

	/**
	 * The code of an API error body, `{"error": {"code": "...", ...}}`.
	 *
	 * @param string $body Raw response body.
	 * @return string|null Null when the body carries none.
	 */
	private static function error_code( $body ) {
		$data = json_decode( $body, true );
		$code = is_array( $data ) && isset( $data['error']['code'] ) ? $data['error']['code'] : null;

		return is_string( $code ) && '' !== $code ? $code : null;
	}

	/**
	 * Maps a transport failure to its granular degraded reason (spec 5.2),
	 * or null when the cause cannot be attributed.
	 *
	 * @param TransportException $exception The transport failure.
	 * @return string|null
	 */
	private static function degraded_reason( TransportException $exception ) {
		switch ( $exception->kind ) {
			case TransportException::KIND_TIMEOUT:
				return Reason::API_TIMEOUT;
			case TransportException::KIND_CONNECTION:
				return Reason::API_UNREACHABLE;
			case TransportException::KIND_BAD_RESPONSE:
				return Reason::API_BAD_RESPONSE;
			case TransportException::KIND_HTTP:
				if ( null === $exception->status_code ) {
					return null;
				}
				if ( $exception->status_code >= 500 ) {
					return Reason::API_HTTP_5XX;
				}
				if ( $exception->status_code >= 400 ) {
					return Reason::API_HTTP_4XX;
				}
				return null;
			default:
				return null;
		}
	}

	/**
	 * The reasons of a server-signalled degrade (spec 5.2): the strings of
	 * the body's `decision.reasons`, verbatim and in order, with any
	 * non-string entry skipped. A missing or malformed list yields no
	 * reasons, and the degraded flag alone carries the state.
	 *
	 * This is the one place the guard reads the response's `decision`
	 * object, and only on a `degraded: true` body (spec 5.1): the reasons
	 * label the result, the action still comes from fail_open alone.
	 *
	 * @param array $response Decoded API response.
	 * @return string[]
	 */
	private static function server_degrade_reasons( array $response ) {
		$decision = isset( $response['decision'] ) ? $response['decision'] : null;
		$listed   = is_array( $decision ) && isset( $decision['reasons'] ) ? $decision['reasons'] : null;
		if ( ! is_array( $listed ) ) {
			return array();
		}

		return array_values( array_filter( $listed, 'is_string' ) );
	}

	/**
	 * Reads every signal (spec 6.5) out of one API response.
	 *
	 * A signal is true only on a literal boolean true, so a missing field, a
	 * null (`free_email: null` is a domain not classified yet), or a truthy
	 * string never fires it. The detail field is kept only
	 * when its signal is true and it is a non-empty string.
	 *
	 * @param array $response Decoded API response.
	 * @return array Two maps keyed by signal name: signals (bool), details (string|null).
	 */
	private static function read_signals( array $response ) {
		$signals = array();
		$details = array();
		foreach ( Signal::FIELDS as $name => $fields ) {
			list( $source_field, $detail_field ) = $fields;

			$signals[ $name ] = self::read_field( $response, $source_field ) === true;
			$detail           = null !== $detail_field ? self::read_field( $response, $detail_field ) : null;
			$details[ $name ] = $signals[ $name ] && is_string( $detail ) && '' !== $detail ? $detail : null;
		}

		return array( $signals, $details );
	}

	/**
	 * One response field by its Signal::FIELDS name, where a dot reaches into
	 * a nested object.
	 *
	 * @param array  $response Decoded API response.
	 * @param string $field    Field name, for example `domain.blocked`.
	 * @return mixed Null when any step is missing or not an object.
	 */
	private static function read_field( array $response, $field ) {
		$value = $response;
		foreach ( explode( '.', $field ) as $key ) {
			if ( ! is_array( $value ) || ! isset( $value[ $key ] ) ) {
				return null;
			}
			$value = $value[ $key ];
		}

		return $value;
	}

	/**
	 * Action resolution per spec section 6.4.
	 *
	 * @param string $verdict  Verdict constant.
	 * @param bool   $degraded Whether the check degraded.
	 * @param array  $signals  Every known signal name => true when the response set it.
	 * @return string Action constant.
	 */
	private function resolve_action( $verdict, $degraded, array $signals ) {
		if ( $degraded ) {
			// Degradation bypasses block_on/review_on entirely (spec 6.4):
			// blocking "unknown" is a statement about answered unknowns, not
			// about outages or a used-up quota. fail_open alone decides here.
			// Signals never fire on a degraded check (all false).
			return $this->config['fail_open'] ? Action::ALLOW : Action::DENY;
		}
		// A verdict OR any signal the response set can deny; deny beats
		// review, and two active signals still produce one action.
		if ( self::policy_matches( $verdict, $signals, $this->config['block_on'] ) ) {
			return Action::DENY;
		}
		if ( self::policy_matches( $verdict, $signals, $this->config['review_on'] ) ) {
			return Action::REVIEW;
		}

		return Action::ALLOW;
	}

	/**
	 * True when one policy list (block_on or review_on) names the verdict or
	 * a signal the response set. An unknown token matches nothing and is not
	 * an error (spec 6.3).
	 *
	 * @param string   $verdict Verdict constant.
	 * @param array    $signals Signal name => bool.
	 * @param string[] $policy  block_on or review_on.
	 * @return bool
	 */
	private static function policy_matches( $verdict, array $signals, array $policy ) {
		if ( in_array( $verdict, $policy, true ) ) {
			return true;
		}
		foreach ( $signals as $name => $is_set ) {
			if ( $is_set && in_array( $name, $policy, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * True when the named signal (spec 6.5) appears in block_on or review_on.
	 *
	 * @param string $signal Signal name.
	 * @return bool
	 */
	private function signal_listed( $signal ) {
		return in_array( $signal, $this->config['block_on'], true )
			|| in_array( $signal, $this->config['review_on'], true );
	}
}
