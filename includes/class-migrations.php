<?php
/**
 * Migrations class
 *
 * Handles one-time data migrations that run exactly once per site.
 * Each migration is tracked by a unique key in the `zerospam_completed_migrations` option.
 *
 * @package ZeroSpam
 */

namespace ZeroSpam\Includes;

// Security Note: Blocks direct access to the plugin PHP files.
defined( 'ABSPATH' ) || die();

/**
 * Migrations
 *
 * Lightweight migration runner that replaces the legacy Updates class.
 * Migrations are registered in order and each runs exactly once,
 * tracked by unique string keys.
 */
class Migrations {

	/**
	 * Option name for tracking completed migrations.
	 *
	 * @var string
	 */
	const COMPLETED_OPTION = 'zerospam_completed_migrations';

	/**
	 * Option name for the settings review admin notice.
	 *
	 * @var string
	 */
	const SETTINGS_REVIEW_NOTICE_OPTION = 'zerospam_show_settings_review_notice';

	/**
	 * Option holding when proxy-aware IP detection started on this site (site
	 * time, Y-m-d H:i:s, the format of the log's `date_recorded`).
	 *
	 * @var string
	 */
	const PROXY_DETECTION_SINCE_OPTION = 'zerospam_proxy_detection_since';

	/**
	 * Lock option of the canonicalize_blocked_ips() migration.
	 *
	 * @var string
	 */
	const BLOCKED_IP_LOCK_OPTION = 'zerospam_migration_lock_canonical_blocked_ips';

	/**
	 * Option holding the last blocked_id canonicalize_blocked_ips() processed.
	 *
	 * @var string
	 */
	const BLOCKED_IP_CURSOR_OPTION = 'zerospam_migration_cursor_canonical_blocked_ips';

	/**
	 * Site option (sitemeta on a network) listing the network-wide migrations
	 * that have run, so they run once per network rather than once per site.
	 *
	 * @var string
	 */
	const NETWORK_COMPLETED_OPTION = 'zerospam_network_completed_migrations';

	/**
	 * Lock option of the network-wide migrations, held in the main site's
	 * options table (sitemeta has no unique key to lock on).
	 *
	 * @var string
	 */
	const NETWORK_LOCK_OPTION = 'zerospam_migration_lock_network';

	/**
	 * Copy of the 5.x settings taken before the 6.0 migrations: a
	 * non-autoloaded option on each site, and a site option of the same name
	 * for the network values. Removed in 6.1.
	 *
	 * @var string
	 */
	const BACKUP_5X_OPTION = 'zerospam_backup_5x';

	/**
	 * The network settings store used by the REST settings route before 6.0.
	 * Merged into `zerospam_network_settings` and left in place, unread and
	 * unwritten, so a downgrade to 5.7.x still finds it. Removed in 6.1.
	 *
	 * @var string
	 */
	const LEGACY_NETWORK_OPTION = 'zero-spam-network-zerospam';

	/**
	 * Seconds after which a migration lock is considered stale.
	 *
	 * @var int
	 */
	const MIGRATION_LOCK_TTL = 300;

	/**
	 * Keys the 5.x built-in network templates used that no setting has
	 * (build plan §4): applying a template stored them as network values
	 * that changed nothing. `v6_template_orphans` removes exactly these.
	 *
	 * @var string[]
	 */
	const TEMPLATE_ORPHAN_KEYS = array(
		'comments_enabled',
		'comments_log_flagged_attempts',
		'registrations_enabled',
		'registrations_log_flagged_attempts',
		'cf7_enabled',
		'cf7_log_flagged_attempts',
		'wpforms_enabled',
		'wpforms_log_flagged_attempts',
		'gravityforms_enabled',
		'gravityforms_log_flagged_attempts',
		'fluentform_enabled',
		'fluentform_log_flagged_attempts',
		'woocommerce_enabled',
		'woocommerce_log_flagged_attempts',
		'api_monitoring_enabled',
		'api_daily_limit',
		'api_hourly_limit',
		'api_anomaly_detection',
	);

	/**
	 * Rows read per query by canonicalize_blocked_ips().
	 *
	 * @var int
	 */
	public int $blocked_ip_batch_size = 500;

	/**
	 * Rows canonicalize_blocked_ips() reads per request before resuming later.
	 *
	 * @var int
	 */
	public int $blocked_ip_row_budget = 2000;

	/**
	 * Seconds canonicalize_blocked_ips() spends per request before resuming later.
	 *
	 * @var float
	 */
	public float $blocked_ip_time_budget = 2.0;

	/**
	 * Where the usage table's cleaning has got to.
	 *
	 * @var string
	 */
	private const USAGE_CURSOR_OPTION = 'zerospam_usage_clean_cursor';

	/**
	 * Row IDs of the usage table cleaned per request.
	 *
	 * @var int
	 */
	private static int $usage_batch = 5000;

	/**
	 * Lock option of the log_secrets() migration.
	 *
	 * @var string
	 */
	private const LOG_SECRETS_LOCK_OPTION = 'zerospam_migration_lock_log_secrets';

	/**
	 * Option holding the last log_id log_secrets() processed.
	 *
	 * @var string
	 */
	private const LOG_SECRETS_CURSOR_OPTION = 'zerospam_migration_cursor_log_secrets';

	/**
	 * Log entries log_secrets() reads per request before resuming later.
	 *
	 * @var int
	 */
	public int $log_secrets_batch_size = 500;

	/**
	 * Bytes above which log_secrets() empties an entry instead of reading it:
	 * decoding it could take more memory than the site has.
	 *
	 * @var int
	 */
	public int $log_secrets_max_bytes = 1048576;

	/**
	 * Seconds log_secrets() spends per request before resuming later.
	 *
	 * @var float
	 */
	public float $log_secrets_time_budget = 1.0;

