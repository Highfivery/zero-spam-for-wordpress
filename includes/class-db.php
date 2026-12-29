<?php
/**
 * Database class
 *
 * @package ZeroSpam
 */

namespace ZeroSpam\Includes;

// Security Note: Blocks direct access to the plugin PHP files.
defined( 'ABSPATH' ) || die();

/**
 * Database class
 */
class DB {

	// Current DB version.
	const DB_VERSION = '1.6';

	/**
	 * Log types that are recorded in the activity log but are not detections.
	 *
	 * Zero Spam → Activity lists them; totals, charts, top lists, the dashboard widget and
	 * the network statistics leave them out (see detections_sql()).
	 * `rescue`: an emailed rescue link was used (Core\Rescue_Link).
	 *
	 * @var string[]
	 */
	const NON_DETECTION_TYPES = array( 'rescue' );

	/**
	 * ID of the row the last DB::log() call inserted in this request (0 when it inserted none).
	 *
	 * @var int
	 */
	private static $last_log_id = 0;

	/**
	 * DB tables
	 *
	 * @var array $tables List of plugin database tables.
	 */
	public static $tables = array(
		'log'               => 'wpzerospam_log',
		'blocked'           => 'wpzerospam_blocked',
		'blacklist'         => 'wpzerospam_blacklist',
		'api_usage'         => 'wpzerospam_api_usage',
		'stats_daily'       => 'wpzerospam_stats_daily',
		'stats_monthly'     => 'wpzerospam_stats_monthly',
		'network_templates' => 'wpzerospam_network_templates',
		'network_audit'     => 'wpzerospam_network_audit',
		// Network-wide IP blocks (since 6.0.0, DB 1.6): one table for the install (base prefix), its rows scoped by network_id, enforced on every site of their network.
		'network_blocked'   => 'wpzerospam_network_blocked',
	);

	/**
	 * Actions the network audit log records (`wpzerospam_network_audit.action_type`).
	 * `block`, `unblock` and `migrate` since 6.0.0 (DB 1.5).
	 *
	 * @var string[]
	 */
	const AUDIT_ACTIONS = array( 'set', 'lock', 'unlock', 'apply', 'bulk', 'template', 'import', 'reset', 'block', 'unblock', 'migrate' );

	/**
	 * Constructor
	 */
	public function __construct() {
		add_action( 'init', array( $this, 'update' ) );
		add_filter( 'wpmu_drop_tables', array( self::class, 'drop_site_tables' ), 10, 2 );
	}

	/**
	 * Adds a deleted network site's own Zero Spam tables to the ones WordPress
	 * drops with it: its blocked addresses, its activity log and the list 4.x
	 * created. Never the tables the network shares, and nothing for the site
	 * that uses the base prefix, as those tables do.
	 *
	 * WordPress asks only where Zero Spam is loaded: active for the network,
	 * or on the site the deletion runs from.
	 *
	 * @since 6.1.1
	 *
	 * @param string[] $tables  Tables to drop, prefix included.
	 * @param int      $site_id The deleted site.
	 * @return string[]
	 */
	public static function drop_site_tables( $tables, $site_id ) {
		global $wpdb;

		$site_id = (int) $site_id;
		$prefix  = $site_id > 0 ? $wpdb->get_blog_prefix( $site_id ) : $wpdb->base_prefix;

		if ( ! is_array( $tables ) || $prefix === $wpdb->base_prefix ) {
			return $tables;
		}

		foreach ( array( 'log', 'blocked', 'blacklist' ) as $table ) {
			$tables[] = $prefix . self::$tables[ $table ];
		}

		return $tables;
	}

	/**
	 * Installs & updates the DB tables
	 */
	public function update() {
		if ( self::DB_VERSION !== get_option( 'zerospam_db_version' ) ) {
			$sql = self::schema();

			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			dbDelta( $sql );

			// Add indexes to existing log table for performance.
			self::add_log_indexes();

			// Migrate existing log tables to include blog_id column.
			self::migrate_log_table_blog_id();

			// Audit entries and custom templates of before 6.0.0 go to the main network.
			self::upgrade_network_tables();

			update_option( 'zerospam_db_version', self::DB_VERSION );
		}
	}

