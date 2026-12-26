<?php
/**
 * DMARC setup and change feed for the domain this site runs on.
 *
 * @package HostSherlock\EmailGuardWp
 */

namespace HostSherlock\EmailGuardWp;

use HostSherlock\EmailGuardWp\Guard\RequestHeaders;
use HostSherlock\EmailGuardWp\Guard\ReservedTld;
use HostSherlock\EmailGuardWp\Guard\TransportException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Talks to the HostSherlock domain endpoints and remembers what they said.
 * Nothing here runs on its own: start() and check() answer a button, and
 * changes() and next_steps() read only once monitoring was started.
 *
 * Everything stored carries a hash of the API key and client ID, and the
 * domain it was read for. Reports belong to one HostSherlock account, so an
 * answer read with another key or for another client counts as absent.
 */
class DomainMonitor {

	/** The last answer to start() or check(), and the last refusal. */
	const STATE_OPTION = 'hostsherlock_email_guard_domain';

	const CHANGES_TRANSIENT = 'hostsherlock_email_guard_changes';
	const STEPS_TRANSIENT   = 'hostsherlock_email_guard_next_steps';

	/** Entries and sources kept for display. */
	const MAX_CHANGES = 10;
	const MAX_SOURCES = 5;

	/** Rows asked for per read, the detected technology among them. */
	const CHANGES_PAGE_SIZE = 50;

	/** Timeline tag of rows about detected website technology. */
	const TECHNOLOGY_TAG = 'tech stack';

	/** Start and check look the record up in DNS while we wait. */
	const LOOKUP_TIMEOUT_MS = 20000;
	const READ_TIMEOUT_MS   = 5000;

	/** @var Settings */
	private $settings;

	/**
	 * @param Settings $settings Plugin settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * The host of the site address without a leading "www.".
	 *
	 * @return string '' when the site address has no host.
	 */
	public function site_host() {
		$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );

