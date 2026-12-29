<?php
/**
 * Tests for the visitor IP behind CDNs and proxies.
 *
 * @package ZeroSpam\Tests
 */

declare( strict_types=1 );

use ZeroSpam\Core\User;
use ZeroSpam\Core\Utilities;
use ZeroSpam\Tests\TestCase;

/**
 * User::get_ip() only reads forwarded headers when the connection comes from
 * a trusted proxy (Cloudflare, the Trusted Proxy IPs setting or the
 * zerospam_trusted_proxies filter), and then takes the address the proxy
 * forwarded, never one the visitor could have written.
 *
 * @covers \ZeroSpam\Core\User
 * @covers \ZeroSpam\Core\Utilities::get_proxy_country_code
 */
class Test_Client_IP extends TestCase {

	/**
	 * A Cloudflare edge address (173.245.48.0/20).
	 */
	const CLOUDFLARE_EDGE = '173.245.48.5';

	/**
	 * The proxy configured in most tests, inside the trusted 192.0.2.0/24.
	 */
	const PROXY = '192.0.2.10';

	/**
	 * The real visitor behind the proxy.
	 */
	const VISITOR = '203.0.113.9';

	/**
	 * An IPv6 visitor. It must be a global address: 2001:db8::/32 is reserved
	 * for documentation, and recent PHP versions treat it as reserved.
	 */
	const VISITOR_V6 = '2a01:4f8:1:2::9';

	/**
	 * Simulates a request from an address with request headers.
	 *
	 * @param string                $remote  REMOTE_ADDR.
	 * @param array<string, string> $headers Header name => value.
	 */
	private function request_from( string $remote, array $headers = array() ): void {
		$this->set_request( '/', $remote );

		foreach ( array( 'CF_CONNECTING_IP', 'CF_IPCOUNTRY', 'CLIENT_IP', 'FORWARDED', 'TRUE_CLIENT_IP', 'X_FORWARDED_COUNTRY', 'X_FORWARDED_FOR', 'X_REAL_IP' ) as $header ) {
			unset( $_SERVER[ 'HTTP_' . $header ] );
		}

		foreach ( $headers as $name => $value ) {
			$_SERVER[ 'HTTP_' . strtoupper( str_replace( '-', '_', $name ) ) ] = $value;
		}
	}

	/**
	 * Trusts 192.0.2.0/24 through the setting.
	 */
	private function trust_test_proxy_range(): void {
		$this->set_setting( 'trusted_proxies', "192.0.2.0/24\n", 'settings' );
	}

	/**
	 * A visitor that is not a trusted proxy cannot choose its IP with headers.
	 */
	public function test_untrusted_remote_ignores_spoofed_forwarded_headers(): void {
		$this->request_from(
			'198.51.100.7',
			array(
				'X-Forwarded-For'  => '203.0.113.66',
				'X-Real-IP'        => '203.0.113.67',
				'True-Client-IP'   => '203.0.113.68',
				'CF-Connecting-IP' => '203.0.113.69',
				'Client-IP'        => '203.0.113.70',
			)
		);

		$this->assertSame( '198.51.100.7', User::get_ip() );
	}

	/**
	 * Behind a proxy in a trusted range with an internal hop (a Kubernetes
	 * ingress on 10.0.0.0/8, listed as trusted too), the rightmost address
	 * that is not a trusted proxy is the visitor.
	 */
	public function test_trusted_cidr_uses_rightmost_untrusted_forwarded_address(): void {
		$this->set_setting( 'trusted_proxies', "192.0.2.0/24\n10.0.0.0/8", 'settings' );
		$this->request_from( self::PROXY, array( 'X-Forwarded-For' => self::VISITOR . ', 10.0.0.1, 192.0.2.20' ) );

		$this->assertSame( self::VISITOR, User::get_ip() );
	}

	/**
	 * An internal hop that is not listed as a trusted proxy stops the walk:
	 * skipping it would let the forged entry to its left win (an L4 or SNAT
	 * load balancer that adds no entry of its own).
	 */
	public function test_unlisted_private_hop_stops_the_walk(): void {
		$this->trust_test_proxy_range();
		$this->request_from( self::PROXY, array( 'X-Forwarded-For' => '8.8.4.4, 10.1.2.3' ) );

		$this->assertSame( self::PROXY, User::get_ip() );
	}