	/**
	 * After dbDelta(), for `network_id` of the audit and templates tables
	 * (DB 1.6). Rows from before it have 0, which no network is: they go to the
	 * main network, the only one a row of 5.x can be placed on. dbDelta() adds
	 * the unique key per network but never drops one, so the slug's own unique
	 * key goes here, once the new one exists. Safe to repeat: every site runs it.
	 *
	 * @since 6.0.0
	 *
	 * @param string $audit     Audit table (default the real one).
	 * @param string $templates Templates table (default the real one).
	 */
	public static function upgrade_network_tables( string $audit = '', string $templates = '' ): void {
		global $wpdb;

		$audit     = '' !== $audit ? $audit : $wpdb->base_prefix . self::$tables['network_audit'];
		$templates = '' !== $templates ? $templates : $wpdb->base_prefix . self::$tables['network_templates'];
		$main      = (int) get_main_network_id();

		foreach ( array( $audit, $templates ) as $table ) {
			// IGNORE: a template whose slug the main network already has stays at 0 instead of making the
			// whole statement fail (and leaving every row at 0); only rows inserted outside the plugin can collide.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Upgrade of the plugin's own table, by an indexed column.
			$wpdb->query( $wpdb->prepare( 'UPDATE IGNORE %i SET `network_id` = %d WHERE `network_id` = 0', $table, $main ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Upgrade of the plugin's own table.
		$keys = $wpdb->get_col( $wpdb->prepare( 'SHOW INDEX FROM %i', $templates ), 2 );

		if ( in_array( 'network_slug', $keys, true ) && in_array( 'template_slug', $keys, true ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Upgrade of the plugin's own table.
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP INDEX `template_slug`', $templates ) );
		}
	}

	/**
	 * The CREATE TABLE statements dbDelta() brings the tables in line with.
	 *
	 * Per-site tables use the site's prefix; network-wide ones the base
	 * prefix. Since 6.0.0 (DB 1.5) three more audit actions (`block`,
	 * `unblock`, `migrate`) and (DB 1.6) the network-wide IP blocks table
	 * (`network_blocked`) and `network_id` on the audit and templates tables
	 * (see upgrade_network_tables()). DB 1.5 was never released; development copies that
	 * ran it have that table without `network_id`, which 1.6 adds (their old
	 * `user_ip` key stays: dbDelta() never drops one, and on a single
	 * network it changes nothing).
	 *
	 * @since 6.0.0
	 *
	 * @return string[]
	 */
	public static function schema(): array {
		global $wpdb;

		$charset_collate = $wpdb->get_charset_collate();

		$sql = array();

		$sql[] = 'CREATE TABLE ' . $wpdb->prefix . self::$tables['log'] . " (
			log_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			blog_id bigint(20) unsigned NOT NULL DEFAULT 1,
			log_type varchar(255) NOT NULL,
			user_ip varchar(39) NOT NULL,
			date_recorded datetime NOT NULL,
			page_url varchar(255) DEFAULT NULL,
			submission_data longtext DEFAULT NULL,
			country varchar(2) DEFAULT NULL,
			country_name varchar(255) DEFAULT NULL,
			region varchar(255) DEFAULT NULL,
			region_name varchar(255) DEFAULT NULL,
			city varchar(255) DEFAULT NULL,
			zip varchar(10) DEFAULT NULL,
			latitude varchar(255) DEFAULT NULL,
			longitude varchar(255) DEFAULT NULL,
			PRIMARY KEY  (log_id),
		KEY blog_id (blog_id),
		KEY blog_date (blog_id, date_recorded)
		) $charset_collate;";

		$sql[] = 'CREATE TABLE ' . $wpdb->prefix . self::$tables['blocked'] . " (
			blocked_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			blocked_type enum('permanent','temporary') NOT NULL DEFAULT 'temporary',
			user_ip varchar(39) NOT NULL,
			blocked_key varchar(255) DEFAULT NULL,
			key_type enum('ip','email','username','country_code','region_code','zip','city') NOT NULL DEFAULT 'ip',
			date_added datetime NOT NULL,
			start_block datetime DEFAULT NULL,
			end_block datetime DEFAULT NULL,
			reason varchar(255) DEFAULT NULL,
			PRIMARY KEY  (blocked_id)
		) $charset_collate;";

		$sql[] = 'CREATE TABLE ' . $wpdb->base_prefix . self::$tables['api_usage'] . " (
			usage_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			site_id bigint(20) unsigned NOT NULL DEFAULT 1,
			event_type enum('api_call','cache_hit','cache_miss','error') NOT NULL DEFAULT 'api_call',
			endpoint varchar(255) NOT NULL,
			response_code int(11) DEFAULT NULL,
			response_time_ms int(11) DEFAULT NULL,
			queries_limit int(11) DEFAULT NULL,
			queries_made int(11) DEFAULT NULL,
			queries_remaining int(11) DEFAULT NULL,
			error_message text DEFAULT NULL,
			request_params text DEFAULT NULL,
			date_recorded datetime NOT NULL,
			hour_bucket datetime NOT NULL,
			day_bucket date NOT NULL,
			KEY site_date (site_id, date_recorded),
			KEY site_day (site_id, day_bucket),
			KEY site_hour (site_id, hour_bucket),
			KEY event_type (event_type),
			KEY response_code (response_code),
			PRIMARY KEY  (usage_id)
		) $charset_collate;";

		$sql[] = 'CREATE TABLE ' . $wpdb->base_prefix . self::$tables['stats_daily'] . " (
			stat_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			site_id bigint(20) unsigned NOT NULL DEFAULT 1,
			stat_date date NOT NULL,
			total_spam_blocked int(11) NOT NULL DEFAULT 0,
			spam_by_type text DEFAULT NULL,
			top_countries text DEFAULT NULL,
			top_ips text DEFAULT NULL,
			top_log_types text DEFAULT NULL,
			unique_ips int(11) NOT NULL DEFAULT 0,
			date_aggregated datetime NOT NULL,
			PRIMARY KEY  (stat_id),
			UNIQUE KEY site_date (site_id, stat_date),
			KEY stat_date (stat_date)
		) $charset_collate;";

		$sql[] = 'CREATE TABLE ' . $wpdb->base_prefix . self::$tables['stats_monthly'] . " (
		stat_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		site_id bigint(20) unsigned NOT NULL DEFAULT 1,
		stat_year int(4) NOT NULL,
		stat_month int(2) NOT NULL,
		total_spam_blocked int(11) NOT NULL DEFAULT 0,
		spam_by_type text DEFAULT NULL,
		top_countries text DEFAULT NULL,
		top_ips text DEFAULT NULL,
		top_log_types text DEFAULT NULL,
		unique_ips int(11) NOT NULL DEFAULT 0,
		date_aggregated datetime NOT NULL,
		PRIMARY KEY  (stat_id),
		UNIQUE KEY site_month (site_id, stat_year, stat_month),
		KEY stat_period (stat_year, stat_month)
	) $charset_collate;";

