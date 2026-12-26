<?php
/**
 * The local "did you mean": which domains count as a typo of which provider.
 */

namespace HostSherlock\EmailGuardWp\Tests;

use HostSherlock\EmailGuardWp\ProviderTypo;
use PHPUnit\Framework\TestCase;

final class ProviderTypoTest extends TestCase {

	/**
	 * @return array<string, array{0: string, 1: string|null}>
	 */
	public static function domains(): array {
		return array(
			'swapped letters'                => array( 'gmial.com', 'gmail.com' ),
			'last two letters swapped'       => array( 'yandex.ur', 'yandex.ru' ),
			'missing letter'                 => array( 'gmai.com', 'gmail.com' ),
			'missing last letter'            => array( 'comcast.ne', 'comcast.net' ),
			'missing first letter'           => array( 'cloud.com', null ),
			'extra letter'                   => array( 'outloook.com', 'outlook.com' ),
			'extra first letter'             => array( 'xgmail.com', 'gmail.com' ),
			'extra last letter'              => array( 'yahoo.comm', 'yahoo.com' ),
			'key beside'                     => array( 'gnail.com', 'gmail.com' ),
			'key beside, QWERTZ only'        => array( 'hozmail.com', 'hotmail.com' ),
			'key above right'                => array( 'gmaip.com', 'gmail.com' ),
			'key below left'                 => array( 'gmajl.com', 'gmail.com' ),
			'key above left is no neighbour' => array( 'gmaii.com', null ),
			'distant key'                    => array( 'email.com', null ),
			'digit for a letter'             => array( 'gma1l.com', null ),
			'two slips'                      => array( 'gmiall.com', null ),
			'two letters replaced'           => array( 'gnaul.com', null ),
			'final label twice'              => array( 'gmail.com.com', 'gmail.com' ),
			'final label twice, short label' => array( 'web.de.de', 'web.de' ),
			'short label is not compared'    => array( 'wen.de', null ),
			'the provider itself'            => array( 'gmail.com', null ),
			'a provider near another one'    => array( 'y7mail.com', null ),
			'a mail domain of its own'       => array( 'xmail.com', null ),
			'unrelated domain'               => array( 'mailinator.com', null ),
		);
	}

	/**
	 * @dataProvider domains
	 */
	public function testFindsTheProviderOneSlipAway( string $domain, ?string $provider ): void {
		$this->assertSame( null === $provider ? null : 'jane@' . $provider, ProviderTypo::correct_address( 'jane@' . $domain ) );
	}

	public function testKeepsTheLocalPartAsTyped(): void {
		$this->assertSame( 'Jane.Doe+Shop@gmail.com', ProviderTypo::correct_address( 'Jane.Doe+Shop@GMIAL.com' ) );
	}

	public function testAnInputWithoutADomainHasNoSuggestion(): void {
		$this->assertNull( ProviderTypo::correct_address( 'gmial.com' ) );
	}
}
