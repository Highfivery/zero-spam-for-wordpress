<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- includes/class-autoloader.php maps Spam_Folder to this file name.
/**
 * Detected comments kept in WordPress's own spam folder.
 *
 * @package ZeroSpam
 */

declare( strict_types=1 );

namespace ZeroSpam\Modules\Comments;

use WP_Comment;
use ZeroSpam\Core\Front\Block_Page;
use ZeroSpam\Core\Settings;
use ZeroSpam\Core\Utilities;
use ZeroSpam\Includes\Rest\Activity_Controller;

// Security Note: Blocks direct access to the plugin PHP files.
defined( 'ABSPATH' ) || die();

/**
 * Holds detected comments, explains them to the owner and counts "Not spam".
 *
 * - A held comment is an ordinary WordPress comment with the status `spam`
 *   and the failed checks in the comment meta self::META. WordPress sends no
 *   notification for spam and filters the text as it does every comment's.
 * - The mark goes as soon as someone changes the comment's status. That is
 *   what makes the count once per comment, and what keeps the clean-up away
 *   from comments the owner marks as spam.
 * - The counts are numbers in non-autoloaded options. They never leave the
 *   site.
 * - WordPress deletes old trash but never old spam, so held comments are
 *   deleted after self::DAYS on WordPress's daily clean-up event.
 * - At most self::DAILY_LIMIT comments are held in 24 hours. The rest get the
 *   block page, so a flood cannot fill the database and a person caught in
 *   one still learns that the comment was not saved. The same goes for a
 *   comment longer than self::MAX_BYTES.
 *
 * @since 6.1.0
 */
final class Spam_Folder {

	/**
	 * Comment meta key: the checks a held comment failed (string[]).
	 */
	public const META = '_zerospam_held';

	/**
	 * Option that counts comments marked "Not spam"; each check has its own, `{OPTION}_{check}`.
	 */
	public const OPTION = 'zerospam_not_spam_comment';

	/**
	 * Days a held comment is kept.
	 */
	public const DAYS = 30;

	/**
	 * Comments held in 24 hours, at most (requests that arrive together can pass it by a few).
	 */
	public const DAILY_LIMIT = 100;

	/**
	 * Longest comment held, in bytes: about 3,000 words. WordPress itself allows 65,525.
	 */
	public const MAX_BYTES = 20000;

	/**
	 * Expired comments deleted per daily run; more than can be held in a day.
	 */
	private const DELETE_BATCH = 500;

	/**
	 * Comments per page of a personal data request.
	 */
	private const PRIVACY_BATCH = 100;

	/**
	 * Column of the spam list.
	 */
	public const COLUMN = 'zerospam_reason';

	/**
	 * The status WordPress would have given the comment being saved: '1' or '0'.
	 *
	 * @var string
	 */
	private static string $restore_status = '0';

	/**
	 * Held copy of the comment being sent again; 0 when there is none.
	 *
	 * @var int
	 */
	private static int $held_copy = 0;

	/**
	 * Adds the hooks. They stay on when comment protection or the setting is
	 * off, because comments held earlier still need them.
	 */
	public static function register(): void {
		add_filter( 'pre_comment_approved', array( self::class, 'status' ), PHP_INT_MAX, 2 );
		add_action( 'comment_post', array( self::class, 'saved' ), 10, 3 );
		add_filter( 'duplicate_comment_id', array( self::class, 'allow_second_try' ), 10, 2 );
		add_action( 'wp_insert_comment', array( self::class, 'replace_held_copy' ), 10, 2 );
		add_action( 'unspam_comment', array( self::class, 'before_unspam' ) );
		add_filter( 'comment_post_redirect', array( self::class, 'show_held_page' ), PHP_INT_MAX, 2 );
		add_action( 'transition_comment_status', array( self::class, 'status_changed' ), 10, 3 );
		add_action( 'wp_scheduled_delete', array( self::class, 'delete_expired' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'erasers' ) );

		if ( is_admin() ) {
			add_filter( 'manage_edit-comments_columns', array( self::class, 'columns' ) );
			add_action( 'manage_comments_custom_column', array( self::class, 'column' ), 10, 2 );
			add_action( 'admin_notices', array( self::class, 'notice' ) );
			add_action( 'admin_enqueue_scripts', array( self::class, 'styles' ) );
		}
	}