		$sql[] = 'CREATE TABLE ' . $wpdb->base_prefix . self::$tables['network_templates'] . " (
		template_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		network_id bigint(20) unsigned NOT NULL DEFAULT 0,
		template_name varchar(255) NOT NULL,
		template_slug varchar(255) NOT NULL,
		template_type enum('built_in','custom') NOT NULL DEFAULT 'custom',
		settings longtext NOT NULL,
		description text DEFAULT NULL,
		created_by bigint(20) unsigned NOT NULL,
		created_at datetime NOT NULL,
		updated_at datetime NOT NULL,
		PRIMARY KEY  (template_id),
		UNIQUE KEY network_slug (network_id,template_slug),
		KEY template_type (template_type)
	) $charset_collate;";

		$sql[] = 'CREATE TABLE ' . $wpdb->base_prefix . self::$tables['network_audit'] . " (
		audit_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		network_id bigint(20) unsigned NOT NULL DEFAULT 0,
		site_id bigint(20) unsigned NOT NULL DEFAULT 0,
		action_type enum('" . implode( "','", self::AUDIT_ACTIONS ) . "') NOT NULL DEFAULT 'set',
		setting_key varchar(255) DEFAULT NULL,
		old_value text DEFAULT NULL,
		new_value text DEFAULT NULL,
		affected_sites text DEFAULT NULL,
		user_id bigint(20) unsigned NOT NULL,
		user_login varchar(60) NOT NULL,
		ip_address varchar(39) NOT NULL,
		date_created datetime NOT NULL,
		PRIMARY KEY  (audit_id),
		KEY site_id (site_id),
		KEY action_type (action_type),
		KEY setting_key (setting_key),
		KEY user_id (user_id),
		KEY date_created (date_created),
		KEY network_date (network_id,date_created)
	) $charset_collate;";

		$sql[] = 'CREATE TABLE ' . $wpdb->base_prefix . self::$tables['network_blocked'] . " (
		blocked_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		network_id bigint(20) unsigned NOT NULL DEFAULT 1,
		blocked_type enum('permanent','temporary') NOT NULL DEFAULT 'permanent',
		user_ip varchar(39) NOT NULL,
		date_added datetime NOT NULL,
		start_block datetime DEFAULT NULL,
		end_block datetime DEFAULT NULL,
		reason varchar(255) DEFAULT NULL,
		created_by bigint(20) unsigned NOT NULL DEFAULT 0,
		PRIMARY KEY  (blocked_id),
		UNIQUE KEY network_ip (network_id,user_ip),
		KEY date_added (date_added)
	) $charset_collate;";

		return $sql;
	}

	/**
	 * Add indexes to log table for performance
	 */
	private static function add_log_indexes() {
		global $wpdb;

		$table_name = $wpdb->prefix . self::$tables['log'];

		// Check if indexes already exist before adding.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$indexes = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i', $table_name ), ARRAY_A );

		$existing_indexes = array();
		if ( $indexes ) {
			foreach ( $indexes as $index ) {
				$existing_indexes[] = $index['Key_name'];
			}
		}

		// Add date_recorded index if not exists.
		if ( ! in_array( 'date_recorded', $existing_indexes, true ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD INDEX date_recorded (date_recorded)', $table_name ) );
		}

		// Add log_type index if not exists.
		if ( ! in_array( 'log_type', $existing_indexes, true ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD INDEX log_type (log_type)', $table_name ) );
		}

		// Add user_ip index if not exists.
		if ( ! in_array( 'user_ip', $existing_indexes, true ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD INDEX user_ip (user_ip)', $table_name ) );
		}

		// Add country index if not exists.
		if ( ! in_array( 'country', $existing_indexes, true ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD INDEX country (country)', $table_name ) );
		}
	}

	/**
	 * Migrate existing log table to include blog_id column
	 *
	 * Adds blog_id column to existing log tables for compatibility with
	 * dashboard widget queries. Sets default value of 1 for single-site
	 * installations and actual blog ID for multisite.
	 */
	private static function migrate_log_table_blog_id() {
		global $wpdb;

		$table_name = $wpdb->prefix . self::$tables['log'];

		// Check if table exists.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table_name ) ) );

		if ( ! $table_exists ) {
			return; // Table doesn't exist yet, will be created with blog_id column.
		}

		// Check if blog_id column already exists.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$columns = $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table_name ), ARRAY_A );

		$has_blog_id = false;
		if ( $columns ) {
			foreach ( $columns as $column ) {
				if ( 'blog_id' === $column['Field'] ) {
					$has_blog_id = true;
					break;
				}
			}
		}

		if ( $has_blog_id ) {
			return; // Column already exists.
		}

		// Add blog_id column with default value.
		$blog_id = get_current_blog_id();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN blog_id bigint(20) unsigned NOT NULL DEFAULT %d AFTER log_id', $table_name, $blog_id ) );

		// Add indexes for blog_id.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$indexes = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i', $table_name ), ARRAY_A );

		$existing_indexes = array();
		if ( $indexes ) {
			foreach ( $indexes as $index ) {
				$existing_indexes[] = $index['Key_name'];
			}
		}

		// Add blog_id index if not exists.
		if ( ! in_array( 'blog_id', $existing_indexes, true ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD INDEX blog_id (blog_id)', $table_name ) );
		}

		// Add composite blog_date index if not exists.
		if ( ! in_array( 'blog_date', $existing_indexes, true ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD INDEX blog_date (blog_id, date_recorded)', $table_name ) );
		}
	}

	/**
	 * Returns all blocked IP addresses
	 */
	public static function get_blocked() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i', $wpdb->prefix . self::$tables['blocked'] ), ARRAY_A );
	}

	/**
	 * Adds/returns a blocked IP
	 *
	 * With an array, adds the record or updates the one for the same IP or
	 * location key. Otherwise returns a record: by location key when a key
	 * type is given, by ID for an int, or the longest-lasting one for an IP.
	 *
	 * @param array<string, mixed>|string|int $record   Record to add, or the location key, ID or IP to look up.
	 * @param bool|string                     $key_type Location key type to look a string up by.
	 */
	public static function blocked( $record, $key_type = false ) {
		global $wpdb;

		if ( is_array( $record ) ) {
			$blocked = false;

			// Store IP addresses in canonical form (User::normalize_ip()), the
			// form visitors are reported in.
			if ( ! empty( $record['user_ip'] ) && is_string( $record['user_ip'] ) ) {
				$canonical = \ZeroSpam\Core\User::normalize_ip( $record['user_ip'] );
				if ( '' !== $canonical ) {
					$record['user_ip'] = $canonical;
				}
			}

			// Add or update a record.
			if ( ! empty( $record['blocked_id'] ) ) {
				// Update a record.
				$blocked = array( 'blocked_id' => $record['blocked_id'] );
			} elseif ( ! empty( $record['user_ip'] ) ) {
				// Add a record, but first check if IP is unique.
				$blocked = self::blocked( $record['user_ip'] );
			} elseif ( ! empty( $record['key_type'] ) && ! empty( $record['blocked_key'] ) ) {
				// Add a record, but first check if key is unique.
				$blocked = self::blocked( $record['blocked_key'], $record['key_type'] );
			}

			if ( $blocked ) {
				// Update the record.
				$record['date_added'] = current_time( 'mysql' );
				// @codingStandardsIgnoreLine
				return $wpdb->update(
					$wpdb->prefix . self::$tables['blocked'],
					$record,
					array(
						'blocked_id' => $blocked['blocked_id'],
					)
				);
			} else {
				// Insert the record.
				$record['date_added'] = current_time( 'mysql' );
				// @codingStandardsIgnoreLine
				return $wpdb->insert( $wpdb->prefix . self::$tables['blocked'], $record );
			}
		} elseif ( $key_type ) {
			// Get record by key.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			return $wpdb->get_row(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE key_type = %s AND blocked_key = %s',
					$wpdb->prefix . self::$tables['blocked'],
					$key_type,
					$record
				),
				ARRAY_A
			);
		} elseif ( is_int( $record ) ) {
			// Get record by ID.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			return $wpdb->get_row(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE blocked_id = %d',
					$wpdb->prefix . self::$tables['blocked'],
					$record
				),
				ARRAY_A
			);
		} elseif ( is_string( $record ) && '' !== \ZeroSpam\Core\User::normalize_ip( $record ) ) {
			// Get record by IP, as given or in canonical form (blocks are stored
			// canonical; the `canonical_blocked_ips` migration rewrote older
			// rows). If both exist, the longer-lasting block wins.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			return $wpdb->get_row(
				$wpdb->prepare(
					"SELECT * FROM %i WHERE user_ip IN (%s, %s) ORDER BY blocked_type = 'permanent' DESC, end_block DESC LIMIT 1",
					$wpdb->prefix . self::$tables['blocked'],
					$record,
					\ZeroSpam\Core\User::normalize_ip( $record )
				),
				ARRAY_A
			);
		}

		return false;
	}

	/**
	 * Log
	 *
	 * @param string $type    Type of log.
	 * @param array  $details Array of details for the log entry.
	 */
	public static function log( $type, $details ) {
		global $wpdb;

		self::$last_log_id = 0;

		$log_table = $wpdb->prefix . self::$tables['log'];

		// Bail early if the log table does not exist to prevent DB errors.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $log_table ) ) !== $log_table ) {
			return false;
		}

		$page_url  = \ZeroSpam\Core\Utilities::current_url();
		$extension = substr( $page_url, strrpos( $page_url, '.' ) + 1 );
		$ignore    = array( 'map', 'js', 'css', 'ico' );
		if ( in_array( $extension, $ignore, true ) ) {
			// Ignore assets.
			return false;
		}

		// Passwords and card details never reach the log.
		if ( is_array( $details ) ) {
			$details = Log_Privacy::redact( (string) $type, $details );
		}

		// Sanitize details array.
		$details = \ZeroSpam\Core\Utilities::sanitize_array( $details );
		$record  = array(
			'user_ip'         => \ZeroSpam\Core\User::get_ip(),
			'log_type'        => sanitize_text_field( $type ),
			'date_recorded'   => current_time( 'mysql' ),
			'page_url'        => Log_Privacy::redact_url( $page_url ),
			'submission_data' => wp_json_encode( $details ),
		);

		$record = apply_filters( 'zerospam_log_record', $record );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$inserted = $wpdb->insert( $log_table, $record );
		if ( $inserted ) {
			// Read now: pruning reads the settings, and filters there may insert other rows.
			self::$last_log_id = (int) $wpdb->insert_id;
		}

		self::prune_log( $log_table );

		return $inserted;
	}

	/**
	 * ID of the row the last DB::log() call inserted in this request, or 0 when it inserted none.
	 *
	 * @return int
	 */
	public static function last_log_id() {
		return self::$last_log_id;
	}

	/**
	 * Prunes the current site's log to `max_logs` rows (after rows are
	 * written back, for example by an undo).
	 *
	 * @since 6.0.0
	 */
	public static function prune_log_table(): void {
		global $wpdb;

		self::prune_log( $wpdb->prefix . self::$tables['log'] );
	}

	/**
	 * Deletes the oldest log entries so the table holds at most max_logs rows.
	 *
	 * Runs after the insert, so the table never exceeds the limit and a failed
	 * insert never costs an extra row. An empty or zero setting resolves to the
	 * default in Settings::get_settings(); a value that still is not a positive
	 * number disables pruning rather than emptying the table.
	 *
	 * @param string $log_table Full name of the log table.
	 */
	private static function prune_log( string $log_table ): void {
		global $wpdb;

		$maximum_entries = absint( \ZeroSpam\Core\Settings::get_settings( 'max_logs' ) );
		if ( $maximum_entries < 1 ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$total_entries = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $log_table ) );
		if ( $total_entries <= $maximum_entries ) {
			return;
		}

		// Oldest first; log_id breaks ties between rows recorded in the same second.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i ORDER BY date_recorded ASC, log_id ASC LIMIT %d',
				$log_table,
				$total_entries - $maximum_entries
			)
		);
	}

	/**
	 * Delete a record
	 *
	 * @param string $table Database table key.
	 * @param string $key   Database record key.
	 * @param string $value Database record value.
	 */
	public static function delete( $table, $key, $value ) {
		global $wpdb;

		// @codingStandardsIgnoreLine
		$wpdb->delete(
			$wpdb->prefix . self::$tables[ $table ],
			array(
				$key => $value,
			)
		);
	}

	/**
	 * Delete everything in a table
	 *
	 * @param string $table Database table to truncate.
	 */
	public static function delete_all( $table ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $wpdb->prefix . self::$tables[ $table ] ) );
	}

	/**
	 * SQL condition that keeps detections only (log rows whose type is not in NON_DETECTION_TYPES).
	 *
	 * Every statistics query on the log table adds it, so a non-detection
	 * type is excluded everywhere by adding it to NON_DETECTION_TYPES once.
	 *
	 * @param string $column Log type column, optionally with a table alias.
	 * @return string Prepared SQL condition, such as `log_type NOT IN ('rescue')`.
	 */
	public static function detections_sql( string $column = 'log_type' ): string {
		global $wpdb;

		return $wpdb->prepare(
			'%i NOT IN (' . implode( ', ', array_fill( 0, count( self::NON_DETECTION_TYPES ), '%s' ) ) . ')',
			array_merge( array( $column ), self::NON_DETECTION_TYPES )
		);
	}

	/**
	 * Query the DB
	 *
	 * Log queries return detections only (see detections_sql()) unless
	 * `include_non_detections` is true.
	 *
	 * @param string $table Database table to query.
	 * @param array  $args  Arguments for the select statement.
	 */
	public static function query( $table, $args = array() ) {
		global $wpdb;

		if ( ! array_key_exists( $table, self::$tables ) ) {
			return false;
		}

		// Bail early if the table does not exist to prevent DB errors.
		$full_table = $wpdb->prefix . self::$tables[ $table ];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $full_table ) ) !== $full_table ) {
			return false;
		}

		// Allowed columns for SELECT — prevents injection via column names.
		$allowed_columns = array(
			'*',
			'log_id',
			'blog_id',
			'log_type',
			'user_ip',
			'date_recorded',
			'page_url',
			'submission_data',
			'country',
			'country_name',
			'region',
			'region_name',
			'city',
			'zip',
			'latitude',
			'longitude',
			'blocked_id',
			'blocked_type',
			'blocked_key',
			'key_type',
			'date_added',
			'start_block',
			'end_block',
			'reason',
			'COUNT(*)',
		);

		$sql = 'SELECT';

		if ( ! empty( $args['select'] ) ) {
			$safe_columns = array();
			foreach ( $args['select'] as $col ) {
				$col = trim( $col );
				if ( in_array( $col, $allowed_columns, true ) ) {
					$safe_columns[] = $col;
				}
			}
			$sql .= ' ' . ( ! empty( $safe_columns ) ? implode( ', ', $safe_columns ) : '*' ) . ' ';
		} else {
			$sql .= ' * ';
		}

		$sql .= 'FROM ' . $wpdb->prefix . self::$tables[ $table ];

		// Build WHERE clause using prepared statements.
		$prepare_values = array();
		$where_clauses  = array();

		if ( ! empty( $args['where'] ) ) {
			foreach ( $args['where'] as $key => $where ) {
				// Sanitize column name — only allow alphanumeric and underscores.
				$column = preg_replace( '/[^a-zA-Z0-9_]/', '', $key );

				// Determine the comparison operator.
				$relation          = '=';
				$allowed_relations = array( '=', '!=', '>', '<', '>=', '<=', 'LIKE', 'NOT LIKE', 'IN', 'NOT IN' );
				if ( ! empty( $where['relation'] ) && in_array( strtoupper( trim( $where['relation'] ) ), $allowed_relations, true ) ) {
					$relation = strtoupper( trim( $where['relation'] ) );
				}

				if ( is_array( $where['value'] ) ) {
					$placeholders    = array_fill( 0, count( $where['value'] ), '%s' );
					$where_clauses[] = $column . ' IN (' . implode( ', ', $placeholders ) . ')';
					$prepare_values  = array_merge( $prepare_values, $where['value'] );
				} elseif ( is_numeric( $where['value'] ) ) {
					$where_clauses[]  = $column . ' ' . $relation . ' %d';
					$prepare_values[] = $where['value'];
				} else {
					$where_clauses[]  = $column . ' ' . $relation . ' %s';
					$prepare_values[] = $where['value'];
				}
			}
		}

		// Detections only, after the caller's conditions.
		if ( 'log' === $table && empty( $args['include_non_detections'] ) ) {
			$where_clauses[] = self::detections_sql();
		}

		if ( ! empty( $where_clauses ) ) {
			$sql .= ' WHERE ' . implode( ' AND ', $where_clauses );
		}

		if ( ! empty( $args['orderby'] ) ) {
			$orderby = $args['orderby'];
			if ( ! empty( $args['order'] ) ) {
				$orderby .= ' ' . $args['order'];
			}

			$sanitized_orderby = sanitize_sql_orderby( $orderby );
			if ( $sanitized_orderby ) {
				$sql .= ' ORDER BY ' . $sanitized_orderby;
			}
		}

		if ( ! empty( $args['limit'] ) ) {
			$sql .= ' LIMIT ' . absint( $args['limit'] );
		}

		if ( ! empty( $args['offset'] ) ) {
			$sql .= ' OFFSET ' . absint( $args['offset'] );
		}

		// Use prepared statement if we have values to bind.
		if ( ! empty( $prepare_values ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			return $wpdb->get_results( $wpdb->prepare( $sql, $prepare_values ), ARRAY_A );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		return $wpdb->get_results( $sql, ARRAY_A );
	}
}
