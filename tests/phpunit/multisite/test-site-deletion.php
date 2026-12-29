<?php
/**
 * Tests for deleting a network site.
 *
 * @package ZeroSpam\Tests
 */

declare( strict_types=1 );

use ZeroSpam\Includes\DB;
use ZeroSpam\Tests\TestCase;

/**
 * Deleting a site drops its own Zero Spam tables with it, and no table of
 * another site or of the network.
 *
 * @group ms-required
 * @covers \ZeroSpam\Includes\DB::drop_site_tables
 */
class Test_Site_Deletion extends TestCase {

	/**
	 * The site a test deletes and one that stays.
	 *
	 * @var int[]
	 */
	private static array $sites = array();

	/**
	 * Creates two sites with real plugin tables.
	 *
	 * @param WP_UnitTest_Factory $factory Test factory.
	 */
	public static function wpSetUpBeforeClass( WP_UnitTest_Factory $factory ): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Name required by the WordPress test framework.
		self::$sites = array(
			self::create_site_with_tables( $factory ),
			self::create_site_with_tables( $factory ),
		);
	}

	/**
	 * Every Zero Spam table in the database.
	 *
	 * @return string[]
	 */
	private function tables(): array {
		global $wpdb;

		return $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->base_prefix ) . '%wpzerospam%' ) );
	}

	/**
	 * The real deletion: only the deleted site's two tables go.
	 */
	public function test_deleting_a_site_drops_only_its_own_tables(): void {
		global $wpdb;

		// The test framework turns DROP TABLE into DROP TEMPORARY TABLE.
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );

		$prefix = $wpdb->get_blog_prefix( self::$sites[0] );
		$own    = array( $prefix . 'wpzerospam_blocked', $prefix . 'wpzerospam_log' );
		$before = $this->tables();
		$this->assertSame( array(), array_diff( $own, $before ), 'The site has its tables.' );

		wp_delete_site( self::$sites[0] );

		$gone = array_values( array_diff( $before, $this->tables() ) );
		sort( $gone );
		$this->assertSame( $own, $gone );
	}

	/**
	 * The list WordPress asks for: the site's own tables, whichever site is current.
	 */
	public function test_drop_list(): void {
		global $wpdb;

		$prefix = $wpdb->get_blog_prefix( self::$sites[1] );
		$own    = array( 'given', $prefix . 'wpzerospam_log', $prefix . 'wpzerospam_blocked', $prefix . 'wpzerospam_blacklist' );

		$this->assertSame( $own, DB::drop_site_tables( array( 'given' ), self::$sites[1] ) );

		switch_to_blog( self::$sites[1] );
		$this->assertSame( $own, DB::drop_site_tables( array( 'given' ), self::$sites[1] ) );
		restore_current_blog();
	}

	/**
	 * The main site shares its prefix with the network's tables: nothing is added.
	 */
	public function test_main_site_adds_nothing(): void {
		$this->assertSame( array( 'given' ), DB::drop_site_tables( array( 'given' ), get_main_site_id() ) );
		$this->assertSame( array( 'given' ), DB::drop_site_tables( array( 'given' ), 0 ) );
	}
}