	/**
	 * Carrier-grade NAT addresses (100.64.0.0/10) are not public visitor addresses.
	 */
	public function test_cgnat_forwarded_address_is_not_public(): void {
		$this->trust_test_proxy_range();

		$this->request_from( self::PROXY, array( 'X-Forwarded-For' => '100.64.1.2' ) );
		$this->assertSame( self::PROXY, User::get_ip() );

		$this->request_from( self::PROXY, array( 'X-Real-IP' => '100.127.255.1' ) );
		$this->assertSame( self::PROXY, User::get_ip() );
	}

	/**
	 * When X-Forwarded-For lists trusted proxies only, X-Real-IP is used.
	 */
	public function test_all_trusted_forwarded_for_falls_back_to_x_real_ip(): void {
		$this->trust_test_proxy_range();
		$this->request_from(
			self::PROXY,
			array(
				'X-Forwarded-For' => '192.0.2.20, 192.0.2.30',
				'X-Real-IP'       => self::VISITOR,
			)
		);

		$this->assertSame( self::VISITOR, User::get_ip() );
	}

	/**
	 * IPv4-mapped IPv6 addresses are treated as the IPv4 address they carry,
	 * for REMOTE_ADDR, range checks and forwarded values.
	 */
	public function test_ipv4_mapped_addresses_are_normalised(): void {
		$this->request_from( '::ffff:' . self::CLOUDFLARE_EDGE, array( 'CF-Connecting-IP' => self::VISITOR ) );
		$this->assertSame( self::VISITOR, User::get_ip(), 'A mapped Cloudflare edge is recognised.' );

		$this->request_from( '::ffff:198.51.100.7', array( 'X-Forwarded-For' => self::VISITOR ) );
		$this->assertSame( '198.51.100.7', User::get_ip(), 'A mapped visitor is reported as IPv4 and still not trusted.' );

		$this->trust_test_proxy_range();
		$this->request_from( '::ffff:' . self::PROXY, array( 'X-Forwarded-For' => '::ffff:' . self::VISITOR ) );
		$this->assertSame( self::VISITOR, User::get_ip(), 'A mapped proxy is trusted and a mapped forwarded value is unwrapped.' );

		$this->request_from( self::PROXY, array( 'X-Forwarded-For' => '::ffff:10.0.0.5' ) );
		$this->assertSame( self::PROXY, User::get_ip(), 'A mapped private address is still private.' );

		$this->assertTrue( User::is_cloudflare_ip( '::ffff:173.245.48.5' ) );
		$this->assertSame( '173.245.48.5', User::normalize_ip( '::FFFF:173.245.48.5' ) );
		$this->assertSame( '', User::normalize_ip( '::ffff:999.1.1.1' ) );
	}

	/**
	 * The leftmost X-Forwarded-For entry is whatever the visitor sent, so it is
	 * not used when the proxy appended the real address after it.
	 */
	public function test_leftmost_forwarded_address_is_not_trusted(): void {
		$this->trust_test_proxy_range();
		$this->request_from( self::PROXY, array( 'X-Forwarded-For' => '198.51.100.66, ' . self::VISITOR ) );

		$this->assertSame( self::VISITOR, User::get_ip() );
	}

	/**
	 * Cloudflare is recognised without any configuration.
	 */
	public function test_cloudflare_edge_uses_cf_connecting_ip(): void {
		$this->request_from(
			self::CLOUDFLARE_EDGE,
			array(
				'CF-Connecting-IP' => self::VISITOR,
				'X-Forwarded-For'  => '198.51.100.66',
			)
		);

		$this->assertSame( self::VISITOR, User::get_ip() );
	}

	/**
	 * Cloudflare's IPv6 edges are recognised too.
	 */
	public function test_cloudflare_ipv6_edge_uses_cf_connecting_ip(): void {
		$this->request_from( '2606:4700::6810:84e5', array( 'CF-Connecting-IP' => self::VISITOR_V6 ) );

		$this->assertSame( self::VISITOR_V6, User::get_ip() );
	}