	/**
	 * Whether a detected comment is held: the setting is on, it is not too long and today's limit is not reached.
	 *
	 * @param array $commentdata Comment data (`preprocess_comment`).
	 */
	public static function accepts( array $commentdata ): bool {
		return 'enabled' === Settings::get_settings( 'comment_spam_folder' )
			&& strlen( (string) ( $commentdata['comment_content'] ?? '' ) ) <= self::MAX_BYTES
			&& self::held_today() < self::DAILY_LIMIT;
	}

	/**
	 * Marks the data of a comment about to be saved as held.
	 *
	 * @param array    $commentdata Comment data (`preprocess_comment`).
	 * @param string[] $checks      Failed checks.
	 * @return array
	 */
	public static function hold( array $commentdata, array $checks ): array {
		$meta = isset( $commentdata['comment_meta'] ) && is_array( $commentdata['comment_meta'] ) ? $commentdata['comment_meta'] : array();

		$meta[ self::META ]          = array_values( array_unique( array_map( 'strval', $checks ) ) );
		$commentdata['comment_meta'] = $meta;

		return $commentdata;
	}

	/**
	 * Gives a held comment the status `spam`, and remembers the one it would have had.
	 *
	 * @param int|string|\WP_Error $approved    Status WordPress and other plugins chose.
	 * @param array                $commentdata Comment data.
	 * @return int|string|\WP_Error
	 */
	public static function status( $approved, $commentdata ) {
		if ( ! is_array( $commentdata ) || ! isset( $commentdata['comment_meta'][ self::META ] ) || is_wp_error( $approved ) ) {
			return $approved;
		}

		if ( in_array( $approved, array( 'spam', 'trash' ), true ) ) {
			// A disallowed word, or another anti-spam plugin: "Not spam" overrules both, so only the site's moderation rules are left.
			$approved = check_comment(
				(string) ( $commentdata['comment_author'] ?? '' ),
				(string) ( $commentdata['comment_author_email'] ?? '' ),
				(string) ( $commentdata['comment_author_url'] ?? '' ),
				(string) ( $commentdata['comment_content'] ?? '' ),
				(string) ( $commentdata['comment_author_IP'] ?? '' ),
				(string) ( $commentdata['comment_agent'] ?? '' ),
				(string) ( $commentdata['comment_type'] ?? 'comment' )
			);
		}

		self::$restore_status = in_array( $approved, array( 1, '1', true ), true ) ? '1' : '0';

		return 'spam';
	}