		return 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : $host;
	}

	/**
	 * The domain the tab works on: the site host unless a filter names another.
	 *
	 * @return string
	 */
	public function domain() {
		/**
		 * Filter the domain the "Your domain" tab works on, for a site whose
		 * mail runs on another domain than its address.
		 *
		 * @param string $host Host of the site address without "www.".
		 */
		return strtolower( trim( (string) apply_filters( 'hostsherlock_email_guard_domain', $this->site_host() ) ) );
	}

	/**
	 * Whether the domain can have a DMARC record at all: not localhost, an IP
	 * address or a reserved name.
	 *
	 * @return bool
	 */
	public function is_public_domain() {
		$domain = $this->domain();

		return false !== strpos( $domain, '.' )
			&& false === filter_var( $domain, FILTER_VALIDATE_IP )
			&& ! ReservedTld::is_reserved( $domain );
	}

	/**
	 * Watch the domain and ask which DMARC record to publish.
	 */
	public function start() {
		$this->ask_for_setup( '/dmarc' );
	}

	/**
	 * Look the DMARC record up again.
	 */
	public function check() {
		$this->ask_for_setup( '/dmarc/check' );
	}

	/**
	 * What start() or check() last answered for the saved key and domain.
	 *
	 * @return array{setup: array|null, checked: int, error: array|null}|null Null before the first start.
	 */
	public function state() {
		$stored = get_option( self::STATE_OPTION, null );

		return $this->is_ours( $stored ) ? $stored : null;
	}

	/**
	 * Whether the account watches the domain, as far as this site knows.
	 *
	 * @return bool
	 */
	public function is_started() {
		$state = $this->state();

		return null !== $state && null !== $state['setup'];
	}

	/**
	 * The latest changes, read at most once an hour.
	 *
	 * @return array{time: int, error: array|null, entries?: array, technology?: int, more?: bool, since?: int|null}|null Null before monitoring was started.
	 */
	public function changes() {
		return $this->read(
			self::CHANGES_TRANSIENT,
			'/changes?limit=' . self::CHANGES_PAGE_SIZE,
			array( self::class, 'reduce_changes' )
		);
	}

	/**
	 * The next DMARC steps, read at most once an hour. The API gives them only
	 * to the account whose address is in the record, so an unconfirmed domain
	 * is not asked for.
	 *
	 * @return array{time: int, error: array|null, step?: array|null, total?: int, sources?: array, more_sources?: int, findings?: string[]}|null Null before the record was confirmed.
	 */
	public function next_steps() {
		$state = $this->state();
		if ( null === $state || null === $state['setup'] || ! $state['setup']['confirmed'] ) {
			return null;
		}

		return $this->read( self::STEPS_TRANSIENT, '/next-steps', array( self::class, 'reduce_steps' ) );
	}

	/**
	 * Run a setup call and store its answer. A refusal keeps the last setup
	 * answer, except when the account does not watch the domain anymore.
	 *
	 * @param string $path Path below /v1/domains/{domain}.
	 */
	private function ask_for_setup( $path ) {
		if ( null === $this->settings->api_key() || ! $this->is_public_domain() ) {
			return;
		}

		$answer = $this->request( 'POST', $path, self::LOOKUP_TIMEOUT_MS );
		$setup  = null === $answer['error'] ? self::reduce_setup( $answer['data'] ) : null;
		if ( null !== $setup ) {
			$this->store_state( $setup, time(), null );
			// Read again on the next view: the record decides who may read what.
			delete_transient( self::CHANGES_TRANSIENT );
			delete_transient( self::STEPS_TRANSIENT );

			return;
		}

		$this->refuse( null !== $answer['error'] ? $answer['error'] : self::unreadable() );
	}

	/**
	 * Keep a refusal beside the last setup answer.
	 *
	 * @param array $error Error from request().
	 */
	private function refuse( array $error ) {
		$state = $this->state();
		$kept  = null !== $state && ! self::is_unwatched( $error );

		$this->store_state( $kept ? $state['setup'] : null, $kept ? $state['checked'] : 0, $error );
	}

	/**
	 * @param array|null $setup   Reduced setup answer.
	 * @param int        $checked When the setup answer was given.
	 * @param array|null $error   Refusal of the last call.
	 */
	private function store_state( $setup, $checked, $error ) {
		update_option(
			self::STATE_OPTION,
			array_merge(
				$this->owner(),
				array(
					'setup'   => $setup,
					'checked' => $checked,
					'error'   => $error,
				)
			),
			false
		);
	}

	/**
	 * A cached read. A refusal is kept for five minutes, so a reload does not
	 * repeat it at once.
	 *
	 * @param string   $transient Cache key.
	 * @param string   $path      Path below /v1/domains/{domain}.
	 * @param callable $reduce    Turns the decoded body into what the tab shows.
	 * @return array|null
	 */
	private function read( $transient, $path, $reduce ) {
		if ( ! $this->is_started() ) {
			return null;
		}
		$stored = get_transient( $transient );
		if ( $this->is_ours( $stored ) ) {
			return $stored;
		}

		$answer = $this->request( 'GET', $path, self::READ_TIMEOUT_MS );
		if ( null !== $answer['error'] && self::is_unwatched( $answer['error'] ) ) {
			$this->refuse( $answer['error'] );

			return null;
		}

		$view = array_merge(
			$this->owner(),
			array(
				'time'  => time(),
				'error' => $answer['error'],
			),
			null === $answer['error'] ? call_user_func( $reduce, $answer['data'] ) : array()
		);
		set_transient( $transient, $view, null === $answer['error'] ? HOUR_IN_SECONDS : 5 * MINUTE_IN_SECONDS );

		return $view;
	}

	/**
	 * @param string $method     GET or POST.
	 * @param string $path       Path below /v1/domains/{domain}.
	 * @param int    $timeout_ms Time budget in milliseconds.
	 * @return array{data: array, error: array|null}
	 */
	private function request( $method, $path, $timeout_ms ) {
		$config    = $this->settings->guard_config();
		$url       = rtrim( $config['base_url'], '/' ) . '/v1/domains/' . rawurlencode( $this->domain() ) . $path;
		$headers   = RequestHeaders::build( $config['api_key'], $config['client_id'] );
		$transport = new WpTransport();

		try {
			$response = 'POST' === $method
				? $transport->post( $url, $headers, '', $timeout_ms )
				: $transport->get( $url, $headers, $timeout_ms );
		} catch ( TransportException $exception ) {
			return array(
				'data'  => array(),
				'error' => self::error( 0, 'unreachable', $exception->getMessage(), '' ),
			);
		}

		$body = json_decode( $response->body, true );
		$body = is_array( $body ) ? $body : array();
		if ( 200 === $response->status_code ) {
			return array(
				'data'  => $body,
				'error' => array() === $body ? self::unreadable() : null,
			);
		}

		$error = isset( $body['error'] ) && is_array( $body['error'] ) ? $body['error'] : array();

		return array(
			'data'  => array(),
			'error' => self::error(
				$response->status_code,
				self::text( $error, 'code' ),
				self::text( $error, 'message' ),
				self::text( $error, 'required_scope' )
			),
		);
	}

	/**
	 * @param int    $status  HTTP status, 0 when no answer came back.
	 * @param string $code    Error code of the API.
	 * @param string $message Error message of the API, or of the transport.
	 * @param string $scope   Scope the key lacks, '' when that is not the reason.
	 * @return array{status: int, code: string, message: string, required_scope: string}
	 */
	private static function error( $status, $code, $message, $scope ) {
		return array(
			'status'         => $status,
			'code'           => $code,
			'message'        => $message,
			'required_scope' => $scope,
		);
	}

	/**
	 * A 404 says the account does not watch the domain, unless it is the client
	 * ID the API did not find: then nothing is known about the domain.
	 *
	 * @param array $error Error from request().
	 * @return bool
	 */
	private static function is_unwatched( array $error ) {
		return 404 === $error['status'] && RequestHeaders::CODE_CLIENT_NOT_FOUND !== $error['code'];
	}

	/**
	 * @return array Error for a 200 whose body is not what the endpoint promises.
	 */
	private static function unreadable() {
		return self::error( 200, 'unreadable', '', '' );
	}

	/**
	 * @param array $data Body of a setup call.
	 * @return array|null Null when the body is not a setup answer.
	 */
	private static function reduce_setup( array $data ) {
		$status = self::text( $data, 'status' );
		if ( '' === $status ) {
			return null;
		}

		$record = null;
		if ( isset( $data['record'] ) && is_array( $data['record'] ) ) {
			$names  = isset( $data['record']['report_authorization_names'] ) && is_array( $data['record']['report_authorization_names'] )
				? $data['record']['report_authorization_names']
				: array();
			$record = array(
				'host'                => self::text( $data['record'], 'host' ),
				'type'                => self::text( $data['record'], 'type' ),
				'value'               => self::text( $data['record'], 'value' ),
				'action'              => self::text( $data['record'], 'action' ),
				'current'             => self::text( $data['record'], 'current' ),
				'authorization_names' => array_values( array_filter( $names, 'is_string' ) ),
			);
		}

		return array(
			'status'    => $status,
			'confirmed' => ! empty( $data['confirmed'] ),
			'record'    => $record,
			'provider'  => isset( $data['dns_provider'] ) && is_array( $data['dns_provider'] ) ? self::text( $data['dns_provider'], 'name' ) : '',
		);
	}

	/**
	 * Rows about detected website technology are counted, not kept: they are
	 * most of a timeline and say nothing about the domain's mail.
	 *
	 * @param array $data Body of GET /v1/domains/{domain}/changes.
	 * @return array{entries: array, technology: int, more: bool, since: int|null}
	 */
	private static function reduce_changes( array $data ) {
		$entries    = array();
		$technology = 0;
		foreach ( self::rows( $data, 'changes' ) as $row ) {
			if ( self::TECHNOLOGY_TAG === self::text( $row, 'tag' ) ) {
				++$technology;
			} elseif ( count( $entries ) < self::MAX_CHANGES ) {
				$entries[] = array(
					'title'       => self::text( $row, 'title' ),
					'description' => self::text( $row, 'description' ),
					'time'        => (int) strtotime( self::text( $row, 'created_at' ) ),
				);
			}
		}
		$since = strtotime( self::text( $data, 'history_from' ) );

		return array(
			'entries'    => $entries,
			'technology' => $technology,
			'more'       => isset( $data['next_offset'] ),
			'since'      => false !== $since ? $since : null,
		);
	}

	/**
	 * @param array $data Body of GET /v1/domains/{domain}/next-steps.
	 * @return array{step: array|null, total: int, sources: array, more_sources: int, findings: string[]}
	 */
	private static function reduce_steps( array $data ) {
		$steps   = isset( $data['ladder'] ) && is_array( $data['ladder'] ) ? self::rows( $data['ladder'], 'steps' ) : array();
		$current = null;
		foreach ( $steps as $index => $step ) {
			if ( 'done' !== self::text( $step, 'state' ) ) {
				$current = array(
					'number'      => $index + 1,
					'label'       => self::text( $step, 'label' ),
					'description' => self::text( $step, 'description' ),
				);
				break;
			}
		}

		$sources = self::rows( $data, 'unaligned_sources' );
		$shown   = array();
		foreach ( array_slice( $sources, 0, self::MAX_SOURCES ) as $source ) {
			$shown[] = array(
				'name'     => self::text( $source, 'name' ),
				'messages' => isset( $source['messages'] ) ? (int) $source['messages'] : 0,
				'aligned'  => isset( $source['aligned_messages'] ) ? (int) $source['aligned_messages'] : 0,
				'fix'      => self::text( $source, 'fix' ),
			);
		}

		$findings = array();
		foreach ( self::rows( $data, 'findings' ) as $finding ) {
			$findings[] = self::text( $finding, 'label' );
		}

		return array(
			'step'         => $current,
			'total'        => count( $steps ),
			'sources'      => $shown,
			'more_sources' => count( $sources ) - count( $shown ),
			'findings'     => array_values( array_filter( $findings ) ),
		);
	}

	/**
	 * @param array  $data Decoded JSON object.
	 * @param string $key  Key of a list of objects.
	 * @return array[] The objects of the list, renumbered.
	 */
	private static function rows( array $data, $key ) {
		return isset( $data[ $key ] ) && is_array( $data[ $key ] ) ? array_values( array_filter( $data[ $key ], 'is_array' ) ) : array();
	}

	/**
	 * One string of an answer, without control characters. Not
	 * sanitize_text_field(): that drops percent-encoded characters, which a
	 * DNS record may carry. The tab escapes on output.
	 *
	 * @param array  $data Decoded JSON object.
	 * @param string $key  Key of the string.
	 * @return string '' when absent or not a string.
	 */
	private static function text( array $data, $key ) {
		return isset( $data[ $key ] ) && is_string( $data[ $key ] )
			? trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $data[ $key ] ) )
			: '';
	}

	/**
	 * @return array{key: string, domain: string} Whom a stored answer belongs to.
	 */
	private function owner() {
		return array(
			'key'    => KeyStatus::fingerprint( (string) $this->settings->api_key(), $this->settings->client_id() ),
			'domain' => $this->domain(),
		);
	}

	/**
	 * @param mixed $stored A stored answer.
	 * @return bool Whether it was read with the saved key for this domain.
	 */
	private function is_ours( $stored ) {
		return null !== $this->settings->api_key()
			&& is_array( $stored )
			&& isset( $stored['key'], $stored['domain'] )
			&& $this->owner() === array(
				'key'    => $stored['key'],
				'domain' => $stored['domain'],
			);
	}
}
