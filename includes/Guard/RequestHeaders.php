<?php
/**
 * Request headers of the HostSherlock API.
 *
 * @package HostSherlock\EmailGuardWp
 */

namespace HostSherlock\EmailGuardWp\Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The headers that say who is asking. Every call to the API builds them here,
 * so none can leave out the client account and book on the agency's own.
 */
class RequestHeaders {

	/** Error codes the API refuses a client ID with. The key itself was accepted by then. */
	const CODE_CLIENT_NOT_FOUND   = 'client_not_found';
	const CODE_CLIENT_NOT_ALLOWED = 'client_id_not_allowed';

	/**
	 * @param string      $api_key   API key.
	 * @param string|null $client_id Client account a provider key works in. Null or '' sends no header: the API refuses an empty one.
	 * @return array Header name => value map.
	 */
	public static function build( $api_key, $client_id = null ) {
		$headers = array(
			'X-API-Key' => (string) $api_key,
			'Accept'    => 'application/json',
		);
		if ( null !== $client_id && '' !== $client_id ) {
			$headers['X-Client-Id'] = (string) $client_id;
		}

		return $headers;
	}

	/**
	 * The same for a request with a JSON body.
	 *
	 * @param string      $api_key   API key.
	 * @param string|null $client_id Client account a provider key works in, see build().
	 * @return array Header name => value map.
	 */
	public static function build_json( $api_key, $client_id = null ) {
		return array_merge( self::build( $api_key, $client_id ), array( 'Content-Type' => 'application/json' ) );
	}
}
