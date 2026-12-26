<?php
/**
 * Tests for detected comments kept in WordPress's spam folder.
 *
 * @package ZeroSpam\Tests
 */

declare( strict_types=1 );

use ZeroSpam\Core\Access;
use ZeroSpam\Core\Settings;
use ZeroSpam\Core\Utilities;
use ZeroSpam\Modules\Comments\Comments;
use ZeroSpam\Modules\Comments\Spam_Folder;
use ZeroSpam\Tests\TestCase;

/**
 * Holding, reviewing, counting "Not spam", expiry and the daily limit.
 *
 * @covers \ZeroSpam\Modules\Comments\Comments
 * @covers \ZeroSpam\Modules\Comments\Spam_Folder
 */
class Test_Comment_Spam_Folder extends TestCase {

	/**
	 * Post the comments are sent to.
	 *
	 * @var int
	 */
	private int $post_id = 0;

	/**
	 * Comment protection on, as on a front-end request of a visitor.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->set_setting( 'verify_comments', 'enabled', 'comments' );
		$this->set_setting( 'log_blocked_comments', 'enabled', 'comments' );
		update_option( 'comment_moderation', '0' );
		update_option( 'comment_previously_approved', '0' );
		update_option( 'moderation_notify', '1' );
		update_option( 'comments_notify', '1' );

		$author        = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->post_id = self::factory()->post->create( array( 'post_author' => $author ) );

		add_filter( 'preprocess_comment', array( new Comments(), 'preprocess_comments' ) );
		$this->set_request( '/wp-comments-post.php' );
		reset_phpmailer_instance();
	}

	/**
	 * Clears the submitted form.
	 */
	public function tear_down(): void {
		$_POST    = array();
		$_REQUEST = array();

		parent::tear_down();
	}

	/**
	 * Sends a comment the way wp-comments-post.php does.
	 *
	 * @param bool   $bot     Whether the honeypot is filled in.
	 * @param string $content Comment text.
	 * @return WP_Comment|WP_Error
	 */
	private function submit( bool $bot = true, string $content = '' ) {
		static $visitor = 0;
		++$visitor;

		// Another address each time: WordPress refuses two comments from one address within 15 seconds.
		$_SERVER['REMOTE_ADDR'] = '198.51.100.' . ( $visitor % 250 );

		$_POST = array(
			'comment_post_ID' => (string) $this->post_id,
			'author'          => 'Visitor',
			'email'           => "visitor{$visitor}@example.com",
			'url'             => '',
			'comment'         => '' === $content ? "Comment {$visitor}" : $content,
		);
		if ( $bot ) {
			$_POST[ Utilities::get_honeypot() ] = 'filled';
		}

		return wp_handle_comment_submission( $_POST );
	}

