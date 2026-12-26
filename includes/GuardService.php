<?php
/**
 * The glue between form adapters and the guard engine.
 *
 * @package HostSherlock\EmailGuardWp
 */

namespace HostSherlock\EmailGuardWp;

use HostSherlock\EmailGuardWp\Guard\Guard;
use HostSherlock\EmailGuardWp\Guard\Reporter;
use HostSherlock\EmailGuardWp\Guard\Result;
use HostSherlock\EmailGuardWp\Guard\Signal;
use HostSherlock\EmailGuardWp\Guard\Verdict;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One entry point for every adapter: check() runs the guard, writes the
 * local decision log, remembers whether the API refused the key for lack of
 * credits, queues the telemetry event (sent only when the site owner turned
 * decision events on), fires the decision action for integrators, and maps
 * the spec action (allow / deny / review) onto what a WordPress form can do
 * (pass / reject with message / pass but flag).
 */
class GuardService {

	/** @var Settings */
	private $settings;

	/** @var DecisionLog */
	private $log;

	/** @var KeyStatus */
	private $key_status;

	/** @var Guard|null Lazily built from settings. */
	private $guard;

	/** @var Reporter|null Lazily built from settings. */
	private $reporter;

	/**
	 * Guard results of this request, keyed by the form's free-mail action and
	 * the trimmed address.
	 *
	 * @var array<string, Result>
	 */
	private $results = array();

	/**
	 * @param Settings         $settings Plugin settings.
	 * @param DecisionLog|null $log      Decision log; built from settings when omitted.
	 * @param Guard|null       $guard    Guard engine override (tests).
	 * @param Reporter|null    $reporter Telemetry reporter override (tests).
	 */
	public function __construct( Settings $settings, $log = null, $guard = null, $reporter = null ) {
		$this->settings = $settings;
		$this->log      = null !== $log ? $log : new DecisionLog( $settings );
		$this->guard    = $guard;
		$this->reporter = $reporter;

		$this->key_status = new KeyStatus( $settings );
	}

	/**
	 * Check one address on behalf of a form adapter.
	 *
	 * @param string          $email        Raw form input.
	 * @param string          $form_id      Adapter id, for the log and per-form policy.
	 * @param int|string|null $host_form_id The form plugin's own id of the submitted form, where the adapter knows it.
	 * @return Decision
	 */
	public function check( $email, $form_id, $host_form_id = null ) {
		$email = is_string( $email ) ? trim( $email ) : '';
		if ( '' === $email ) {
			// Nothing to check. Required-field validation is the form's job.
			return new Decision( null, false, false );
		}

		// One address, one API call and one logged decision per request:
		// WooCommerce checkout with account creation checks the same address
		// on two hooks. Free mail is the one token set per form, so two forms
		// share a result only when they treat it alike.
		$key = $this->settings->free_email_action( $form_id ) . ':' . $email;
		if ( isset( $this->results[ $key ] ) ) {
			$result = $this->results[ $key ];
		} else {
			$guard                 = $this->guard()->with_policy( $this->settings->block_on( $form_id ), $this->settings->review_on( $form_id ) );
			$result                = $guard->check( $email );
			$this->results[ $key ] = $result;

			$this->log->add( $form_id, $result );
			$this->key_status->record_check( $result );
			$this->reporter()->record( $result );
			$this->fire_decision_action( $result, $form_id, $host_form_id );
		}

		$denied  = $result->is_denied();
		$flagged = $result->needs_review();

		$message = '';
		if ( $denied ) {
			/**
			 * Filter the visitor-facing message for a denied address.
			 *
			 * @param string                                $message Message from settings, followed by a typo
			 *                                                       suggestion when there is one. The suggested
			 *                                                       address is HTML-escaped.
			 * @param \HostSherlock\EmailGuardWp\Guard\Result $result  The guard decision.
			 * @param string                                $form_id Adapter id.
			 */
			$message = apply_filters(
				'hostsherlock_email_guard_denied_message',
				$this->with_suggestion( $this->settings->blocked_message( $this->denied_for_free_email_only( $result ) ), $result, $email ),
				$result,
				$form_id
			);
		}

		return new Decision( $result, $denied, $flagged, $message );
	}

	/**
	 * Append a "did you mean" address to the message. It is looked up here, not
	 * in the guard, so it is no input of the decision.
	 *
	 * @param string $message Message for the denied address.
	 * @param Result $result  A denied result.
	 * @param string $email   The denied address.
	 * @return string
	 */
	private function with_suggestion( $message, Result $result, $email ) {
		$suggestion = $this->suggestion( $result, $email );
		if ( null === $suggestion ) {
			return $message;
		}

		// Escaped here because several form plugins print the message as HTML.
		return $message . ' ' . sprintf(
			/* translators: %s: suggested email address, for example jane@gmail.com. */
			__( 'Did you mean %s?', 'hostsherlock-email-guard' ),
			esc_html( $suggestion )
		);
	}