	/**
	 * After a held comment is saved: stores the status "Not spam" restores.
	 *
	 * @param int        $comment_id  Comment ID.
	 * @param int|string $approved    Status it was saved with.
	 * @param array      $commentdata Comment data.
	 */
	public static function saved( $comment_id, $approved, $commentdata ): void {
		if ( ! is_array( $commentdata ) || ! isset( $commentdata['comment_meta'][ self::META ] ) ) {
			return;
		}

		$comment_id = (int) $comment_id;

		if ( 'spam' !== $approved ) {
			// Another plugin had the last word and let it through.
			delete_comment_meta( $comment_id, self::META );
			return;
		}

		// WordPress's own key: wp_unspam_comment() restores this status, and pending without it.
		add_comment_meta( $comment_id, '_wp_trash_meta_status', self::$restore_status, true );

		// WordPress schedules its clean-up only when someone opens the admin.
		if ( ! wp_next_scheduled( 'wp_scheduled_delete' ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', 'wp_scheduled_delete' );
		}
	}

	/**
	 * Lets a person send a held comment again when the new one passes the checks.
	 *
	 * WordPress would refuse the same text as a duplicate. The held copy stays
	 * until the new comment is saved, because WordPress can still refuse that
	 * one, for example when two arrive within 15 seconds.
	 *
	 * @param int|string|null $duplicate_id Comment with the same text and author.
	 * @param array           $commentdata  Comment data.
	 * @return int|string|null
	 */
	public static function allow_second_try( $duplicate_id, $commentdata ) {
		self::$held_copy = 0;

		if (
			! $duplicate_id ||
			! is_array( $commentdata ) ||
			isset( $commentdata['comment_meta'][ self::META ] ) ||
			'spam' !== wp_get_comment_status( (int) $duplicate_id ) ||
			! self::checks( (int) $duplicate_id )
		) {
			return $duplicate_id;
		}

		self::$held_copy = (int) $duplicate_id;

		return 0;
	}

	/**
	 * Deletes the held copy once the same comment is saved and is not spam itself.
	 *
	 * @param int        $comment_id Comment ID.
	 * @param WP_Comment $comment    The new comment.
	 */
	public static function replace_held_copy( $comment_id, $comment ): void {
		$held = self::$held_copy ? get_comment( self::$held_copy ) : null;

		if ( ! $held || ! $comment instanceof WP_Comment || $held->comment_content !== $comment->comment_content ) {
			return;
		}

		self::$held_copy = 0;

		if ( ! in_array( $comment->comment_approved, array( 'spam', 'trash' ), true ) ) {
			wp_delete_comment( $held, true );
		}
	}

	/**
	 * Before "Not spam": without a moderator, a held comment becomes pending, never published.
	 *
	 * Another plugin can restore spam without a user, as Akismet does when it
	 * corrects itself. That says nothing about the check that held the comment.
	 *
	 * @param int|string $comment_id Comment ID.
	 */
	public static function before_unspam( $comment_id ): void {
		$comment_id = (int) $comment_id;

		if ( self::checks( $comment_id ) && ! current_user_can( 'edit_comment', $comment_id ) ) {
			update_comment_meta( $comment_id, '_wp_trash_meta_status', '0' );
		}
	}

	/**
	 * Answers wp-comments-post.php with a page for a held comment.
	 *
	 * WordPress would send the commenter back to the post, where the comment
	 * is missing without a word. A person has to know that it waits.
	 *
	 * @param string     $location Where WordPress redirects to.
	 * @param WP_Comment $comment  The comment.
	 * @return string
	 */
	public static function show_held_page( $location, $comment ) {
		if ( $comment instanceof WP_Comment && 'spam' === $comment->comment_approved && self::checks( (int) $comment->comment_ID ) ) {
			$url = get_permalink( (int) $comment->comment_post_ID );

			Block_Page::comment_held( $url ? $url : home_url( '/' ) );
		}

		return $location;
	}

	/**
	 * Counts a held comment that someone restored, once.
	 *
	 * Runs for "Not spam", the edit screen and REST alike. A restore without
	 * a moderator (a script, another plugin's cron) takes the mark away but
	 * says nothing about a wrong block, so it is not counted.
	 *
	 * A comment that becomes spam here was marked by someone (saving a held
	 * one changes no status), so an old mark goes without counting: it may
	 * have come back from the trash, or have been approved while the plugin
	 * was off.
	 *
	 * @param string     $new_status New status.
	 * @param string     $old_status Old status.
	 * @param WP_Comment $comment    The comment.
	 */
	public static function status_changed( $new_status, $old_status, $comment ): void {
		if ( ! in_array( $new_status, array( 'approved', 'unapproved', 'spam' ), true ) || ! $comment instanceof WP_Comment ) {
			return;
		}

		$comment_id = (int) $comment->comment_ID;
		$checks     = self::checks( $comment_id );

		if ( 'spam' === $new_status ) {
			if ( $checks ) {
				delete_comment_meta( $comment_id, self::META );
			}
			return;
		}

		// Only one of two simultaneous requests deletes the row, so only one counts.
		if ( ! $checks || ! delete_comment_meta( $comment_id, self::META ) || ! current_user_can( 'edit_comment', $comment_id ) ) {
			return;
		}

		self::increment( $checks );
	}

	/**
	 * How many held comments were marked "Not spam".
	 *
	 * @return array{total: int, checks: array<string, int>} Comments, and how often each check was one of the reasons.
	 */
	public static function counts(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A handful of options by prefix, on the spam list only.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT option_name, option_value FROM %i WHERE option_name LIKE %s ORDER BY option_name LIMIT 100',
				$wpdb->options,
				$wpdb->esc_like( self::OPTION ) . '%'
			)
		);

		$counts = array(
			'total'  => 0,
			'checks' => array(),
		);

		foreach ( (array) $rows as $row ) {
			if ( self::OPTION === $row->option_name ) {
				$counts['total'] = (int) $row->option_value;
			} else {
				$counts['checks'][ substr( $row->option_name, strlen( self::OPTION ) + 1 ) ] = (int) $row->option_value;
			}
		}

