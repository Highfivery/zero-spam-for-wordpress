<?php
/**
 * Tests for Utilities::is_email().
 *
 * @package ZeroSpam\Tests
 */

declare( strict_types=1 );

use ZeroSpam\Core\Utilities;
use ZeroSpam\Tests\Stubs;
use ZeroSpam\Tests\TestCase;

/**
 * An address is valid when its domain can receive email.
 *
 * @covers \ZeroSpam\Core\Utilities::is_email
 */
class Test_Utilities_Is_Email extends TestCase {

	/**
	 * DNS answers and whether the address is valid.
	 *
	 * @return array<string, array{bool, bool, bool, bool}>
	 */
	public static function domains(): array {
		return array(
			'mail server'                => array( true, false, false, true ),
			// Regression: both address types were required without a mail server.
			'IPv4 only'                  => array( false, true, false, true ),
			'IPv6 only'                  => array( false, false, true, true ),
			'both addresses'             => array( false, true, true, true ),
			'domain that does not exist' => array( false, false, false, false ),
		);
	}

	/**
	 * A mail server or either kind of address is enough.
	 *
	 * @dataProvider domains
	 *
	 * @param bool $mx       Has a mail server.
	 * @param bool $a        Has an IPv4 address.
	 * @param bool $aaaa     Has an IPv6 address.
	 * @param bool $expected Whether the address is valid.
	 */
	public function test_domain_records( bool $mx, bool $a, bool $aaaa, bool $expected ): void {
		Stubs::$dns_checks = array(
			'mail.test|MX'   => $mx,
			'mail.test|A'    => $a,
			'mail.test|AAAA' => $aaaa,
		);

		$this->assertSame( $expected, Utilities::is_email( 'jane@mail.test' ) );
	}

	/**
	 * A DNS server that does not answer never makes a visitor a spammer.
	 */
	public function test_failed_lookup_accepts_the_address(): void {
		Stubs::$dns_checks = array(
			'mail.test|MX'   => false,
			'mail.test|A'    => false,
			'mail.test|AAAA' => false,
		);

		foreach ( array( DNS_MX, DNS_A, DNS_AAAA ) as $type ) {
			Stubs::$dns_failures = array( 'mail.test|' . $type );
			$this->assertTrue( Utilities::is_email( 'jane@mail.test' ) );
		}
	}

	/**
	 * A malformed address is refused without a lookup.
	 */
	public function test_malformed_address(): void {
		$this->assertFalse( Utilities::is_email( 'jane at mail.test' ) );
		$this->assertSame( array(), Stubs::$dns_lookups );
	}
}