	/**
	 * Moves a comment's date back.
	 *
	 * @param int $comment_id Comment ID.
	 * @param int $days       Days ago.
	 */
	private function age( int $comment_id, int $days ): void {
		global $wpdb;

		$date = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS - MINUTE_IN_SECONDS );
		$wpdb->update( $wpdb->comments, array( 'comment_date_gmt' => $date ), array( 'comment_ID' => $comment_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test data.
		clean_comment_cache( $comment_id );
	}

	/**
	 * What the reason column prints for a comment.
	 *
	 * @param int $comment_id Comment ID.
	 */
	private function column( int $comment_id ): string {
		ob_start();
		Spam_Folder::column( Spam_Folder::COLUMN, $comment_id );

		return (string) ob_get_clean();
	}

	/**
	 * A detected comment is saved as spam with the failed check, logged, and nobody is emailed.
	 */
	public function test_detected_comment_is_held_with_its_reason(): void {
		$comment = $this->submit();

		$this->assertInstanceOf( WP_Comment::class, $comment );
		$this->assertSame( 'spam', $comment->comment_approved );
		$this->assertSame( array( 'honeypot' ), get_comment_meta( (int) $comment->comment_ID, Spam_Folder::META, true ) );
		$this->assertSame( 1, $this->count_log_rows( array( 'log_type' => 'comment' ) ) );
		$this->assertSame( array(), $this->sent_mail() );
	}

	/**
	 * Sharing still happens, with the same details as before.
	 */
	public function test_detection_is_still_shared(): void {
		$this->set_setting( 'share_data', 'enabled' );
		remove_all_actions( 'zerospam_share_detection' );
		$shared = array();
		add_action(
			'zerospam_share_detection',
			static function ( $details ) use ( &$shared ): void {
				$shared[] = $details;
			}
		);

		$this->submit();

		$this->assertCount( 1, $shared );
		$this->assertSame( 'honeypot', $shared[0]['failed'] );
		$this->assertArrayNotHasKey( 'comment_meta', $shared[0] );
	}

	/**
	 * A comment that passes the checks is untouched.
	 */
	public function test_clean_comment_is_published_without_a_mark(): void {
		$comment = $this->submit( false );

		$this->assertSame( '1', $comment->comment_approved );
		$this->assertSame( '', get_comment_meta( (int) $comment->comment_ID, Spam_Folder::META, true ) );
	}

	/**
	 * With the setting off the visitor gets the block page and nothing is saved.
	 */
	public function test_setting_off_refuses_as_before(): void {
		$this->set_setting( 'comment_spam_folder', 'disabled', 'comments' );

		try {
			$this->submit();
			$this->fail( 'The comment was not refused.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( 403, $e->getCode() );
		}

		$this->assertSame( 0, (int) get_comments( array( 'status' => 'any', 'count' => true ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short list.
		$this->assertSame( 1, $this->count_log_rows( array( 'log_type' => 'comment' ) ) );
	}

	/**
	 * New and upgraded sites, neither of which stored the setting, hold comments.
	 */
	public function test_setting_is_on_unless_turned_off(): void {
		$this->assertSame( 'enabled', Settings::get_settings( 'comment_spam_folder' ) );

		$this->rest_as_admin( array( 'comment_spam_folder' => false ) );

		$this->assertSame( 'disabled', Settings::get_settings( 'comment_spam_folder' ) );
	}

	/**
	 * Saves settings as an administrator.
	 *
	 * @param array<string, mixed> $values Settings.
	 */
	private function rest_as_admin( array $values ): void {
		$this->as_role( 'administrator' );
		$this->assertSame( 200, $this->rest( 'PATCH', '/zero-spam/v1/settings', $values )->get_status() );
		self::reset_static_caches();
	}

	/**
	 * "Not spam" publishes the comment and counts once, also after a second round.
	 */
	public function test_not_spam_publishes_and_counts_once(): void {
		$comment_id = (int) $this->submit()->comment_ID;
		$this->as_role( 'administrator' );

		$this->assertTrue( wp_unspam_comment( $comment_id ) );
		$this->assertSame( 'approved', wp_get_comment_status( $comment_id ) );

		$expected = array(
			'total'  => 1,
			'checks' => array( 'honeypot' => 1 ),
		);
		$this->assertSame( $expected, Spam_Folder::counts() );

		wp_spam_comment( $comment_id );
		wp_unspam_comment( $comment_id );
		$this->assertSame( $expected, Spam_Folder::counts() );
	}

	/**
	 * On a site that approves comments by hand, "Not spam" leaves the comment pending, as if it had just arrived.
	 */
	public function test_not_spam_follows_the_sites_moderation_rule(): void {
		update_option( 'comment_moderation', '1' );
		$comment_id = (int) $this->submit()->comment_ID;
		$this->as_role( 'administrator' );

		wp_unspam_comment( $comment_id );

		$this->assertSame( 'unapproved', wp_get_comment_status( $comment_id ) );
		$this->assertSame( 1, Spam_Folder::counts()['total'] );
	}

	/**
	 * A disallowed word is held too (WordPress alone would trash it) and "Not spam" publishes it.
	 */
	public function test_disallowed_word_is_held_and_can_be_published(): void {
		update_option( 'disallowed_keys', 'forbiddenword' );
		$comment = $this->submit( false, 'This has a forbiddenword inside.' );

		$this->assertSame( 'spam', $comment->comment_approved );
		$this->as_role( 'administrator' );
		wp_unspam_comment( (int) $comment->comment_ID );

		$this->assertSame( 'approved', wp_get_comment_status( (int) $comment->comment_ID ) );
		$this->assertSame( array( 'disallowed_list' => 1 ), Spam_Folder::counts()['checks'] );
	}

	/**
	 * Approving from the edit screen or REST, which skip wp_unspam_comment(), counts as well.
	 */
	public function test_approving_directly_counts(): void {
		$first  = (int) $this->submit()->comment_ID;
		$second = (int) $this->submit()->comment_ID;
		$this->as_role( 'administrator' );

		wp_set_comment_status( $first, 'approve' );
		wp_update_comment(
			array(
				'comment_ID'       => $second,
				'comment_approved' => '1',
			)
		);

		$this->assertSame( 2, Spam_Folder::counts()['total'] );
	}

	/**
	 * Several failed checks: one comment, each check counted.
	 */
	public function test_each_failed_check_is_counted(): void {
		update_option( 'disallowed_keys', 'forbiddenword' );
		$comment_id = (int) $this->submit( true, 'A forbiddenword.' )->comment_ID;
		$this->as_role( 'administrator' );

		wp_unspam_comment( $comment_id );

		$this->assertSame(
			array(
				'total'  => 1,
				'checks' => array(
					'disallowed_list' => 1,
					'honeypot'        => 1,
				),
			),
			Spam_Folder::counts()
		);
	}

	/**
	 * Spam that Zero Spam did not hold, and restores by nobody, are never counted.
	 */
	public function test_other_spam_and_automatic_restores_do_not_count(): void {
		$other = self::factory()->comment->create( array( 'comment_approved' => 'spam' ) );
		$ours  = (int) $this->submit()->comment_ID;

		wp_set_current_user( 0 );
		wp_unspam_comment( $ours );
		$this->as_role( 'administrator' );
		wp_unspam_comment( $other );

		$this->assertSame(
			array(
				'total'  => 0,
				'checks' => array(),
			),
			Spam_Folder::counts()
		);
	}

	/**
	 * Restored without a user, as by another plugin's webhook, a held comment waits for the owner; other spam does not.
	 */
	public function test_restore_without_a_moderator_never_publishes(): void {
		$held  = (int) $this->submit()->comment_ID;
		$other = self::factory()->comment->create( array( 'comment_approved' => 'spam' ) );
		add_comment_meta( $other, '_wp_trash_meta_status', '1' );
		$this->assertSame( '1', get_comment_meta( $held, '_wp_trash_meta_status', true ) );
		wp_set_current_user( 0 );

		wp_unspam_comment( $held );
		wp_unspam_comment( $other );

		$this->assertSame( 'unapproved', wp_get_comment_status( $held ) );
		$this->assertSame( 'approved', wp_get_comment_status( $other ) );
	}

	/**
	 * A held comment sent again is accepted when it passes the checks, and takes the held one's place.
	 */
	public function test_second_try_that_passes_replaces_the_held_comment(): void {
		$held = $this->submit( true, 'My real comment.' );

		$second = $this->submit_again( $held, false );

		$this->assertInstanceOf( WP_Comment::class, $second );
		$this->assertSame( '1', $second->comment_approved );
		$this->assertNull( get_comment( (int) $held->comment_ID ) );
	}

	/**
	 * Detected again, it is a duplicate, and one held copy stays.
	 */
	public function test_second_try_that_is_detected_is_a_duplicate(): void {
		$held = $this->submit( true, 'My real comment.' );

		$second = $this->submit_again( $held, true );

		$this->assertWPError( $second );
		$this->assertSame( 'comment_duplicate', $second->get_error_code() );
		$this->assertSame( 'spam', wp_get_comment_status( (int) $held->comment_ID ) );
	}

	/**
	 * A second try that WordPress refuses for another reason does not cost the held copy.
	 */
	public function test_refused_second_try_keeps_the_held_comment(): void {
		$held = $this->submit( true, 'My real comment.' );

		$second = $this->submit_again( $held, false, 0 );

		$this->assertWPError( $second );
		$this->assertSame( 'comment_flood', $second->get_error_code() );
		$this->assertSame( 'spam', wp_get_comment_status( (int) $held->comment_ID ) );
	}

	/**
	 * A duplicate of a comment Zero Spam does not hold stays a duplicate.
	 */
	public function test_other_duplicates_stay_duplicates(): void {
		$published = $this->submit( false, 'My real comment.' );

		$this->assertSame( 'comment_duplicate', $this->submit_again( $published, false )->get_error_code() );
	}

	/**
	 * Sends a comment again, from the same person.
	 *
	 * @param WP_Comment $comment The first one.
	 * @param bool       $bot     Whether the honeypot is filled in.
	 * @param int        $minutes Minutes after the first one.
	 * @return WP_Comment|WP_Error
	 */
	private function submit_again( WP_Comment $comment, bool $bot, int $minutes = 1 ) {
		if ( $minutes > 0 ) {
			$this->age( (int) $comment->comment_ID, 0 );
		}

		$_POST = array(
			'comment_post_ID' => (string) $this->post_id,
			'author'          => $comment->comment_author,
			'email'           => $comment->comment_author_email,
			'url'             => '',
			'comment'         => $comment->comment_content,
		);
		if ( $bot ) {
			$_POST[ Utilities::get_honeypot() ] = 'filled';
		}

		return wp_handle_comment_submission( $_POST );
	}

	/**
	 * An owner's reply from an app: XML-RPC signs the user in after the filter was added. Without a user it is still checked.
	 */
	public function test_signed_in_xmlrpc_comment_is_not_checked(): void {
		require_once ABSPATH . WPINC . '/class-IXR.php';
		require_once ABSPATH . WPINC . '/class-wp-xmlrpc-server.php';
		update_option( 'disallowed_keys', 'forbiddenword' );
		add_filter( 'xmlrpc_enabled', '__return_true', 20 );
		$user    = self::factory()->user->create_and_get(
			array(
				'role'      => 'administrator',
				'user_pass' => 'app-test-only',
			)
		);
		$server  = new wp_xmlrpc_server();
		$comment = static fn( string $content ): array => array(
			'content'      => $content,
			'author'       => 'Visitor',
			'author_email' => 'visitor@example.com',
		);

		$signed_in = $server->wp_newComment( array( 1, $user->user_login, 'app-test-only', $this->post_id, $comment( 'A forbiddenword reply.' ) ) );
		$this->assertIsInt( $signed_in );
		$this->assertSame( 'approved', wp_get_comment_status( $signed_in ) );
		$this->assertSame( 0, $this->count_log_rows( array( 'log_type' => 'comment' ) ) );

		wp_set_current_user( 0 );
		$_SERVER['REMOTE_ADDR'] = '198.51.100.251';
		add_filter( 'xmlrpc_allow_anonymous_comments', '__return_true' );
		$anonymous = $server->wp_newComment( array( 1, '', '', $this->post_id, $comment( 'Another forbiddenword.' ) ) );
		$this->assertSame( 'spam', wp_get_comment_status( (int) $anonymous ) );
	}

	/**
	 * The self-test runs as an administrator and still sees the comment stopped.
	 */
	public function test_self_test_still_checks_a_signed_in_user(): void {
		$this->as_role( 'administrator' );

		$stopped = Access::intercept_termination(
			function (): void {
				$this->submit();
			}
		);

		$this->assertTrue( $stopped );
	}

	/**
	 * Deleting a held comment is not a "Not spam".
	 */
	public function test_deleting_does_not_count(): void {
		$comment_id = (int) $this->submit()->comment_ID;
		$this->as_role( 'administrator' );

		wp_delete_comment( $comment_id, true );

		$this->assertSame( 0, Spam_Folder::counts()['total'] );
	}

	/**
	 * After 30 days WordPress's daily clean-up removes held comments only.
	 */
	public function test_expiry_removes_only_old_held_comments(): void {
		$old      = (int) $this->submit()->comment_ID;
		$recent   = (int) $this->submit()->comment_ID;
		$released = (int) $this->submit()->comment_ID;
		$other    = self::factory()->comment->create( array( 'comment_approved' => 'spam' ) );
		$this->as_role( 'administrator' );
		wp_unspam_comment( $released );
		wp_spam_comment( $released );
		$this->age( $old, 30 );
		$this->age( $recent, 29 );
		$this->age( $released, 90 );
		$this->age( $other, 90 );

		do_action( 'wp_scheduled_delete' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own cron event.

		$this->assertNull( get_comment( $old ) );
		$this->assertNotNull( get_comment( $recent ) );
		$this->assertNotNull( get_comment( $released ), 'The owner marked this one as spam: it is theirs.' );
		$this->assertNotNull( get_comment( $other ), 'Zero Spam did not hold this one.' );
	}

	/**
	 * Holding makes sure WordPress's daily clean-up is scheduled.
	 */
	public function test_holding_schedules_the_daily_cleanup(): void {
		wp_clear_scheduled_hook( 'wp_scheduled_delete' );

		$this->submit();

		$this->assertNotFalse( wp_next_scheduled( 'wp_scheduled_delete' ) );
	}

	/**
	 * At the daily limit comments are refused with the block page; other spam and older ones take no room.
	 */
	public function test_flood_is_refused_after_the_daily_limit(): void {
		$ids = self::factory()->comment->create_many( Spam_Folder::DAILY_LIMIT, array( 'comment_approved' => 'spam' ) );
		$this->assertSame( 'spam', $this->submit()->comment_approved, 'Other spam does not count towards the limit.' );

		foreach ( array_slice( $ids, 1 ) as $id ) {
			add_comment_meta( $id, Spam_Folder::META, array( 'honeypot' ) );
		}

		try {
			$this->submit();
			$this->fail( 'The comment over the limit was saved.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( 403, $e->getCode() );
		}

		$this->age( $ids[1], 1 );
		$this->assertSame( 'spam', $this->submit()->comment_approved, 'There is room again a day later.' );
	}

	/**
	 * The commenter is told the comment waits for a check (200), with a way back.
	 */
	public function test_commenter_sees_the_held_page(): void {
		$comment = $this->submit();

		try {
			apply_filters( 'comment_post_redirect', get_comment_link( $comment ), $comment ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter.
			$this->fail( 'No page was shown.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( 200, $e->getCode() );
			$this->assertStringContainsString( 'waiting for a check', $e->getMessage() );
			$this->assertStringContainsString( esc_url( get_permalink( $this->post_id ) ), $e->getMessage() );
			$this->assertStringNotContainsString( $comment->comment_content, $e->getMessage() );
		}
	}

	/**
	 * Other comments are redirected as WordPress decides.
	 */
	public function test_other_comments_are_redirected(): void {
		$comment = $this->submit( false );

		$this->assertSame( 'https://example.org/x', apply_filters( 'comment_post_redirect', 'https://example.org/x', $comment ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter.
	}

	/**
	 * The spam list gets the reason column; the other lists do not.
	 */
	public function test_column_is_on_the_spam_list_only(): void {
		$columns = array(
			'author'  => 'Author',
			'comment' => 'Comment',
			'date'    => 'Date',
		);

		$this->assertSame( $columns, Spam_Folder::columns( $columns ) );

		$_REQUEST['comment_status'] = 'spam';
		$this->assertSame( array( 'author', 'comment', Spam_Folder::COLUMN, 'date' ), array_keys( Spam_Folder::columns( $columns ) ) );
	}

	/**
	 * The reason is in plain words, and unknown or hostile values are escaped.
	 */
	public function test_column_explains_and_escapes(): void {
		$held = (int) $this->submit()->comment_ID;
		$this->assertStringContainsString( 'hidden field', $this->column( $held ) );

		update_comment_meta( $held, Spam_Folder::META, array( '<script>alert(1)</script>' ) );
		$this->assertStringNotContainsString( '<script', $this->column( $held ) );

		$other = self::factory()->comment->create( array( 'comment_approved' => 'spam' ) );
		$this->assertStringContainsString( 'Not held by Zero Spam', $this->column( $other ) );
	}

	/**
	 * The spam list explains the 30 days and shows the counts.
	 */
	public function test_notice_shows_the_counts(): void {
		$comment_id = (int) $this->submit()->comment_ID;
		$this->as_role( 'administrator' );
		wp_unspam_comment( $comment_id );
		$this->admin_screen( 'edit-comments' );

		ob_start();
		Spam_Folder::notice();
		$this->assertSame( '', ob_get_clean(), 'Only on the spam list.' );

		$_REQUEST['comment_status'] = 'spam';
		ob_start();
		Spam_Folder::notice();
		$notice = (string) ob_get_clean();
		$this->assertStringContainsString( '30 days', $notice );
		$this->assertStringContainsString( 'Hidden field: 1', $notice );
	}

	/**
	 * Markup in a held comment goes through WordPress's comment filters.
	 */
	public function test_held_markup_is_filtered(): void {
		$comment = $this->submit( true, 'Hi <script>alert(1)</script><img src=x onerror=alert(1)>' );

		$this->assertStringNotContainsString( '<script', $comment->comment_content );
		$this->assertStringNotContainsString( 'onerror', $comment->comment_content );
	}

	/**
	 * Moving a held comment to the trash and back, or a mark left from a time the plugin was off, makes the spam the owner's own.
	 */
	public function test_spam_marked_by_the_owner_is_never_expired_or_counted(): void {
		$trashed = (int) $this->submit()->comment_ID;
		$stale   = self::factory()->comment->create( array( 'comment_approved' => '1' ) );
		add_comment_meta( $stale, Spam_Folder::META, array( 'honeypot' ) );
		$this->as_role( 'administrator' );

		wp_trash_comment( $trashed );
		wp_untrash_comment( $trashed );
		wp_spam_comment( $stale );
		$this->age( $trashed, 40 );
		$this->age( $stale, 40 );
		Spam_Folder::delete_expired();

		$this->assertSame( 'spam', wp_get_comment_status( $trashed ) );
		$this->assertSame( 'spam', wp_get_comment_status( $stale ) );
		wp_unspam_comment( $stale );
		$this->assertSame( 0, Spam_Folder::counts()['total'] );
	}

	/**
	 * A comment restored while the clean-up runs is kept.
	 */
	public function test_expiry_checks_each_comment_again(): void {
		$first  = (int) $this->submit()->comment_ID;
		$second = (int) $this->submit()->comment_ID;
		$this->age( $first, 41 );
		$this->age( $second, 40 );
		$this->as_role( 'administrator' );
		add_action(
			'deleted_comment',
			static function () use ( $second ): void {
				wp_unspam_comment( $second );
			}
		);

		Spam_Folder::delete_expired();

		$this->assertNull( get_comment( $first ) );
		$this->assertSame( 'approved', wp_get_comment_status( $second ) );
	}

	/**
	 * Nothing is promised on a site whose comments are not checked.
	 */
	public function test_no_notice_while_comment_protection_is_off(): void {
		$this->set_setting( 'verify_comments', false, 'comments' );
		$this->admin_screen( 'edit-comments' );
		$_REQUEST['comment_status'] = 'spam';

		ob_start();
		Spam_Folder::notice();

		$this->assertSame( '', ob_get_clean() );
	}

	/**
	 * A very long detected comment is refused, so that the daily limit also limits the space.
	 */
	public function test_very_long_comment_is_refused(): void {
		$this->expectException( WPDieException::class );
		$this->submit( true, str_repeat( 'a', Spam_Folder::MAX_BYTES + 1 ) );
	}

	/**
	 * Pingbacks can't run the browser check, and the reason says so.
	 */
	public function test_pingback_reason(): void {
		$id = self::factory()->comment->create(
			array(
				'comment_approved' => 'spam',
				'comment_type'     => 'pingback',
			)
		);
		add_comment_meta( $id, Spam_Folder::META, array( 'david_walsh' ) );

		$this->assertStringContainsString( 'from another website', $this->column( $id ) );
	}

	/**
	 * WordPress's privacy tools leave spam out; Zero Spam adds the comments it holds, and only those.
	 */
	public function test_privacy_tools_cover_held_comments(): void {
		$held  = $this->submit();
		$email = $held->comment_author_email;
		$other = self::factory()->comment->create(
			array(
				'comment_approved'     => 'spam',
				'comment_author_email' => $email,
			)
		);

		$exporters = apply_filters( 'wp_privacy_personal_data_exporters', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter.
		$export    = call_user_func( $exporters['zero-spam-held-comments']['callback'], $email, 1 );
		$this->assertCount( 1, $export['data'] );
		$this->assertTrue( $export['done'] );
		$this->assertContains( $held->comment_content, array_column( $export['data'][0]['data'], 'value' ) );

		$erasers = apply_filters( 'wp_privacy_personal_data_erasers', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter.
		$erase   = call_user_func( $erasers['zero-spam-held-comments']['callback'], $email, 1 );
		$this->assertSame( 1, $erase['items_removed'] );
		$this->assertTrue( $erase['done'] );
		$this->assertNull( get_comment( (int) $held->comment_ID ) );
		$this->assertNotNull( get_comment( $other ) );
	}
}