		return $counts;
	}

	/**
	 * Deletes comments held more than self::DAYS ago. Only marked ones that are still spam.
	 */
	public static function delete_expired(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Once a day from cron; get_comments() leaves out types other plugins hide, such as product reviews.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT c.comment_ID FROM %i c INNER JOIN %i m ON m.comment_id = c.comment_ID AND m.meta_key = %s WHERE c.comment_approved = 'spam' AND c.comment_date_gmt < %s ORDER BY c.comment_date_gmt LIMIT %d",
				$wpdb->comments,
				$wpdb->commentmeta,
				self::META,
				gmdate( 'Y-m-d H:i:s', time() - self::DAYS * DAY_IN_SECONDS ),
				self::DELETE_BATCH
			)
		);

		foreach ( $ids as $id ) {
			// Look again: someone may have restored it since the query. Without "force", WordPress deletes spam for good but only trashes an approved comment.
			clean_comment_cache( (int) $id );
			if ( 'spam' === wp_get_comment_status( (int) $id ) && self::checks( (int) $id ) ) {
				wp_delete_comment( (int) $id );
			}
		}
	}

	/**
	 * Adds held comments to WordPress's personal data export, which leaves spam out.
	 *
	 * @param array $exporters Exporters.
	 * @return array
	 */
	public static function exporters( $exporters ) {
		$exporters['zero-spam-held-comments'] = array(
			'exporter_friendly_name' => __( 'Comments held by Zero Spam', 'zero-spam' ),
			'callback'               => array( self::class, 'export' ),
		);

		return $exporters;
	}

	/**
	 * Adds held comments to WordPress's personal data erasure, which leaves spam out.
	 *
	 * @param array $erasers Erasers.
	 * @return array
	 */
	public static function erasers( $erasers ) {
		$erasers['zero-spam-held-comments'] = array(
			'eraser_friendly_name' => __( 'Comments held by Zero Spam', 'zero-spam' ),
			'callback'             => array( self::class, 'erase' ),
		);

		return $erasers;
	}

	/**
	 * Exports a person's held comments.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page.
	 * @return array{data: array, done: bool}
	 */
	public static function export( $email, $page = 1 ): array {
		$comments = self::held_by( (string) $email, (int) $page );
		$data     = array();

		foreach ( $comments as $comment ) {
			$fields = array(
				__( 'Name', 'zero-spam' )       => $comment->comment_author,
				__( 'Email', 'zero-spam' )      => $comment->comment_author_email,
				__( 'Website', 'zero-spam' )    => $comment->comment_author_url,
				__( 'IP address', 'zero-spam' ) => $comment->comment_author_IP,
				__( 'Browser', 'zero-spam' )    => $comment->comment_agent,
				__( 'Date', 'zero-spam' )       => $comment->comment_date,
				__( 'Comment', 'zero-spam' )    => $comment->comment_content,
			);
			$item   = array();
			foreach ( array_filter( $fields ) as $name => $value ) {
				$item[] = array(
					'name'  => $name,
					'value' => $value,
				);
			}

			$data[] = array(
				'group_id'    => 'zero-spam-held-comments',
				'group_label' => __( 'Comments held as possible spam', 'zero-spam' ),
				'item_id'     => 'comment-' . $comment->comment_ID,
				'data'        => $item,
			);
		}

		return array(
			'data' => $data,
			'done' => count( $comments ) < self::PRIVACY_BATCH,
		);
	}

	/**
	 * Deletes a person's held comments.
	 *
	 * @param string $email Email address.
	 * @return array{items_removed: int, items_retained: int, messages: string[], done: bool}
	 */
	public static function erase( $email ): array {
		// Always the first page: the ones before it are gone.
		$comments = self::held_by( (string) $email, 1 );
		$removed  = 0;

		foreach ( $comments as $comment ) {
			$removed += wp_delete_comment( $comment, true ) ? 1 : 0;
		}

		$retained = count( $comments ) - $removed;

		return array(
			'items_removed'  => $removed,
			'items_retained' => $retained,
			'messages'       => $retained > 0 ? array( __( 'Some comments held by Zero Spam could not be deleted.', 'zero-spam' ) ) : array(),
			'done'           => $retained > 0 || count( $comments ) < self::PRIVACY_BATCH,
		);
	}

	/**
	 * A page of the comments held from an email address.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page.
	 * @return WP_Comment[]
	 */
	private static function held_by( string $email, int $page ): array {
		if ( '' === $email ) {
			return array();
		}

		return get_comments(
			array(
				'author_email' => $email,
				'status'       => 'spam',
				'meta_key'     => self::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Privacy requests only, narrowed by the email index.
				'number'       => self::PRIVACY_BATCH,
				'paged'        => max( 1, $page ),
				'orderby'      => 'comment_ID',
				'order'        => 'ASC',
			)
		);
	}

	/**
	 * Adds the reason column to the spam list.
	 *
	 * @param array<string, string> $columns Columns.
	 * @return array<string, string>
	 */
	public static function columns( $columns ) {
		if ( ! is_array( $columns ) || ! self::is_spam_list() ) {
			return $columns;
		}

		$with = array();
		foreach ( $columns as $key => $label ) {
			$with[ $key ] = $label;

			if ( 'comment' === $key ) {
				$with[ self::COLUMN ] = __( 'Why Zero Spam held it', 'zero-spam' );
			}
		}

		return $with;
	}

	/**
	 * Prints why a comment was held.
	 *
	 * @param string     $column     Column name.
	 * @param int|string $comment_id Comment ID.
	 */
	public static function column( $column, $comment_id ): void {
		if ( self::COLUMN !== $column ) {
			return;
		}

		$checks = self::checks( (int) $comment_id );

		if ( ! $checks ) {
			echo '<span aria-hidden="true">&mdash;</span><span class="screen-reader-text">' . esc_html__( 'Not held by Zero Spam', 'zero-spam' ) . '</span>';
			return;
		}

		$from_a_site = in_array( get_comment_type( (int) $comment_id ), array( 'pingback', 'trackback' ), true );

		foreach ( $checks as $check ) {
			$reason = $from_a_site && 'david_walsh' === $check
				? __( 'This is a link notice from another website, not a comment from a person. The browser check can’t run for these.', 'zero-spam' )
				: self::reason( $check );

			echo '<p>' . esc_html( $reason ) . '</p>';
		}
	}

	/**
	 * Explains the held comments above the spam list, with the "Not spam" counts.
	 */
	public static function notice(): void {
		$screen = get_current_screen();

		if ( ! $screen || 'edit-comments' !== $screen->id || ! self::is_spam_list() ) {
			return;
		}

		$counts = self::counts();

		$holding = 'enabled' === Settings::get_settings( 'verify_comments' ) && 'enabled' === Settings::get_settings( 'comment_spam_folder' );

		if ( 0 === $counts['total'] && ! $holding ) {
			return;
		}

		$checks = array();
		foreach ( $counts['checks'] as $check => $count ) {
			/* translators: 1: name of a spam check, 2: number of comments. */
			$checks[] = sprintf( __( '%1$s: %2$s', 'zero-spam' ), self::name( (string) $check ), number_format_i18n( $count ) );
		}
		?>
		<div class="notice notice-info">
			<p>
				<?php
				printf(
					/* translators: %d: number of days. */
					esc_html__( 'Zero Spam keeps the comments it detects here for up to %d days, then deletes them. If one is from a real person, choose “Not Spam”.', 'zero-spam' ),
					(int) self::DAYS
				);
				?>
			</p>
			<?php if ( $counts['total'] > 0 ) : ?>
				<p>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: number of comments. */
							_n( '%s held comment has been marked “Not Spam” so far.', '%s held comments have been marked “Not Spam” so far.', $counts['total'], 'zero-spam' ),
							number_format_i18n( $counts['total'] )
						)
					);
					echo ' ';
					/* translators: %s: list of checks with a number each, such as "Hidden field: 2, Browser check: 1". */
					echo esc_html( sprintf( __( 'What had held them: %s.', 'zero-spam' ), implode( ', ', $checks ) ) );
					?>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Keeps the reason column narrow, so the comment stays readable.
	 *
	 * @param string $hook_suffix Admin page.
	 */
	public static function styles( $hook_suffix ): void {
		if ( 'edit-comments.php' === $hook_suffix && self::is_spam_list() ) {
			wp_add_inline_style( 'common', '.fixed .column-' . self::COLUMN . '{width:18%}' );
		}
	}

	/**
	 * Whether the request is for the spam list of the Comments screen.
	 */
	private static function is_spam_list(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Chooses what to show, as WP_Comments_List_Table does; changes nothing.
		return isset( $_REQUEST['comment_status'] ) && 'spam' === $_REQUEST['comment_status'];
	}

	/**
	 * The checks a held comment failed; empty when Zero Spam does not hold it.
	 *
	 * @param int $comment_id Comment ID.
	 * @return string[]
	 */
	private static function checks( int $comment_id ): array {
		$checks = get_comment_meta( $comment_id, self::META, true );

		return is_array( $checks ) ? array_values( array_filter( $checks, 'is_string' ) ) : array();
	}

	/**
	 * Comments held in the last 24 hours, counted up to the limit.
	 */
	private static function held_today(): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Only when a comment was detected; stops at the limit, and a cached number would let a flood pass it.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM ( SELECT c.comment_ID FROM %i c INNER JOIN %i m ON m.comment_id = c.comment_ID AND m.meta_key = %s WHERE c.comment_approved = 'spam' AND c.comment_date_gmt > %s LIMIT %d ) held",
				$wpdb->comments,
				$wpdb->commentmeta,
				self::META,
				gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ),
				self::DAILY_LIMIT
			)
		);
	}

	/**
	 * Adds one to the total and to each check, in one statement so that clicks at the same moment all count.
	 *
	 * @param string[] $checks Failed checks.
	 */
	private static function increment( array $checks ): void {
		global $wpdb;

		$names = array( self::OPTION );
		foreach ( $checks as $check ) {
			$names[] = self::OPTION . '_' . substr( sanitize_key( $check ), 0, 100 );
		}

		foreach ( array_unique( $names ) as $name ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- update_option() reads, then writes, and would lose one of two simultaneous clicks.
			$added = $wpdb->query( $wpdb->prepare( "INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, '1', 'off') ON DUPLICATE KEY UPDATE option_value = option_value + 1", $wpdb->options, $name ) );
			wp_cache_delete( $name, 'options' );

			if ( false === $added ) {
				Utilities::log( "A “Not Spam” click could not be counted ({$name}): {$wpdb->last_error}" );
			}
		}

		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * Short name of a check, for the counts.
	 *
	 * @param string $check Check.
	 */
	private static function name( string $check ): string {
		switch ( $check ) {
			case 'honeypot':
				return __( 'Hidden field', 'zero-spam' );
			case 'david_walsh':
				return __( 'Browser check', 'zero-spam' );
			case 'david_walsh_expired':
				return __( 'Browser check (expired)', 'zero-spam' );
			case 'david_walsh_exhausted':
				return __( 'Browser check (used too often)', 'zero-spam' );
			case 'david_walsh_invalid':
				return __( 'Browser check (wrong key)', 'zero-spam' );
			case 'invalid_email':
				return __( 'Email address', 'zero-spam' );
			case 'disallowed_list':
				return __( 'Disallowed words', 'zero-spam' );
		}

		return Activity_Controller::failed_label( $check );
	}

	/**
	 * Why a check held a comment, in plain words.
	 *
	 * @param string $check Check.
	 */
	private static function reason( string $check ): string {
		switch ( $check ) {
			case 'honeypot':
				return __( 'A hidden field was filled in. People can’t see that field, so this is usually a bot.', 'zero-spam' );
			case 'david_walsh':
				return __( 'The browser check did not run. This is usually a bot, but it also happens to people who turned JavaScript off.', 'zero-spam' );
			case 'david_walsh_expired':
				return __( 'The browser check had expired. This can happen to a person who kept the page open for a long time.', 'zero-spam' );
			case 'david_walsh_exhausted':
				return __( 'The same browser check was used too many times.', 'zero-spam' );
			case 'david_walsh_invalid':
				return __( 'The browser check gave a wrong answer.', 'zero-spam' );
			case 'invalid_email':
				return __( 'The email address doesn’t look valid.', 'zero-spam' );
			case 'blocked_email_domain':
				return __( 'The email address is on a domain you block.', 'zero-spam' );
			case 'disallowed_list':
				return __( 'It matches an entry in your disallowed words.', 'zero-spam' );
			case 'stop_forum_spam_email':
				return __( 'Stop Forum Spam lists the email address as a spammer’s.', 'zero-spam' );
			case 'stop_forum_spam_ip':
				return __( 'Stop Forum Spam lists the IP address as a spammer’s.', 'zero-spam' );
		}

		return Activity_Controller::failed_label( $check );
	}
}