	/**
	 * CF-Connecting-IP is only Cloudflare's header: from another trusted proxy
	 * it is ignored and X-Forwarded-For is used.
	 */
	public function test_cf_connecting_ip_is_ignored_from_other_proxies(): void {
		$this->trust_test_proxy_range();
		$this->request_from(
			self::PROXY,
			array(
				'CF-Connecting-IP' => '198.51.100.66',
				'X-Forwarded-For'  => self::VISITOR,
			)
		);

		$this->assertSame( self::VISITOR, User::get_ip() );
	}

	/**
	 * Cloudflare → load balancer → origin: when the walk reaches Cloudflare's
	 * edge it stops there and uses CF-Connecting-IP. Without a usable
	 * CF-Connecting-IP the chain is not believed and REMOTE_ADDR is used: the
	 * entry left of a Cloudflare hop is whatever reached Cloudflare, which a
	 * Cloudflare Worker can choose.
	 */
	public function test_cloudflare_hop_in_forwarded_chain_uses_cf_connecting_ip(): void {
		$this->trust_test_proxy_range();

		$this->request_from(
			self::PROXY,
			array(
				'X-Forwarded-For'  => '198.51.100.66, ' . self::CLOUDFLARE_EDGE,
				'CF-Connecting-IP' => self::VISITOR,
			)
		);
		$this->assertSame( self::VISITOR, User::get_ip(), 'CF-Connecting-IP passed on by the load balancer.' );

		$this->request_from( self::PROXY, array( 'X-Forwarded-For' => self::VISITOR . ', ' . self::CLOUDFLARE_EDGE ) );
		$this->assertSame( self::PROXY, User::get_ip(), 'CF-Connecting-IP stripped: the chain is not believed.' );

		$this->request_from(
			self::PROXY,
			array(
				'X-Forwarded-For'  => '198.51.100.66, ' . self::CLOUDFLARE_EDGE,
				'CF-Connecting-IP' => '10.0.0.5',
				'X-Real-IP'        => '198.51.100.67',
			)
		);
		$this->assertSame( self::PROXY, User::get_ip(), 'An unusable CF-Connecting-IP: neither the forged left entry nor another header is used.' );
	}

	/**
	 * X-Real-IP and True-Client-IP are used when X-Forwarded-For is missing.
	 */
	public function test_single_value_headers_are_fallbacks(): void {
		$this->trust_test_proxy_range();

		$this->request_from( self::PROXY, array( 'X-Real-IP' => self::VISITOR ) );
		$this->assertSame( self::VISITOR, User::get_ip() );

		$this->request_from( self::PROXY, array( 'True-Client-IP' => '198.51.100.20' ) );
		$this->assertSame( '198.51.100.20', User::get_ip() );
	}

	/**
	 * Ports some proxies add to X-Forwarded-For entries are ignored.
	 */
	public function test_forwarded_entries_with_ports(): void {
		$this->trust_test_proxy_range();

		$this->request_from( self::PROXY, array( 'X-Forwarded-For' => self::VISITOR . ':4711' ) );
		$this->assertSame( self::VISITOR, User::get_ip() );

		$this->request_from( self::PROXY, array( 'X-Forwarded-For' => '[' . self::VISITOR_V6 . ']:443' ) );
		$this->assertSame( self::VISITOR_V6, User::get_ip() );
	}

	/**
	 * A private or reserved forwarded address is not used, so the proxy's own
	 * address is kept, unless a site allows private forwarded addresses.
	 */
	public function test_private_forwarded_address_is_rejected_unless_allowed(): void {
		$this->trust_test_proxy_range();
		$this->request_from( self::PROXY, array( 'X-Forwarded-For' => '10.0.0.5' ) );

		$this->assertSame( self::PROXY, User::get_ip() );

		add_filter( 'zerospam_allow_private_forwarded_ip', '__return_true' );
		User::reset_cache();

		$this->assertSame( '10.0.0.5', User::get_ip() );
	}

	/**
	 * Garbage in the forwarded headers falls back to the connecting address.
	 */
	public function test_invalid_forwarded_values_fall_back_to_remote_addr(): void {
		$this->trust_test_proxy_range();
		$this->request_from(
			self::PROXY,
			array(
				'X-Forwarded-For' => 'unknown, <script>',
				'X-Real-IP'       => '999.1.1.1',
			)
		);

		$this->assertSame( self::PROXY, User::get_ip() );
	}

