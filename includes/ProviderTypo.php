<?php
/**
 * Finds the mail provider a mistyped domain was meant to be.
 *
 * @package HostSherlock\EmailGuardWp
 */

namespace HostSherlock\EmailGuardWp;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Many typos of large providers (gmial.com) are on the bundled disposable
 * list, so the plugin blocks them without asking the API and has no
 * suggestion from it. This finds one locally, for the message only.
 *
 * Rule and provider list are taken from the HostSherlock Verify API. Ask it
 * only about domains that are blocked already: a real domain can be one slip
 * away from a provider too.
 */
final class ProviderTypo {

	/** Shortest first label (the "gmail" of gmail.com) that is compared letter by letter. */
	const MIN_LABEL_LENGTH = 5;

	/** In order of preference: the first provider that matches wins. */
	const PROVIDERS = array(
		'gmail.com',
		'googlemail.com',
		'yahoo.com',
		'yahoo.co.uk',
		'yahoo.co.in',
		'ymail.com',
		'y7mail.com',
		'rocketmail.com',
		'hotmail.com',
		'hotmail.co.uk',
		'outlook.com',
		'live.com',
		'msn.com',
		'icloud.com',
		'me.com',
		'mac.com',
		'aol.com',
		'proton.me',
		'protonmail.com',
		'pm.me',
		'zoho.com',
		'gmx.com',
		'mail.com',
		'fastmail.com',
		'hey.com',
		'tutanota.com',
		'yandex.com',
		'yandex.ru',
		'mail.ru',
		'web.de',
		'gmx.de',
		'gmx.net',
		'gmx.at',
		'gmx.ch',
		't-online.de',
		'freenet.de',
		'arcor.de',
		'online.de',
		'posteo.de',
		'mailbox.org',
		'bluewin.ch',
		'kabelmail.de',
		'aon.at',
		'chello.at',
		'orange.fr',
		'wanadoo.fr',
		'free.fr',
		'laposte.net',
		'sfr.fr',
		'libero.it',
		'virgilio.it',
		'tiscali.it',
		'terra.com.br',
		'uol.com.br',
		'bol.com.br',
		'naver.com',
		'qq.com',
		'163.com',
		'126.com',
		'sina.com',
		'comcast.net',
		'verizon.net',
		'att.net',
		'sbcglobal.net',
		'btinternet.com',
		'sky.com',
		'rogers.com',
		'shaw.ca',
		'bigpond.com',
		'optusnet.com.au',
	);

	/** Mail domains of their own that are one slip away from a provider. */
	const NOT_TYPOS = array( 'mymail.com', 'xmail.com' );

	/** Letter rows of a QWERTY and a QWERTZ keyboard, top to bottom. */
	const KEYBOARDS = array(
		array( 'qwertyuiop', 'asdfghjkl', 'zxcvbnm' ),
		array( 'qwertzuiop', 'asdfghjkl', 'yxcvbnm' ),
	);

	/**
	 * The address with its domain corrected to the provider.
	 *
	 * @param string $email Address as typed.
	 * @return string|null Null when the domain is no provider typo.
	 */
	public static function correct_address( $email ) {
		$at_position = strrpos( $email, '@' );
		if ( false === $at_position ) {
			return null;
		}
		$provider = self::provider_for( strtolower( substr( $email, $at_position + 1 ) ) );

		return null === $provider ? null : substr( $email, 0, $at_position + 1 ) . $provider;
	}

	/**
	 * @param string $domain Lowercased domain.
	 * @return string|null The provider the domain is one typing slip away from.
	 */
	private static function provider_for( $domain ) {
		if ( in_array( $domain, self::PROVIDERS, true ) || in_array( $domain, self::NOT_TYPOS, true ) ) {
			return null;
		}

		foreach ( self::PROVIDERS as $provider ) {
			// The final label typed twice: gmail.com.com.
			if ( $provider . strrchr( $provider, '.' ) === $domain ) {
				return $provider;
			}
			if ( strcspn( $provider, '.' ) >= self::MIN_LABEL_LENGTH && self::is_one_slip_apart( $domain, $provider ) ) {
				return $provider;
			}
		}

		return null;
	}

	/**
	 * One letter missing (not the first), one extra, two neighbours swapped,
	 * or one replaced by a key next to it.
	 *
	 * @param string $typed  Domain as typed.
	 * @param string $target Provider domain.
	 * @return bool
	 */
	private static function is_one_slip_apart( $typed, $target ) {
		$typed_length  = strlen( $typed );
		$target_length = strlen( $target );

		// Position of the first difference; XOR yields "\0" where both agree.
		$at = strspn( $typed ^ $target, "\0" );

		if ( $typed_length === $target_length + 1 ) {
			return substr( $typed, $at + 1 ) === substr( $target, $at );
		}
		if ( $typed_length + 1 === $target_length ) {
			return $at > 0 && substr( $target, $at + 1 ) === substr( $typed, $at );
		}
		if ( $typed_length !== $target_length || $at === $typed_length ) {
			return false;
		}
		if ( substr( $typed, $at + 1 ) === substr( $target, $at + 1 ) ) {
			return self::are_neighbour_keys( $typed[ $at ], $target[ $at ] );
		}

		return $typed[ $at ] === $target[ $at + 1 ]
			&& $typed[ $at + 1 ] === $target[ $at ]
			&& substr( $typed, $at + 2 ) === substr( $target, $at + 2 );
	}

	/**
	 * @param string $a One character.
	 * @param string $b Another character.
	 * @return bool
	 */
	private static function are_neighbour_keys( $a, $b ) {
		foreach ( self::KEYBOARDS as $rows ) {
			$key_a = self::key_position( $rows, $a );
			$key_b = self::key_position( $rows, $b );
			if ( null === $key_a || null === $key_b ) {
				continue;
			}
			$down  = $key_b[0] - $key_a[0];
			$right = $key_b[1] - $key_a[1];
			// Rows are staggered: below a key sit the one in its column and
			// the one to the left, above it the one in its column and the one
			// to the right.
			if ( ( 0 === $down && 1 === abs( $right ) )
				|| ( 1 === abs( $down ) && ( 0 === $right || -$down === $right ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param string[] $rows Letter rows of one keyboard.
	 * @param string   $key  One character.
	 * @return int[]|null Row and column, null for a key that is no letter.
	 */
	private static function key_position( array $rows, $key ) {
		foreach ( $rows as $row => $letters ) {
			$column = strpos( $letters, $key );
			if ( false !== $column ) {
				return array( $row, $column );
			}
		}

		return null;
	}

	/**
	 * Static members only, never instantiated.
	 */
	private function __construct() {
	}
}