	/**
	 * The address the visitor probably meant.
	 *
	 * Where the API was asked, only its answer counts, also when it suggests
	 * nothing; of a degraded answer no other field counts (spec 5.2). Without
	 * an API call only the bundled disposable list is a case for a suggestion:
	 * it holds typos of large providers.
	 *
	 * @param Result $result A denied result.
	 * @param string $email  The denied address.
	 * @return string|null
	 */
	private function suggestion( Result $result, $email ) {
		if ( ! $result->api_called ) {
			return Verdict::DISPOSABLE === $result->verdict ? ProviderTypo::correct_address( $email ) : null;
		}

		$suggestion = isset( $result->api_response['suggested_correction'] ) ? $result->api_response['suggested_correction'] : null;
		if ( $result->degraded || ! is_string( $suggestion ) || '' === trim( $suggestion ) ) {
			return null;
		}

		return trim( $suggestion );
	}

	/**
	 * Whether the free mail setting of the form is all that denied the address.
	 * Its mailbox works then, so "can't receive mail" would be wrong.
	 *
	 * @param Result $result A denied result.
	 * @return bool
	 */
	private function denied_for_free_email_only( Result $result ) {
		$found = array_merge( array( $result->verdict ), $result->reasons );

		return in_array( Signal::FREE_EMAIL, $found, true )
			&& array() === array_intersect( $this->settings->block_on(), $found );
	}

	/**
	 * Tell integrators about a decision. Listeners get arrays, not the Result,
	 * so none of them can change what the form does with the address.
	 *
	 * @param Result          $result       The guard decision.
	 * @param string          $form_id      Adapter id.
	 * @param int|string|null $host_form_id The form plugin's own form id, or null.
	 */
	private function fire_decision_action( Result $result, $form_id, $host_form_id ) {
		$decision = array(
			'action'   => $result->action,
			'verdict'  => $result->verdict,
			'reasons'  => $result->reasons,
			'degraded' => $result->degraded,
			'domain'   => $result->domain,
		);
		$context  = array(
			'adapter' => $form_id,
			'form_id' => is_scalar( $host_form_id ) && '' !== (string) $host_form_id ? (string) $host_form_id : null,
		);

		try {
			/**
			 * Fires after each guard decision, once per checked address and
			 * request: allow, review (flagged) and deny alike. Two forms that
			 * check the same address in one request and treat free mail
			 * differently each get their own decision, and their own call.
			 *
			 * The address is not passed, only its domain: the part before the
			 * @ is personal data. A listener that needs it reads it from the
			 * request itself and is then responsible for where it ends up.
			 *
			 * Listeners run while the visitor waits for the form, so send
			 * slow work (HTTP calls) non-blocking or queue it. An exception
			 * is caught and the form goes on; listeners after the one that
			 * threw are skipped, and with WP_DEBUG on it is written to the
			 * error log.
			 *
			 * @param array $decision {
			 *     The decision.
			 *
			 *     @type string      $action   'allow', 'review' or 'deny'.
			 *     @type string      $verdict  'valid', 'invalid', 'disposable', 'role', 'catch_all' or 'unknown'.
			 *     @type string[]    $reasons  Reason codes, possibly empty.
			 *     @type bool        $degraded Whether the API could not check the address.
			 *     @type string|null $domain   Lowercased domain, null when the input had no usable one.
			 * }
			 * @param array $context {
			 *     Where the address was typed.
			 *
			 *     @type string      $adapter Adapter id, for example 'woocommerce' or 'gravity_forms'.
			 *     @type string|null $form_id The form plugin's own form id; null for surfaces without one.
			 * }
			 */
			do_action( 'hostsherlock_email_guard_decision', $decision, $context );
		} catch ( \Throwable $exception ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( sprintf( 'hostsherlock_email_guard_decision listener threw %s: %s in %s:%d', get_class( $exception ), $exception->getMessage(), $exception->getFile(), $exception->getLine() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- deliberate: only with WP_DEBUG, so the listener's author can find out why it did nothing.
			}
		}
	}

	/**
	 * @return Settings
	 */
	public function settings() {
		return $this->settings;
	}

	/**
	 * @return DecisionLog
	 */
	public function decision_log() {
		return $this->log;
	}

	/**
	 * Ship queued telemetry. Hooked on shutdown; safe to call any time.
	 */
	public function flush_telemetry() {
		$this->reporter()->flush();
	}

	/**
	 * @return Guard
	 */
	private function guard() {
		if ( null === $this->guard ) {
			$this->guard = new Guard( $this->settings->guard_config() );
		}

		return $this->guard;
	}

	/**
	 * @return Reporter
	 */
	private function reporter() {
		if ( null === $this->reporter ) {
			$config         = $this->settings->guard_config();
			$this->reporter = new Reporter(
				$this->settings->events_api_key(),
				$this->settings->site_key(),
				$config['base_url'],
				$config['timeout_ms'],
				null,
				$config['client_id']
			);
		}

		return $this->reporter;
	}
}