	/**
	 * IPv6 proxies can be trusted with a CIDR range.
	 */
	public function test_ipv6_cidr_proxy(): void {
		$this->set_setting( 'trusted_proxies', '2001:db8:100::/48', 'settings' );
		$this->request_from( '2001:db8:100::5', array( 'X-Forwarded-For' => self::VISITOR_V6 ) );

		$this->assertSame( self::VISITOR_V6, User::get_ip() );

		$this->request_from( '2001:db8:101::5', array( 'X-Forwarded-For' => self::VISITOR_V6 ) );
		$this->assertSame( '2001:db8:101::5', User::get_ip(), 'An address outside the range is not trusted.' );
	}

	/**
	 * Invalid lines saved by other means than the settings page (WP-CLI,
	 * imports) are ignored instead of breaking detection.
	 */
	public function test_invalid_stored_entries_are_ignored(): void {
		$this->set_setting( 'trusted_proxies', "not-an-ip\n192.0.2.0/24\n0.0.0.0/99", 'settings' );
		$this->request_from( self::PROXY, array( 'X-Forwarded-For' => self::VISITOR ) );

		$this->assertSame( self::VISITOR, User::get_ip() );
	}

	/**
	 * Ranges that would trust (almost) every visitor are ignored when read,
	 * whether stored without the settings page or added by the filter.
	 */
	public function test_too_broad_ranges_are_ignored_on_read(): void {
		$this->set_setting( 'trusted_proxies', "64.0.0.0/3\n10.0.0.0/4", 'settings' );
		add_filter(
			'zerospam_trusted_proxies',
			static function ( $proxies ) {
				$proxies[] = '2a00::/12';

				return $proxies;
			}
		);

		$this->request_from( '64.0.0.5', array( 'X-Forwarded-For' => self::VISITOR ) );
		$this->assertSame( '64.0.0.5', User::get_ip() );

		$this->request_from( '2a01:4f8:9::1', array( 'X-Forwarded-For' => self::VISITOR ) );
		$this->assertSame( '2a01:4f8:9::1', User::get_ip() );
	}

	/**
	 * Cloudflare's own list is not subject to the /32 minimum: its
	 * 2a06:98c0::/29 range is still recognised.
	 */
	public function test_cloudflare_wide_ipv6_range_is_still_trusted(): void {
		$this->request_from( '2a06:98c7::5', array( 'CF-Connecting-IP' => self::VISITOR ) );

		$this->assertSame( self::VISITOR, User::get_ip() );
	}

	/**
	 * The zerospam_trusted_proxies filter still adds proxies, now also as ranges.
	 */
	public function test_trusted_proxies_filter_is_honoured(): void {
		add_filter(
			'zerospam_trusted_proxies',
			static function ( $proxies ) {
				$proxies[] = '198.51.100.0/24';

				return $proxies;
			}
		);
		$this->request_from( '198.51.100.3', array( 'X-Forwarded-For' => self::VISITOR ) );

		$this->assertSame( self::VISITOR, User::get_ip() );
	}

	/**
	 * The trusted-proxy list is built once per request; reset_cache() starts over.
	 */
	public function test_trusted_proxy_list_is_cached_per_request(): void {
		$calls = 0;
		add_filter(
			'zerospam_trusted_proxies',
			static function ( $proxies ) use ( &$calls ) {
				++$calls;

				return $proxies;
			}
		);

		$this->request_from( '198.51.100.3', array( 'X-Forwarded-For' => self::VISITOR ) );
		User::get_ip();
		User::get_ip();
		$this->request_from( '198.51.100.4' );
		User::get_ip();

		$this->assertSame( 1, $calls, 'The list is read once per request.' );

		User::reset_cache();
		User::get_ip();

		$this->assertSame( 2, $calls, 'reset_cache() clears it.' );
	}

	/**
	 * A setting change is picked up after the per-request cache is reset.
	 */
	public function test_setting_change_applies_after_cache_reset(): void {
		$this->request_from( self::PROXY, array( 'X-Forwarded-For' => self::VISITOR ) );
		$this->assertSame( self::PROXY, User::get_ip() );

		$this->trust_test_proxy_range();

		$this->assertSame( self::VISITOR, User::get_ip() );
	}