	/**
	 * The settings that held an old default message, by module.
	 *
	 * @var array<string, string[]>
	 */
	private const SPAM_MESSAGE_SETTINGS = array(
		'comments'       => array( 'comment_spam_message' ),
		'contactform7'   => array( 'contactform7_spam_message' ),
		'fluent_form'    => array( 'fluentforms_spam_message' ),
		'formidable'     => array( 'formidable_spam_message' ),
		'givewp'         => array( 'givewp_spam_message' ),
		'login'          => array( 'login_spam_message' ),
		'mailchimp4wp'   => array( 'mailchimp4wp_spam_message' ),
		'registration'   => array( 'registration_spam_message' ),
		'woocommerce'    => array( 'woocommerce_registration_spam_message' ),
		'wp-user-avatar' => array( 'wp_user_avatar_spam_message' ),
		'wpforms'        => array( 'wpforms_spam_message' ),
	);

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_action( 'init', array( $this, 'run' ) );
	}

	/**
	 * Run any pending migrations.
	 *
	 * Iterates through registered migrations in order, executing any
	 * that have not yet been marked as completed. Always updates the
	 * plugin version tracker after processing.
	 */
	public function run() {
		$completed  = $this->get_completed();
		$migrations = $this->get_migrations();
		$ran_any    = false;

		foreach ( $migrations as $key => $callable ) {
			if ( in_array( $key, $completed, true ) ) {
				continue;
			}

			$result = call_user_func( $callable );

			if ( false !== $result ) {
				$this->mark_completed( $key );
				$ran_any = true;
			}
		}

		// Always track the current plugin version, regardless of whether
		// migrations ran. This fixes the original bug where version tracking
		// was gated inside a conditional block.
		update_option( 'zero-spam-last-update', ZEROSPAM_VERSION );

		/**
		 * Fires after the plugin has been updated to a new version.
		 *
		 * Only fires when migrations were executed during this request.
		 *
		 * @param string $version The current plugin version.
		 */
		if ( $ran_any ) {
			do_action( 'zerospam_plugin_updated', ZEROSPAM_VERSION );
		}
	}

	/**
	 * Get the ordered list of registered migrations.
	 *
	 * Each migration is keyed by a unique string identifier and maps
	 * to a callable. Migrations run in the order they appear here.
	 * New migrations should be appended to the end of the array.
	 *
	 * @return array<string, callable> Associative array of migration key => callable.
	 */
	private function get_migrations() {
		return array(
			'legacy_options_to_modules_v5' => array( $this, 'migrate_legacy_options' ),
			'share_detection_cron_cleanup' => array( $this, 'remove_share_detection_cron_events' ),
			'davidwalsh_signed_tokens'     => array( '\\ZeroSpam\\Modules\\DavidWalsh\\DavidWalsh', 'start_legacy_grace_period' ),
			'geolocation_header_cache'     => array( $this, 'clear_geolocation_cache' ),
			'proxy_detection_since'        => array( $this, 'record_proxy_detection_since' ),
			'canonical_blocked_ips'        => array( $this, 'canonicalize_blocked_ips' ),
			// Stays pending until an administrator loads the site, see Admin_Safe_IPs::migrate().
			'admin_safe_ip'                => array( \ZeroSpam\Core\Admin_Safe_IPs::class, 'migrate' ),
			'v6_backup_5x'                 => array( $this, 'backup_5x_settings' ),
			'v6_network_store'             => array( $this, 'merge_network_store' ),
			'v6_security_switches'         => array( $this, 'security_switches' ),
			'v6_uninstall_flag'            => array( $this, 'uninstall_flag' ),
			'v6_thresholds_sanitize'       => array( $this, 'sanitize_thresholds' ),
			// Upgraded sites show "What's new in 6.0" once per administrator; fresh installs get first-run setup instead.
			'v6_whats_new'                 => array( \ZeroSpam\Core\Admin\Onboarding::class, 'migrate_whats_new' ),
			'v6_template_orphans'          => array( $this, 'remove_template_orphans' ),
			'v6_dismissals'                => array( $this, 'move_dismissals' ),
			'v6_allowlist_follows_network' => array( $this, 'allowlist_follows_network' ),
			'v6_remove_google_api'         => array( $this, 'remove_google_api' ),
			'v6_spam_message_wording'      => array( $this, 'spam_message_wording' ),
			'v6_usage_endpoint_privacy'    => array( $this, 'usage_endpoint_privacy' ),
			'v6_blocked_domains_option'    => array( $this, 'blocked_domains_own_option' ),
			'log_secrets'                  => array( $this, 'log_secrets' ),
		);
	}

	/**
	 * Get the list of completed migration keys.
	 *
	 * @return array List of completed migration key strings.
	 */
	private function get_completed() {
		$completed = get_option( self::COMPLETED_OPTION, array() );

		return is_array( $completed ) ? $completed : array();
	}

	/**
	 * Mark a migration as completed.
	 *
	 * @param string $key The unique migration key.
	 */
	private function mark_completed( $key ) {
		$completed   = $this->get_completed();
		$completed[] = $key;

		update_option( self::COMPLETED_OPTION, array_unique( $completed ), true );
	}

	/**
	 * Remove the per-detection cron events scheduled before 5.7.10.
	 *
	 * Earlier versions scheduled a `zerospam_async_share_detection` event for
	 * every detection, with the raw detection data as its argument. On busy
	 * sites thousands of them built up in the autoloaded `cron` option.
	 * Detections are now queued and sent by a single event.
	 *
	 * @return true
	 */
	public function remove_share_detection_cron_events() {
		wp_unschedule_hook( 'zerospam_async_share_detection' );

		return true;
	}

	/**
	 * Clear cached geolocation data.
	 *
	 * Before 5.7.12 the country from `CF-IPCountry`/`X-Forwarded-Country` was
	 * trusted from any visitor and cached by IP for a week, so a visitor could
	 * pick the country cached for their IP.
	 *
	 * @return true
	 */
	public function clear_geolocation_cache() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_zerospam_geo_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_zerospam_geo_' ) . '%'
			)
		);

		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
			wp_cache_flush_group( 'transient' );
		}

		return true;
	}

	/**
	 * Record when proxy-aware IP detection started.
	 *
	 * Before this version every visitor behind a CDN or proxy was logged with
	 * the proxy's address. The shared-IP warning (Admin\Shared_IP_Warning)
	 * only looks at detections logged after this moment, so those older rows
	 * (for example Cloudflare edge addresses) never trigger it. An existing
	 * value is kept.
	 *
	 * @return true
	 */
	public function record_proxy_detection_since() {
		add_option( self::PROXY_DETECTION_SINCE_OPTION, current_time( 'mysql' ), '', false );

		return true;
	}

	/**
	 * Rewrite blocked IPv6 addresses in canonical form.
	 *
	 * Visitor addresses are now reported in canonical form
	 * (User::normalize_ip(): lowercase, compressed IPv6, IPv4 for IPv4-mapped
	 * addresses) and blocks are looked up and stored that way. A block saved
	 * from a server that reported `2001:DB8:0:0:0:0:0:1` would otherwise stop
	 * matching that visitor.
	 *
	 * Only rows whose address contains a colon can be non-canonical. They are
	 * read in primary-key batches; each batch's colliding rows are found with
	 * one query and resolved in PHP (the longer-lasting block is kept), and
	 * rows are then updated or deleted by ID. The work is spread over requests:
	 * after a row or time budget the cursor is saved and the migration
	 * returns false, so it resumes on the next request and is only marked
	 * complete once the table has been fully processed. A lock keeps
	 * concurrent requests from doing the same work.
	 *
	 * @return bool True when done, false to resume on a later request.
	 */
	public function canonicalize_blocked_ips() {
		global $wpdb;

		$table = $wpdb->prefix . DB::$tables['blocked'];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time migration.
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			delete_option( self::BLOCKED_IP_CURSOR_OPTION );

			return true;
		}

		if ( ! self::acquire_lock( self::BLOCKED_IP_LOCK_OPTION ) ) {
			return false;
		}

		try {
			return $this->canonicalize_blocked_ip_batches( $table );
		} finally {
			delete_option( self::BLOCKED_IP_LOCK_OPTION );
		}
	}

	/**
	 * Processes batches of blocked rows until the table is done or the budget
	 * is spent.
	 *
	 * @param string $table Blocked table name.
	 * @return bool True when the table is done.
	 */
	private function canonicalize_blocked_ip_batches( string $table ): bool {
		global $wpdb;

		$cursor    = (int) get_option( self::BLOCKED_IP_CURSOR_OPTION, 0 );
		$started   = microtime( true );
		$processed = 0;

		while ( true ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time migration, primary-key bounded batch.
			$rows = (array) $wpdb->get_results(
				$wpdb->prepare(
					'SELECT blocked_id, user_ip, blocked_type, end_block FROM %i WHERE blocked_id > %d AND user_ip LIKE %s ORDER BY blocked_id ASC LIMIT %d',
					$table,
					$cursor,
					'%' . $wpdb->esc_like( ':' ) . '%',
					$this->blocked_ip_batch_size
				),
				ARRAY_A
			);

			if ( $rows ) {
				$this->canonicalize_blocked_ip_rows( $table, $rows );

				$last       = end( $rows );
				$cursor     = (int) $last['blocked_id'];
				$processed += count( $rows );
			}

			if ( count( $rows ) < $this->blocked_ip_batch_size ) {
				delete_option( self::BLOCKED_IP_CURSOR_OPTION );

				return true;
			}

			if ( $processed >= $this->blocked_ip_row_budget || microtime( true ) - $started >= $this->blocked_ip_time_budget ) {
				update_option( self::BLOCKED_IP_CURSOR_OPTION, $cursor, false );

				return false;
			}
		}
	}

	/**
	 * Rewrites one batch of rows, merging rows that share an address.
	 *
	 * @param string                           $table Blocked table name.
	 * @param array<int, array<string, mixed>> $rows  Rows (blocked_id, user_ip, blocked_type, end_block).
	 */
	private function canonicalize_blocked_ip_rows( string $table, array $rows ): void {
		global $wpdb;

		// Non-canonical rows of this batch, by canonical address. PHP compares
		// case-sensitively, so a case-only difference counts as non-canonical.
		$groups = array();
		foreach ( $rows as $row ) {
			$canonical = \ZeroSpam\Core\User::normalize_ip( (string) $row['user_ip'] );
			if ( '' !== $canonical && $canonical !== $row['user_ip'] ) {
				$groups[ $canonical ][ (int) $row['blocked_id'] ] = $row;
			}
		}

		if ( ! $groups ) {
			return;
		}

		// Every other row of those addresses, in one query (MySQL's
		// case-insensitive collation also returns case-only variants).
		$addresses    = array_map( 'strval', array_keys( $groups ) );
		$placeholders = implode( ', ', array_fill( 0, count( $addresses ), '%s' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One-time migration; $placeholders only holds "%s" placeholders, one per bound address.
		$others = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT blocked_id, user_ip, blocked_type, end_block FROM %i WHERE user_ip IN ( {$placeholders} )",
				array_merge( array( $table ), $addresses )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		foreach ( $others as $row ) {
			$canonical = \ZeroSpam\Core\User::normalize_ip( (string) $row['user_ip'] );
			if ( isset( $groups[ $canonical ] ) ) {
				$groups[ $canonical ][ (int) $row['blocked_id'] ] = $row;
			}
		}

		foreach ( $groups as $canonical => $group ) {
			$canonical = (string) $canonical;

			// Keep the longer-lasting block; on a tie, a row already in
			// canonical form, then the oldest.
			uasort(
				$group,
				static function ( array $a, array $b ) use ( $canonical ): int {
					return array( self::block_ends_at( $b ), $b['user_ip'] === $canonical, - (int) $b['blocked_id'] )
						<=> array( self::block_ends_at( $a ), $a['user_ip'] === $canonical, - (int) $a['blocked_id'] );
				}
			);

			$keeper = reset( $group );
			$drop   = array_map( 'intval', array_slice( array_keys( $group ), 1 ) );

			if ( $drop ) {
				$ids = implode( ', ', array_fill( 0, count( $drop ), '%d' ) );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One-time migration; $ids only holds "%d" placeholders, one per bound ID.
				$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE blocked_id IN ( {$ids} )", array_merge( array( $table ), $drop ) ) );
			}

			if ( $keeper['user_ip'] !== $canonical ) {
				$wpdb->update( $table, array( 'user_ip' => $canonical ), array( 'blocked_id' => (int) $keeper['blocked_id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time migration, by primary key.
			}
		}
	}

	/**
	 * Takes a lock held in an option, so only one request runs a migration.
	 *
	 * The lock row is inserted with INSERT IGNORE rather than add_option(),
	 * which is not atomic (it checks, then inserts with ON DUPLICATE KEY
	 * UPDATE): with INSERT IGNORE exactly one
	 * request inserts it. A lock older than MIGRATION_LOCK_TTL is stale (its
	 * request died) and is replaced.
	 *
	 * @since 6.1.0 Public, for Onboarding::apply_recommended().
	 *
	 * @param string $name Lock option name.
	 * @return bool Whether this request holds the lock.
	 */
	public static function acquire_lock( string $name ): bool {
		global $wpdb;

		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic lock; see the docblock.
			$inserted = $wpdb->query(
				$wpdb->prepare(
					"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')",
					$name,
					(string) time()
				)
			);

			if ( 1 === $inserted ) {
				wp_cache_delete( $name, 'options' );
				wp_cache_delete( 'notoptions', 'options' );

				return true;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the lock without the options cache.
			$since = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );

			if ( time() - (int) $since < self::MIGRATION_LOCK_TTL ) {
				return false;
			}

			// Stale: remove that lock only (another request may have replaced it), then try again.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic compare-and-delete of a stale lock.
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, $since ) );
		}

		return false;
	}

	/**
	 * When a block ends, for comparing two blocks of the same address.
	 *
	 * @param array<string, mixed> $block Blocked table row.
	 * @return int Unix time; PHP_INT_MAX for a permanent block, 0 for a
	 *             temporary block without an end date (it never applies).
	 */
	private static function block_ends_at( array $block ): int {
		if ( 'temporary' !== ( $block['blocked_type'] ?? '' ) ) {
			return PHP_INT_MAX;
		}

		return empty( $block['end_block'] ) ? 0 : (int) strtotime( (string) $block['end_block'] );
	}

	/**
	 * Migrate legacy `wpzerospam` option to per-module options.
	 *
	 * This is the one-time migration that replaces the broken logic in the
	 * old Updates class. The old code ran on every plugin update and overwrote
	 * current user settings with stale values from the legacy option.
	 *
	 * This migration:
	 * 1. Reads the legacy `wpzerospam` option.
	 * 2. For each module, merges legacy values into the current per-module
	 *    option — but only for keys that are MISSING from the current option.
	 *    Existing user settings are never overwritten.
	 * 3. Deletes the legacy option and flushes relevant caches.
	 * 4. Flags a one-time admin notice so users can verify their settings.
	 *
	 * @return bool True if migration ran (whether or not legacy data existed).
	 */
	public function migrate_legacy_options() {
		$old_settings = get_option( 'wpzerospam' );

		// No legacy option — nothing to migrate, but migration is complete.
		if ( ! $old_settings || ! is_array( $old_settings ) ) {
			return true;
		}

		$modules = \ZeroSpam\Core\Settings::get_settings_by_module();

		foreach ( $modules as $module => $settings ) {
			// Read the CURRENT per-module option — these are the user's live settings.
			$current_module_settings = get_option( "zero-spam-$module", array() );

			if ( ! is_array( $current_module_settings ) ) {
				$current_module_settings = array();
			}

			$updated = false;

			foreach ( $settings as $key => $attr ) {
				// Skip settings that already exist in the current module option.
				// This is the critical fix: never overwrite what the user has configured.
				if ( array_key_exists( $key, $current_module_settings ) ) {
					continue;
				}

				// Only migrate keys that exist and are non-empty in the legacy option.
				if ( ! empty( $old_settings[ $key ] ) ) {
					$current_module_settings[ $key ] = $old_settings[ $key ];
					$updated                         = true;
				}
			}

			if ( $updated ) {
				update_option( "zero-spam-$module", $current_module_settings, true );
			}
		}

		// Delete the legacy option — this closes the door permanently.
		delete_option( 'wpzerospam' );

		// Flush object caches to handle Redis/Memcached environments where
		// the deleted option could persist in memory.
		wp_cache_delete( 'wpzerospam', 'options' );
		wp_cache_delete( 'alloptions', 'options' );

		// 5.x also flagged a "review your settings" notice here; that notice was removed in 6.0.0.

		return true;
	}

	/**
	 * Copies the 5.x settings before 6.0 changes anything.
	 *
	 * Every `zero-spam-*` option of the site goes into the non-autoloaded
	 * option `zerospam_backup_5x`; on a network, `zerospam_network_settings`
	 * and the `zero-spam-network-*` options go once into the site option of
	 * the same name (on a single site they are ordinary options and go into
	 * the site's copy). An existing copy is never replaced, so running this
	 * again changes nothing.
	 *
	 * @since 6.0.0
	 *
	 * @return bool False to try again on a later request (another request
	 *              holds the network lock).
	 */
	public function backup_5x_settings(): bool {
		global $wpdb;

		if ( false === get_option( self::BACKUP_5X_OPTION ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time migration, bounded.
			$rows = (array) $wpdb->get_results(
				$wpdb->prepare(
					"SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name ASC LIMIT 500",
					$wpdb->esc_like( 'zero-spam-' ) . '%'
				),
				ARRAY_A
			);

			$options = array();
			foreach ( $rows as $row ) {
				$options[ (string) $row['option_name'] ] = maybe_unserialize( $row['option_value'] );
			}

			if ( ! is_multisite() ) {
				$options = array_merge( $options, self::network_options_to_back_up() );
			}

			if ( $options ) {
				add_option( self::BACKUP_5X_OPTION, self::backup_payload( $options ), '', false );
			}
		}

		if ( ! is_multisite() ) {
			return true;
		}

		return $this->run_network_once(
			'v6_backup_5x',
			static function (): bool {
				$options = self::network_options_to_back_up();

				if ( $options && false === get_site_option( self::BACKUP_5X_OPTION ) ) {
					add_site_option( self::BACKUP_5X_OPTION, self::backup_payload( $options ) );
				}

				return true;
			}
		);
	}

	/**
	 * Merges the 5.x REST network settings into the network settings store.
	 *
	 * Before 6.0 the `zero-spam/v1/settings` route kept network values in
	 * `zero-spam-network-zerospam` while everything else used
	 * `zerospam_network_settings`, so the two could disagree. Each value of
	 * the old option whose key the store does not have is added, unlocked;
	 * the store's own values win. The old option stays in place for a
	 * downgrade. Runs once per network.
	 *
	 * @since 6.0.0
	 *
	 * @return bool False to try again on a later request.
	 */
	public function merge_network_store(): bool {
		if ( ! is_multisite() ) {
			return true;
		}

		return $this->run_network_once(
			'v6_network_store',
			static function (): bool {
				$legacy = get_site_option( self::LEGACY_NETWORK_OPTION );

				if ( ! is_array( $legacy ) || ! $legacy ) {
					return true;
				}

				$store   = \ZeroSpam\Core\Settings_Schema::normalize_network_store( get_site_option( Network_Settings::META_KEY, array() ) );
				$changed = false;

				foreach ( $legacy as $key => $value ) {
					if ( ! is_string( $key ) || '' === $key || isset( $store['settings'][ $key ] ) ) {
						continue;
					}

					$store['settings'][ $key ] = array(
						'value'      => $value,
						'locked'     => false,
						'updated_by' => 0,
						'updated_at' => current_time( 'mysql' ),
					);

					$changed = true;
				}

				if ( $changed ) {
					update_site_option( Network_Settings::META_KEY, $store );
					delete_site_transient( Network_Settings::cache_key() );
				}

				return true;
			}
		);
	}

	/**
	 * Records the two Security switches added in 6.0.0, "Disable XML-RPC"
	 * and "Hide the WordPress Version", as on.
	 *
	 * Before 6.0 the Security module always disabled XML-RPC and removed the
	 * generator tag; the switches are on unless turned off, and turning one
	 * off stores `disabled`. On a single site each switch the site has not
	 * stored yet is stored as `enabled`, so the behaviour it had is written
	 * down. A value already stored (`disabled` included) is kept. On a
	 * network nothing is stored: a stored value would be a site override,
	 * and the sites would stop following a network default set later; the
	 * switches are on there by default all the same (decided 2026-10-25 for
	 * PR #446; build plan §4 had listed this migration as per site).
	 *
	 * @since 6.0.0
	 *
	 * @return true
	 */
	public function security_switches(): bool {
		if ( is_multisite() ) {
			return true;
		}

		$options = get_option( 'zero-spam-security', array() );
		$options = is_array( $options ) ? $options : array();
		$changed = false;

		foreach ( \ZeroSpam\Modules\Security\Security::DEFAULT_ON as $key ) {
			if ( ! array_key_exists( $key, $options ) ) {
				$options[ $key ] = 'enabled';
				$changed         = true;
			}
		}

		if ( $changed ) {
			update_option( 'zero-spam-security', $options, true );
		}

		return true;
	}

	/**
	 * Turns "Delete Data on Uninstall" on, as uninstalling behaved before 6.0.
	 *
	 * 5.x never read the setting: deleting the plugin always removed all of
	 * its data. Since 6.0 uninstall.php honours it, so every 5.x value that
	 * is not `enabled` (none stored, or the `false` an unticked box saved) is
	 * stored as `enabled`, and nothing is left behind unless an administrator
	 * turns it off from now on. On a network, a site that stores no value
	 * keeps following the network (the setting is on by default), and a
	 * network value that is not `enabled` becomes `enabled`, locked or not.
	 *
	 * @since 6.0.0
	 *
	 * @return bool False to try again on a later request (another request
	 *              holds the network lock).
	 */
	public function uninstall_flag(): bool {
		$options = get_option( 'zero-spam-api-monitoring', array() );
		$options = is_array( $options ) ? $options : array();
		$stored  = array_key_exists( 'delete_data_on_uninstall', $options );

		if ( ( $stored || ! is_multisite() ) && 'enabled' !== ( $options['delete_data_on_uninstall'] ?? null ) ) {
			$options['delete_data_on_uninstall'] = 'enabled';
			update_option( 'zero-spam-api-monitoring', $options );
		}

		if ( ! is_multisite() ) {
			return true;
		}

		return $this->run_network_once(
			'v6_uninstall_flag',
			static function (): bool {
				$store = \ZeroSpam\Core\Settings_Schema::normalize_network_store( get_site_option( Network_Settings::META_KEY, array() ) );
				$entry = $store['settings']['delete_data_on_uninstall'] ?? null;

				if ( is_array( $entry ) && array_key_exists( 'value', $entry ) && 'enabled' !== $entry['value'] ) {
					$store['settings']['delete_data_on_uninstall']['value'] = 'enabled';
					update_site_option( Network_Settings::META_KEY, $store );
					delete_site_transient( Network_Settings::cache_key() );
				}

				return true;
			}
		);
	}

	/**
	 * Keeps the five API alert thresholds within their ranges.
	 *
	 * 5.x stored whatever the number fields sent and never read them. Since
	 * 6.0 they drive API_Usage_Tracker::detect_anomalies(), so a stored
	 * value outside its range is brought to the nearest limit, and one that
	 * is not a number is removed (the default applies).
	 *
	 * @since 6.0.0
	 *
	 * @return true
	 */
	public function sanitize_thresholds(): bool {
		$options = get_option( 'zero-spam-api-monitoring', array() );

		if ( ! is_array( $options ) ) {
			return true;
		}

		$changed = false;

		foreach ( array_keys( API_Usage_Alerts::get_alert_types() ) as $type ) {
			$key = 'threshold_' . $type;

			if ( ! array_key_exists( $key, $options ) ) {
				continue;
			}

			if ( is_bool( $options[ $key ] ) || ! is_numeric( $options[ $key ] ) ) {
				unset( $options[ $key ] );
				$changed = true;
				continue;
			}

			$clamped = API_Usage_Alerts::clamp_threshold( $type, $options[ $key ] );

			if ( $clamped != $options[ $key ] ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- A stored "80" equals 80; only a value outside the range changes.
				$options[ $key ] = $clamped;
				$changed         = true;
			}
		}

		if ( $changed ) {
			update_option( 'zero-spam-api-monitoring', $options );
		}

		return true;
	}

	/**
	 * Removes the 18 keys of the 5.x built-in templates that no setting has
	 * (TEMPLATE_ORPHAN_KEYS) from the network settings and from custom
	 * templates, once per network, with one audit entry when anything was
	 * removed.
	 *
	 * Only those keys: a key of a module that is not active (an integration
	 * whose plugin is off) is a real setting and stays. The 5.x backup
	 * (`v6_backup_5x`, which runs first) keeps the values removed here.
	 *
	 * @since 6.0.0
	 *
	 * @return bool False to try again on a later request.
	 */
	public function remove_template_orphans(): bool {
		if ( ! is_multisite() ) {
			return true;
		}

		return $this->run_network_once(
			'v6_template_orphans',
			static function (): bool {
				global $wpdb;

				$removed = array();
				$store   = \ZeroSpam\Core\Settings_Schema::normalize_network_store( get_site_option( Network_Settings::META_KEY, array() ) );

				foreach ( self::TEMPLATE_ORPHAN_KEYS as $key ) {
					if ( array_key_exists( $key, $store['settings'] ) ) {
						unset( $store['settings'][ $key ] );
						$removed[ $key ] = true;
					}
				}

				if ( $removed ) {
					update_site_option( Network_Settings::META_KEY, $store );
					delete_site_transient( Network_Settings::cache_key() );
				}

				$table     = $wpdb->base_prefix . DB::$tables['network_templates'];
				$templates = 0;

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Run-once migration of the plugin's own table.
				$exists = $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Run-once migration of the plugin's own table; templates are few (the screen lists 200).
				$rows = $exists ? $wpdb->get_results( $wpdb->prepare( 'SELECT template_id, settings FROM %i WHERE `network_id` = %d LIMIT %d', $table, (int) get_current_network_id(), 1000 ), ARRAY_A ) : array();

				foreach ( is_array( $rows ) ? $rows : array() as $row ) {
					$settings = json_decode( (string) $row['settings'], true );

					if ( ! is_array( $settings ) ) {
						continue;
					}

					$kept = array_diff_key( $settings, array_flip( self::TEMPLATE_ORPHAN_KEYS ) );

					if ( count( $kept ) === count( $settings ) ) {
						continue;
					}

					foreach ( array_keys( array_diff_key( $settings, $kept ) ) as $key ) {
						$removed[ $key ] = true;
					}

					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Run-once migration of the plugin's own row.
					$wpdb->update( $table, array( 'settings' => wp_json_encode( $kept ) ), array( 'template_id' => (int) $row['template_id'] ) );
					++$templates;
				}

				if ( $removed ) {
					( new Network_Settings_Manager() )->record(
						'migrate',
						null,
						implode( ', ', array_keys( $removed ) ),
						sprintf(
							/* translators: 1: number of setting names, 2: number of custom templates */
							__( 'Removed %1$s setting names that no Zero Spam setting uses (from the network settings and %2$s custom templates).', 'zero-spam' ),
							number_format_i18n( count( $removed ) ),
							number_format_i18n( $templates )
						)
					);
				}

				return true;
			}
		);
	}

	/**
	 * Moves the notice dismissals of 5.x into the one store of 6.0
	 * (Core\Admin\Notices, option `zerospam_dismissed_notices`).
	 *
	 * Only the shared-IP warning survives the cutover, so only its dismissal
	 * moves (`zerospam_shared_ip_warning_dismissed` → `shared-ip`); the 5.x
	 * option stays in place for a downgrade. The dismissals of the notices
	 * removed in 6.0 (API monitoring, settings review, the Enhanced
	 * Protection promo) have nothing to move to; uninstall still removes
	 * them. A dismissal already in the store wins.
	 *
	 * @since 6.0.0
	 *
	 * @return true
	 */
	public function move_dismissals(): bool {
		$legacy = get_option( \ZeroSpam\Core\Admin\Shared_IP_Warning::DISMISSED_OPTION );

		if ( is_string( $legacy ) && '' !== $legacy && null === \ZeroSpam\Core\Admin\Notices::dismissed( \ZeroSpam\Core\Admin\Shared_IP_Warning::NOTICE_ID ) ) {
			\ZeroSpam\Core\Admin\Notices::remember( \ZeroSpam\Core\Admin\Shared_IP_Warning::NOTICE_ID, $legacy );
		}

		return true;
	}

	/**
	 * Lets a network site's empty IP Allowlist follow the network's list.
	 *
	 * 5.x stored `ip_whitelist` on a site whenever its settings were saved or
	 * the recommended settings applied, as `false` or an empty string, and
	 * any stored value is a site override (locked network value → site
	 * override → network default): such a site never followed the list the
	 * network administrator set. On a network, a stored value that is empty
	 * (false, null, or only white space) is removed, so the site follows the
	 * network's list (or has none, as before, when the network sets none).
	 * A list with entries is the site's own and stays. Single sites are not
	 * changed. The 5.x backup (`v6_backup_5x`, which runs first) keeps the
	 * value removed here. Decided by the maintainer on 2026-11-02.
	 *
	 * @since 6.0.0
	 *
	 * @return true
	 */
	public function allowlist_follows_network(): bool {
		if ( ! is_multisite() ) {
			return true;
		}

		$options = get_option( 'zero-spam-settings' );

		if ( ! is_array( $options ) || ! array_key_exists( 'ip_whitelist', $options ) ) {
			return true;
		}

		$value = $options['ip_whitelist'];

		if ( false === $value || null === $value || ( is_string( $value ) && '' === trim( $value ) ) ) {
			unset( $options['ip_whitelist'] );

			// As a network write (switch_to_blog()): the site save filter would keep a value the network has locked, and the lock may be lifted later.
			switch_to_blog( get_current_blog_id() );
			update_option( 'zero-spam-settings', $options );
			restore_current_blog();
		}

		return true;
	}

	/**
	 * Takes the blocked email domains out of what WordPress autoloads.
	 *
	 * A list saved before 5.5.9 stayed inside the autoloaded
	 * `zero-spam-settings` until the next save (the recommended list is about
	 * 1.1 MB), and rows 5.x wrote can leave the list's own option autoloaded,
	 * which update_option() does not correct while the value is unchanged.
	 *
	 * The copy moves to the own option unless that option exists (then it holds
	 * the current list, even an emptied one) and is removed from the settings.
	 * A fresh install gets no option. The 5.x backup (`v6_backup_5x`, which
	 * runs first) keeps the value removed here. On a network the site's copy
	 * was an override of an unlocked network default and the own option is
	 * not, as on any save since 5.5.9.
	 *
	 * @see https://github.com/Highfivery/zero-spam-for-wordpress/issues/404
	 *
	 * @since 6.0.1
	 *
	 * @return true
	 */
	public function blocked_domains_own_option(): bool {
		$own     = \ZeroSpam\Core\Settings_Schema::OWN_OPTIONS['blocked_email_domains'];
		$options = get_option( 'zero-spam-settings' );

		if ( is_array( $options ) && array_key_exists( 'blocked_email_domains', $options ) ) {
			$copy = $options['blocked_email_domains'];
			unset( $options['blocked_email_domains'] );

			if ( is_string( $copy ) && '' !== trim( $copy ) ) {
				add_option( $own, $copy, '', false );
			}

			// As a network write (switch_to_blog()): a site's save filter would keep the copy while the network locks the list.
			if ( is_multisite() ) {
				switch_to_blog( get_current_blog_id() );
			}

			update_option( 'zero-spam-settings', $options );

			if ( is_multisite() ) {
				restore_current_blog();
			}
		}

		wp_set_option_autoload( $own, false );

		return true;
	}

	/**
	 * Removes the Google Maps API key, which nothing uses since 6.0.0 (the
	 * detection details link to Google Maps instead of embedding a map).
	 *
	 * Deletes the site's `zero-spam-google` option and, once per network,
	 * `google_api` from the network settings and the custom templates. The
	 * 5.x backup (`v6_backup_5x`, which runs first) keeps the key; uninstall
	 * still deletes `zero-spam-google`. Decided by the maintainer on
	 * 2026-11-02.
	 *
	 * @since 6.0.0
	 *
	 * @return bool False to try again on a later request (another request
	 *              holds the network lock).
	 */
	public function remove_google_api(): bool {
		delete_option( 'zero-spam-google' );

		if ( ! is_multisite() ) {
			return true;
		}

		return $this->run_network_once(
			'v6_remove_google_api',
			static function (): bool {
				global $wpdb;

				$store = \ZeroSpam\Core\Settings_Schema::normalize_network_store( get_site_option( Network_Settings::META_KEY, array() ) );

				if ( array_key_exists( 'google_api', $store['settings'] ) ) {
					unset( $store['settings']['google_api'] );
					update_site_option( Network_Settings::META_KEY, $store );
					delete_site_transient( Network_Settings::cache_key() );
				}

				$table = $wpdb->base_prefix . DB::$tables['network_templates'];

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Run-once migration of the plugin's own table.
				$exists = $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Run-once migration of the plugin's own table; only templates naming the key.
				$rows = $exists ? $wpdb->get_results( $wpdb->prepare( 'SELECT template_id, settings FROM %i WHERE `network_id` = %d AND `settings` LIKE %s LIMIT %d', $table, (int) get_current_network_id(), '%' . $wpdb->esc_like( '"google_api"' ) . '%', 1000 ), ARRAY_A ) : array();

				foreach ( is_array( $rows ) ? $rows : array() as $row ) {
					$settings = json_decode( (string) $row['settings'], true );

					if ( ! is_array( $settings ) || ! array_key_exists( 'google_api', $settings ) ) {
						continue;
					}

					unset( $settings['google_api'] );
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Run-once migration of the plugin's own row.
					$wpdb->update( $table, array( 'settings' => wp_json_encode( $settings ) ), array( 'template_id' => (int) $row['template_id'] ) );
				}

				return true;
			}
		);
	}

	/**
	 * Removes what earlier versions stored in the usage table.
	 *
	 * `endpoint` held whole request URLs: the license key and, for lookups, the
	 * visitor's address. `request_params` of a cache hit held the address too.
	 * Nothing reads either. The table is the network's, so this runs once per
	 * network, one range of rows per request and one request at a time (it runs
	 * on `init`, also for visitors).
	 *
	 * @since 6.0.0
	 *
	 * @return bool False to carry on with a later request.
	 */
	public function usage_endpoint_privacy(): bool {
		if ( is_multisite() ) {
			return $this->run_network_once(
				'v6_usage_endpoint_privacy',
				static function (): bool {
					return self::clean_usage_rows();
				}
			);
		}

		if ( ! self::acquire_lock( self::NETWORK_LOCK_OPTION ) ) {
			return false;
		}

		try {
			return self::clean_usage_rows();
		} finally {
			delete_option( self::NETWORK_LOCK_OPTION );
		}
	}

	/**
	 * Cleans one range of the usage table, continuing where the last one ended.
	 *
	 * @return bool True when the table is done; false to carry on, also after a
	 *              database error (the keys must not stay behind).
	 */
	private static function clean_usage_rows(): bool {
		global $wpdb;

		$table = $wpdb->base_prefix . DB::$tables['api_usage'];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Run-once migration of the plugin's own table.
		if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
			return true;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Run-once migration of the plugin's own table.
		$bounds = $wpdb->get_row( $wpdb->prepare( 'SELECT MIN(`usage_id`) AS low, MAX(`usage_id`) AS high FROM %i', $table ), ARRAY_A );

		if ( ! is_array( $bounds ) || null === $bounds['high'] ) {
			return true;
		}

		$from = max( (int) get_site_option( self::USAGE_CURSOR_OPTION, 0 ), (int) $bounds['low'] - 1 );
		$to   = $from + self::$usage_batch;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Run-once migration of the plugin's own table, by primary key range.
		$rows = $wpdb->query( $wpdb->prepare( "UPDATE %i SET `endpoint` = SUBSTRING_INDEX(`endpoint`, %s, 1), `request_params` = IF(`event_type` = 'cache_hit', NULL, `request_params`) WHERE `usage_id` > %d AND `usage_id` <= %d", $table, '?', $from, $to ) );

		if ( false === $rows ) {
			return false;
		}

		if ( $to >= (int) $bounds['high'] ) {
			delete_site_option( self::USAGE_CURSOR_OPTION );

			return true;
		}

		update_site_option( self::USAGE_CURSOR_OPTION, $to );

		return false;
	}

	/**
	 * Removes passwords and card details from the site's activity log.
	 *
	 * Before 6.0.4 a blocked submission was logged with every field, also the
	 * password of a WooCommerce registration. Runs on `init`, also for
	 * visitors: one batch per request and one request at a time.
	 *
	 * @since 6.0.4
	 *
	 * @return bool False to carry on with a later request, also after a
	 *              database error (the secrets must not stay behind).
	 */
	public function log_secrets(): bool {
		global $wpdb;

		$table = $wpdb->prefix . DB::$tables['log'];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Run-once migration of the plugin's own table.
		if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
			return '' === $wpdb->last_error;
		}

		if ( ! self::acquire_lock( self::LOG_SECRETS_LOCK_OPTION ) ) {
			return false;
		}

		try {
			return $this->clean_log_rows( $table );
		} finally {
			delete_option( self::LOG_SECRETS_LOCK_OPTION );
		}
	}

	/**
	 * Cleans one batch of log entries, continuing where the last one ended.
	 *
	 * @param string $table Full name of the log table.
	 * @return bool True when the table is done.
	 */
	private function clean_log_rows( string $table ): bool {
		global $wpdb;

		$started = microtime( true );
		$cursor  = (int) get_option( self::LOG_SECRETS_CURSOR_OPTION, 0 );

		// The entries themselves are read one at a time: 500 large ones may not fit in memory.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Run-once migration of the plugin's own table, by primary key.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT `log_id`, `log_type`, `page_url`, LENGTH(`submission_data`) AS bytes FROM %i WHERE `log_id` > %d ORDER BY `log_id` LIMIT %d', $table, $cursor, $this->log_secrets_batch_size ), ARRAY_A );

		if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
			return false;
		}

		$done = count( $rows ) < $this->log_secrets_batch_size;

		foreach ( $rows as $row ) {
			if ( ! $this->clean_log_row( $table, $row ) ) {
				$done = false;
				break;
			}

			$cursor = (int) $row['log_id'];

			if ( microtime( true ) - $started > $this->log_secrets_time_budget ) {
				$done = $done && end( $rows ) === $row;
				break;
			}
		}

		if ( $done ) {
			delete_option( self::LOG_SECRETS_CURSOR_OPTION );
		} else {
			update_option( self::LOG_SECRETS_CURSOR_OPTION, $cursor, false );
		}

		return $done;
	}

	/**
	 * Cleans one log entry.
	 *
	 * @param string               $table Full name of the log table.
	 * @param array<string, mixed> $row   The entry's log_id, log_type, page_url and bytes.
	 * @return bool False after a database error.
	 */
	private function clean_log_row( string $table, array $row ): bool {
		global $wpdb;

		$id      = (int) $row['log_id'];
		$url     = (string) $row['page_url'];
		$changes = array();

		if ( (int) $row['bytes'] > $this->log_secrets_max_bytes ) {
			$changes['submission_data'] = (string) wp_json_encode( array( 'data' => Log_Privacy::REMOVED ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Run-once migration of the plugin's own row.
			$stored = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT `submission_data` FROM %i WHERE `log_id` = %d', $table, $id ) );

			if ( '' !== $wpdb->last_error ) {
				return false;
			}

			$clean = Log_Privacy::redact_stored( (string) $row['log_type'], $stored );

			if ( $clean !== $stored ) {
				$changes['submission_data'] = $clean;
			}
		}

		if ( Log_Privacy::redact_url( $url ) !== $url ) {
			$changes['page_url'] = Log_Privacy::redact_url( $url );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Run-once migration of the plugin's own row.
		return ! $changes || false !== $wpdb->update( $table, $changes, array( 'log_id' => $id ) );
	}

	/**
	 * Moves the messages that kept an old default to the new wording.
	 *
	 * "Your IP has been flagged as spam/malicious." was shown for every failed
	 * check, also a form's hidden trap, disallowed words and blocked email
	 * domains, where no address was flagged. "Recommended settings" stored it,
	 * so most sites have it as a value. A stored old default is removed, in
	 * English or the site's language, so the site gets the new default (on a
	 * network, it follows the network again); a network value with it gets the
	 * new wording and keeps its lock. A message the owner wrote is not touched.
	 *
	 * @since 6.0.0
	 *
	 * @return bool False to try again on a later request (another request
	 *              holds the network lock).
	 */
	public function spam_message_wording(): bool {
		$old = self::old_spam_messages();

		foreach ( self::SPAM_MESSAGE_SETTINGS as $module => $keys ) {
			$options = get_option( 'zero-spam-' . $module );

			if ( ! is_array( $options ) ) {
				continue;
			}

			$stored = $options;

			foreach ( $keys as $key ) {
				if ( isset( $options[ $key ] ) && in_array( $options[ $key ], $old, true ) ) {
					unset( $options[ $key ] );
				}
			}

			if ( $stored !== $options ) {
				// As a network write (switch_to_blog()): the site save filter would keep a value the network has locked.
				if ( is_multisite() ) {
					switch_to_blog( get_current_blog_id() );
				}

				update_option( 'zero-spam-' . $module, $options );

				if ( is_multisite() ) {
					restore_current_blog();
				}
			}
		}

		if ( ! is_multisite() ) {
			return true;
		}

		return $this->run_network_once(
			'v6_spam_message_wording',
			static function () use ( $old ): bool {
				$store   = \ZeroSpam\Core\Settings_Schema::normalize_network_store( get_site_option( Network_Settings::META_KEY, array() ) );
				$changed = false;

				foreach ( array_merge( ...array_values( self::SPAM_MESSAGE_SETTINGS ) ) as $key ) {
					if ( isset( $store['settings'][ $key ]['value'] ) && in_array( $store['settings'][ $key ]['value'], $old, true ) ) {
						$store['settings'][ $key ]['value'] = \ZeroSpam\Core\Utilities::spam_message();
						$changed                            = true;
					}
				}

				if ( $changed ) {
					update_site_option( Network_Settings::META_KEY, $store );
					delete_site_transient( Network_Settings::cache_key() );
				}

				return true;
			}
		);
	}

	/**
	 * The old default messages, in English and in the site's language.
	 *
	 * @return string[]
	 */
	private static function old_spam_messages(): array {
		$old = array(
			'Your IP has been flagged as spam/malicious.',
			"We're sorry, but we're unable to process the transaction. Your IP has been flagged as possible spam.",
		);

		// The stored text is in the site's language; in wp-admin __() follows the administrator's.
		$switched = switch_to_locale( get_locale() );

		// phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText -- Looks up the old defaults' translations; the strings are no longer in the plugin, but language packs may still hold them.
		$translated = array_map( static fn( string $text ): string => __( $text, 'zero-spam' ), $old );

		if ( $switched ) {
			restore_previous_locale();
		}

		return array_values( array_unique( array_merge( $old, $translated ) ) );
	}

	/**
	 * The network-level options the 5.x backup keeps.
	 *
	 * @return array<string, mixed> Option name => value, only those that exist.
	 */
	private static function network_options_to_back_up(): array {
		global $wpdb;

		$names = array( Network_Settings::META_KEY, self::LEGACY_NETWORK_OPTION );

		if ( is_multisite() ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time migration, bounded.
			$more  = (array) $wpdb->get_col(
				$wpdb->prepare(
					"SELECT meta_key FROM {$wpdb->sitemeta} WHERE site_id = %d AND meta_key LIKE %s ORDER BY meta_key ASC LIMIT 100",
					get_current_network_id(),
					$wpdb->esc_like( 'zero-spam-network-' ) . '%'
				)
			);
			$names = array_merge( $names, array_map( 'strval', $more ) );
		}

		$options = array();
		foreach ( array_unique( $names ) as $name ) {
			$value = get_site_option( $name );
			if ( false !== $value ) {
				$options[ $name ] = $value;
			}
		}

		return $options;
	}

	/**
	 * What a backup stores.
	 *
	 * @param array<string, mixed> $options Option name => value.
	 * @return array{created: int, from_version: string, options: array<string, mixed>}
	 */
	private static function backup_payload( array $options ): array {
		return array(
			'created'      => time(),
			'from_version' => (string) get_option( 'zero-spam-last-update', '' ),
			'options'      => $options,
		);
	}

	/**
	 * Runs a network-wide migration once per network.
	 *
	 * Completed keys are kept in the site option NETWORK_COMPLETED_OPTION. A
	 * lock in the main site's options table (acquire_lock()) keeps two sites
	 * from running it at the same time.
	 *
	 * @param string   $key      Migration key.
	 * @param callable $callback Does the work; returns false to try again later.
	 * @return bool True once the migration has run for the network.
	 */
	private function run_network_once( string $key, callable $callback ): bool {
		if ( in_array( $key, self::network_completed(), true ) ) {
			return true;
		}

		$main = get_main_site_id();

		switch_to_blog( $main );
		$locked = self::acquire_lock( self::NETWORK_LOCK_OPTION );
		restore_current_blog();

		if ( ! $locked ) {
			return false;
		}

		try {
			// Another site may have finished it while this one waited for the lock.
			wp_cache_delete( get_current_network_id() . ':' . self::NETWORK_COMPLETED_OPTION, 'site-options' );
			if ( in_array( $key, self::network_completed(), true ) ) {
				return true;
			}

			if ( false === $callback() ) {
				return false;
			}

			$completed   = self::network_completed();
			$completed[] = $key;
			update_site_option( self::NETWORK_COMPLETED_OPTION, array_values( array_unique( $completed ) ) );

			return true;
		} finally {
			switch_to_blog( $main );
			delete_option( self::NETWORK_LOCK_OPTION );
			restore_current_blog();
		}
	}

	/**
	 * Keys of the network-wide migrations that have run.
	 *
	 * @return string[]
	 */
	private static function network_completed(): array {
		$completed = get_site_option( self::NETWORK_COMPLETED_OPTION, array() );

		return is_array( $completed ) ? array_map( 'strval', $completed ) : array();
	}
}
