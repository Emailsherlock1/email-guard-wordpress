<?php
/**
 * What the "Your domain" tab says when the API refuses.
 *
 * @package HostSherlock\EmailGuardWp
 */

namespace HostSherlock\EmailGuardWp\Admin;

use HostSherlock\EmailGuardWp\Guard\RequestHeaders;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One message and one link per gate of the domain endpoints. Where the API's
 * own sentence carries what the admin needs (the number of slots, the name of
 * the mail provider), it is shown as it came.
 */
class ApiRefusal {

	const DASHBOARD_URL = 'https://www.hostsherlock.com/admin/my';

	/**
	 * @param array  $error  Error from DomainMonitor (status, code, message, required_scope).
	 * @param string $domain The domain asked about.
	 * @return array{text: string, link: string, url: string} `link` and `url` are '' when the dashboard cannot help.
	 */
	public static function explain( array $error, $domain ) {
		if ( '' !== $error['required_scope'] ) {
			return self::message(
				__( 'This key cannot monitor domains. A Guard key only checks form addresses unless "Allow domain monitoring" was ticked when it was created, and that cannot be added later. Create a new Guard key with it ticked, then enter it under Settings.', 'hostsherlock-email-guard' ),
				__( 'Create a Guard key', 'hostsherlock-email-guard' ),
				'/guard/properties'
			);
		}

		$client_id_text = self::client_id_text( $error['code'] );
		if ( null !== $client_id_text ) {
			return self::message( $client_id_text, __( 'Open HostSherlock', 'hostsherlock-email-guard' ) );
		}

		switch ( $error['code'] ) {
			case 'watch_limit_reached':
				return self::message(
					self::api_sentence( $error, __( 'Your HostSherlock plan has no free slot for another watched domain.', 'hostsherlock-email-guard' ) ),
					__( 'See the plans', 'hostsherlock-email-guard' ),
					'/monitoring/plans'
				);
			case 'freemail_domain':
				return self::message(
					self::api_sentence( $error, __( 'This domain belongs to a mail provider, and only the provider can publish its DNS records.', 'hostsherlock-email-guard' ) ),
					__( 'Open HostSherlock', 'hostsherlock-email-guard' ),
					'/monitoring'
				);
			case 'report_owner_required':
				return self::message(
					/* translators: %s: domain name. */
					sprintf( __( 'Only the account whose report address is in the DMARC record of %s can read its reports, and your address was not found there. Check the record again.', 'hostsherlock-email-guard' ), $domain ),
					__( 'Open the DMARC setup', 'hostsherlock-email-guard' ),
					'/dmarc'
				);
			case 'check_limit_reached':
				return self::message( __( 'Your HostSherlock account has used its DNS checks for this hour. Try again later.', 'hostsherlock-email-guard' ) );
		}

		switch ( $error['status'] ) {
			case 0:
				return self::message(
					/* translators: %s: transport error detail. */
					sprintf( __( 'Could not reach the API: %s', 'hostsherlock-email-guard' ), $error['message'] )
				);
			case 401:
				return self::message(
					__( 'The API rejected this key. Check it in your HostSherlock dashboard.', 'hostsherlock-email-guard' ),
					__( 'Open your API keys', 'hostsherlock-email-guard' ),
					'/api/keys'
				);
			case 403:
				return self::message(
					self::api_sentence( $error, __( 'Your HostSherlock account cannot monitor domains right now.', 'hostsherlock-email-guard' ) ),
					__( 'Open HostSherlock', 'hostsherlock-email-guard' ),
					'/monitoring'
				);
			case 404:
				return self::message(
					/* translators: %s: domain name. */
					sprintf( __( 'Your HostSherlock account does not watch %s anymore. Start monitoring again to see its changes.', 'hostsherlock-email-guard' ), $domain ),
					__( 'Open HostSherlock', 'hostsherlock-email-guard' ),
					'/monitoring'
				);
			case 422:
				return self::message(
					/* translators: %s: domain name. */
					self::api_sentence( $error, sprintf( __( 'HostSherlock does not accept %s as a domain.', 'hostsherlock-email-guard' ), $domain ) )
				);
			case 429:
				return self::message( __( 'This key sent more requests than HostSherlock allows per minute. Try again in a minute.', 'hostsherlock-email-guard' ) );
			case 200:
				return self::message( __( 'The API answered in a form this version of the plugin cannot read. Check for a plugin update.', 'hostsherlock-email-guard' ) );
			default:
				return self::message(
					/* translators: %d: HTTP status code. */
					sprintf( __( 'Unexpected answer from the API: HTTP %d.', 'hostsherlock-email-guard' ), $error['status'] )
				);
		}
	}

	/**
	 * What to do about a refused client ID. The API looks at it only after it
	 * accepted the key, so both texts can say the key is valid.
	 *
	 * @param string|null $code Error code of the API.
	 * @return string|null Null when the code is not about the client ID.
	 */
	public static function client_id_text( $code ) {
		switch ( $code ) {
			case RequestHeaders::CODE_CLIENT_NOT_FOUND:
				return __( 'The key is valid, but the client ID was rejected: this key reaches no client with that ID. Copy the ID from the customer list in your HostSherlock dashboard. A paused client cannot be reached either.', 'hostsherlock-email-guard' );
			case RequestHeaders::CODE_CLIENT_NOT_ALLOWED:
				return __( 'The key is valid, but the client ID was rejected: only a key of an agency (provider) account can work in a client. Enter such a key, or leave the client ID empty.', 'hostsherlock-email-guard' );
			default:
				return null;
		}
	}

	/**
	 * @param array  $error    Error from DomainMonitor.
	 * @param string $fallback Text for an answer without a sentence.
	 * @return string
	 */
	private static function api_sentence( array $error, $fallback ) {
		return '' !== $error['message'] ? $error['message'] : $fallback;
	}

	/**
	 * @param string $text Message for the admin.
	 * @param string $link Link text, '' for none.
	 * @param string $path Path below the dashboard.
	 * @return array{text: string, link: string, url: string}
	 */
	private static function message( $text, $link = '', $path = '' ) {
		return array(
			'text' => $text,
			'link' => $link,
			'url'  => '' !== $link ? self::DASHBOARD_URL . $path : '',
		);
	}
}