	/**
	 * The Debug module's IP mock replaces the detected address.
	 */
	public function test_debug_ip_mock_still_wins(): void {
		$this->trust_test_proxy_range();
		update_option(
			'zero-spam-debug',
			array(
				'debug'    => 'enabled',
				'debug_ip' => '198.51.100.99',
			)
		);
		$this->request_from( self::PROXY, array( 'X-Forwarded-For' => self::VISITOR ) );

		$this->assertSame( '198.51.100.99', User::get_ip() );
	}

	/**
	 * Without a valid connecting address there is no IP.
	 */
	public function test_invalid_remote_addr_returns_false(): void {
		$this->request_from( 'not-an-ip', array( 'X-Forwarded-For' => self::VISITOR ) );
		$this->assertFalse( User::get_ip() );

		unset( $_SERVER['REMOTE_ADDR'] );
		$this->assertFalse( User::get_ip() );
	}

	/**
	 * Country headers are read from proxies in the Trusted Proxy IPs setting,
	 * the same list the IP detection uses.
	 */
	public function test_country_headers_use_the_trusted_proxy_setting(): void {
		$this->request_from( self::PROXY, array( 'X-Forwarded-Country' => 'de' ) );
		$this->assertFalse( Utilities::get_proxy_country_code(), 'Not trusted before the proxy is configured.' );

		$this->trust_test_proxy_range();

		$this->assertSame( 'DE', Utilities::get_proxy_country_code() );

		$this->request_from( self::PROXY, array( 'CF-IPCountry' => 'FR' ) );
		$this->assertSame( 'FR', Utilities::get_proxy_country_code() );
	}

	/**
	 * Cloudflare's country header is trusted from Cloudflare; the
	 * X-Forwarded-Country header, which Cloudflare passes through from the
	 * visitor, is not.
	 */
	public function test_country_headers_from_cloudflare(): void {
		$this->request_from( self::CLOUDFLARE_EDGE, array( 'CF-IPCountry' => 'NL' ) );
		$this->assertSame( 'NL', Utilities::get_proxy_country_code() );

		$this->request_from( self::CLOUDFLARE_EDGE, array( 'X-Forwarded-Country' => 'NL' ) );
		$this->assertFalse( Utilities::get_proxy_country_code() );

		$this->request_from( '198.51.100.7', array( 'CF-IPCountry' => 'NL' ) );
		$this->assertFalse( Utilities::get_proxy_country_code(), 'A visitor cannot pick a country.' );
	}

	/**
	 * IPv6 addresses are returned in canonical form (lowercase, compressed).
	 */
	public function test_ipv6_addresses_are_canonical(): void {
		$this->assertSame( '2001:db8::1', User::normalize_ip( '2001:DB8:0:0::1' ) );
		$this->assertSame( '2001:db8::1', User::normalize_ip( '2001:0db8:0000:0000:0000:0000:0000:0001' ) );

		$this->request_from( '2A01:4F8:1:2:0:0:0:9' );
		$this->assertSame( self::VISITOR_V6, User::get_ip() );
	}

	/**
	 * The IP Whitelist matches IPv6 addresses whatever form they are written in.
	 */
	public function test_whitelist_matches_ipv6_in_any_form(): void {
		$this->set_setting( 'ip_whitelist', "192.0.2.1\n2001:DB8::1", 'settings' );

		$this->assertTrue( Utilities::is_whitelisted( '2001:db8:0:0::1' ) );
		$this->assertTrue( Utilities::is_whitelisted( '192.0.2.1' ) );
		$this->assertFalse( Utilities::is_whitelisted( '2001:db8::2' ) );
		$this->assertFalse( Utilities::is_whitelisted( false ) );

		$this->request_from( '2001:db8:0:0::1' );
		$this->assertFalse( \ZeroSpam\Core\Access::process(), 'A whitelisted visitor is not checked.' );
	}

	/**
	 * A configured IPv4-mapped range is rewritten as IPv4, so it matches the
	 * normalised addresses instead of silently never matching.
	 */
	public function test_ipv4_mapped_configured_range_is_trusted(): void {
		$this->set_setting( 'trusted_proxies', '::ffff:192.0.2.0/120', 'settings' );
		$this->request_from( self::PROXY, array( 'X-Forwarded-For' => self::VISITOR ) );

		$this->assertSame( self::VISITOR, User::get_ip() );
	}

