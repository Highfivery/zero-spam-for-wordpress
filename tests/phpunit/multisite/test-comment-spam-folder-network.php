<?php
/**
 * Tests for the comment spam folder on a network.
 *
 * @package ZeroSpam\Tests
 */

declare( strict_types=1 );

use ZeroSpam\Modules\Comments\Spam_Folder;
use ZeroSpam\Tests\TestCase;

/**
 * The network can lock the setting, and each site has its own counts.
 *
 * @group ms-required
 * @covers \ZeroSpam\Modules\Comments\Spam_Folder
 */
class Test_Comment_Spam_Folder_Network extends TestCase {

	/**
	 * A second site.
	 *
	 * @var int
	 */
	private static int $site = 0;

	/**
	 * Creates the site.
	 *
	 * @param WP_UnitTest_Factory $factory Test factory.
	 */
	public static function wpSetUpBeforeClass( WP_UnitTest_Factory $factory ): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Name required by the WordPress test framework.
		self::$site = self::create_site_with_tables( $factory );
	}

	/**
	 * A locked network value wins over the site's own; an unlocked one does not.
	 */
	public function test_network_lock_decides(): void {
		$this->assertTrue( Spam_Folder::accepts( array() ), 'On by default.' );

		$this->set_setting( 'comment_spam_folder', 'enabled', 'comments' );
		$this->set_network_setting( 'comment_spam_folder', 'disabled' );
		$this->assertTrue( Spam_Folder::accepts( array() ) );

		$this->set_network_setting( 'comment_spam_folder', 'disabled', true );
		$this->assertFalse( Spam_Folder::accepts( array() ) );
	}

	/**
	 * A "Not Spam" on one site does not show on another.
	 */
	public function test_counts_stay_on_their_site(): void {
		wp_set_current_user( self::factory()->user->create() );
		grant_super_admin( get_current_user_id() );

		switch_to_blog( self::$site );
		$id = self::factory()->comment->create( array( 'comment_approved' => 'spam' ) );
		add_comment_meta( $id, Spam_Folder::META, array( 'honeypot' ) );
		wp_unspam_comment( $id );
		$there = Spam_Folder::counts();
		restore_current_blog();

		$this->assertSame( 1, $there['total'] );
		$this->assertSame( 0, Spam_Folder::counts()['total'] );
	}
}