	/**
	 * Behind Hostinger's CDN the web server puts the visitor's address in
	 * REMOTE_ADDR and leaves the forwarding headers in place: REMOTE_ADDR is
	 * the visitor, and the request does not count as an untrusted proxy.
	 */
	public function test_restored_remote_addr_is_the_visitor(): void {
		$this->request_from(
			self::VISITOR,
			array(
				'X-Forwarded-For' => self::VISITOR,
				'X-Real-IP'       => self::VISITOR,
			)
		);

		$this->assertSame( self::VISITOR, User::get_ip() );
		$this->assertTrue( User::is_restored() );
		$this->assertSame( 'restored', User::source() );
	}

	/**
	 * Which headers say that the server restored the address in REMOTE_ADDR.
	 * The visitor IP is REMOTE_ADDR in every case.
	 *
	 * @dataProvider data_sources
	 *
	 * @param string                $remote  REMOTE_ADDR.
	 * @param array<string, string> $headers Header name => value.
	 * @param string                $source  Expected User::source().
	 */
	public function test_source( string $remote, array $headers, string $source ): void {
		$this->request_from( $remote, $headers );

		$this->assertSame( $source, User::source() );
		$this->assertSame( 'restored' === $source, User::is_restored() );
		$this->assertSame( User::normalize_ip( $remote ), User::get_ip(), 'An unknown source chose the visitor IP.' );
	}

	/**
	 * Requests from an address that is not a trusted proxy.
	 *
	 * @return array<string, array{0: string, 1: array<string, string>, 2: string}>
	 */
	public static function data_sources(): array {
		$v = self::VISITOR;

		return array(
			'no header'                       => array( $v, array(), 'direct' ),
			'one header names the visitor'    => array( $v, array( 'X-Real-IP' => $v ), 'restored' ),
			'with a port'                     => array( $v, array( 'X-Forwarded-For' => $v . ':4711' ), 'restored' ),
			'IPv6, written differently'       => array( self::VISITOR_V6, array( 'X-Forwarded-For' => '2A01:4F8:1:2:0:0:0:9' ), 'restored' ),
			'IPv4-mapped'                     => array( '::ffff:' . $v, array( 'X-Forwarded-For' => $v ), 'restored' ),
			'an internal hop is skipped'      => array( $v, array( 'X-Forwarded-For' => $v . ', 10.0.0.5' ), 'restored' ),
			'Forwarded'                       => array( $v, array( 'Forwarded' => 'for="' . $v . ':80";proto=https' ), 'restored' ),
			'an unknown proxy'                => array( '198.51.100.7', array( 'X-Forwarded-For' => $v ), 'untrusted_proxy' ),
			'a proxy that adds itself'        => array( '198.51.100.7', array( 'X-Forwarded-For' => $v . ', 198.51.100.7' ), 'untrusted_proxy' ),
			'the headers disagree'            => array(
				$v,
				array(
					'X-Real-IP'       => $v,
					'X-Forwarded-For' => '198.51.100.66',
				),
				'untrusted_proxy',
			),
			'Forwarded names another address' => array(
				$v,
				array(
					'X-Real-IP' => $v,
					'Forwarded' => 'for=198.51.100.66',
				),
				'untrusted_proxy',
			),
			'not an address'                  => array( $v, array( 'X-Forwarded-For' => $v . ', unknown' ), 'untrusted_proxy' ),
			'only internal hops'              => array( $v, array( 'X-Forwarded-For' => '10.0.0.5' ), 'untrusted_proxy' ),
			'a private connecting address'    => array( '10.0.0.5', array( 'X-Forwarded-For' => '10.0.0.5' ), 'untrusted_proxy' ),
		);
	}

	/**
	 * Trusted proxies keep their own answer.
	 */
	public function test_source_of_trusted_proxies(): void {
		$this->request_from(
			self::CLOUDFLARE_EDGE,
			array(
				'CF-Connecting-IP' => self::VISITOR,
				'X-Forwarded-For'  => self::CLOUDFLARE_EDGE,
			)
		);
		$this->assertSame( 'cloudflare', User::source() );
		$this->assertFalse( User::is_restored() );
		$this->assertSame( self::VISITOR, User::get_ip() );

		$this->trust_test_proxy_range();
		$this->request_from( self::PROXY, array( 'X-Forwarded-For' => self::VISITOR ) );
		$this->assertSame( 'trusted_proxy', User::source() );
		$this->assertSame( self::VISITOR, User::get_ip() );
	}
}
