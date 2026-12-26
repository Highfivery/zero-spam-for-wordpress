<?php
/**
 * Utilities class
 *
 * @package ZeroSpam
 */

namespace ZeroSpam\Core;

use ZeroSpam;

// Security Note: Blocks direct access to the plugin PHP files.
defined( 'ABSPATH' ) || die();

/**
 * Utilities
 */
class Utilities {

	/**
	 * Whether SCRIPT_DEBUG is on, read once per request (see asset_version()).
	 *
	 * @var bool|null
	 */
	private static $script_debug = null;

	/**
	 * Version string for one of the plugin's own CSS or JS files.
	 *
	 * With SCRIPT_DEBUG on (development sites) it is the file's modification
	 * time, so browsers load an edited file at once; otherwise it is the
	 * plugin version, so caches are only busted by a release.
	 *
	 * @since 5.7.14
	 *
	 * @param string $relative_path Path relative to the plugin directory, e.g. assets/fonts/fonts.css.
	 * @return string Version for wp_enqueue_style()/wp_enqueue_script().
	 */
	public static function asset_version( string $relative_path ): string {
		if ( null === self::$script_debug ) {
			self::$script_debug = defined( 'SCRIPT_DEBUG' ) && true === constant( 'SCRIPT_DEBUG' );
		}

		if ( self::$script_debug ) {
			$file = ZEROSPAM_PATH . ltrim( $relative_path, '/' );

			if ( is_file( $file ) ) {
				$mtime = filemtime( $file );

				if ( false !== $mtime ) {
					return (string) $mtime;
				}
			}
		}

		return ZEROSPAM_VERSION;
	}

	/**
	 * The current user's display preferences for Zero Spam's 6.0 screens
	 * (ui/prefs: `theme` light, dark or auto; `reduce_motion`), as the
	 * markup's data-zs-theme and data-zs-motion attributes need them.
	 *
	 * "auto" follows the operating system only inside the plugin's own
	 * screens (the app shell). Elsewhere in wp-admin (the dashboard widget
	 * under WordPress's white postbox header) "auto" renders light; dark
	 * only when the user chose dark.
	 *
	 * @since 6.0.0
	 *
	 * @param bool     $plugin_screen Whether the markup is on one of the plugin's own screens.
	 * @param int|null $user_id       User (default: the current user).
	 * @return array{theme: string, reduce_motion: bool} Theme: light, dark or auto (auto only on the plugin's screens).
	 */
	public static function display_prefs( bool $plugin_screen = true, ?int $user_id = null ): array {
		$stored = get_user_meta( $user_id ?? get_current_user_id(), 'zerospam_ui', true );
		$theme  = is_array( $stored ) && isset( $stored['theme'] ) && in_array( $stored['theme'], array( 'light', 'dark', 'auto' ), true ) ? (string) $stored['theme'] : 'auto';

		if ( ! $plugin_screen && 'auto' === $theme ) {
			$theme = 'light';
		}

		return array(
			'theme'         => $theme,
			'reduce_motion' => is_array( $stored ) && isset( $stored['reduce_motion'] ) && true === $stored['reduce_motion'],
		);
	}

	/**
	 * Admin pages other code links to, by view: [ path, network ].
	 *
	 * @var array<string, array{0: string, 1: bool}>
	 */
	const ADMIN_LINKS = array(
		'activity'         => array( 'admin.php?page=zero-spam-activity', false ),
		'api-monitoring'   => array( 'admin.php?page=zero-spam-settings&tab=api', false ),
		'license'          => array( 'admin.php?page=zero-spam-protection&tab=intelligence&card=zerospam', false ),
		'network-activity' => array( 'admin.php?page=zero-spam-network&tab=stats', true ),
		'network-license'  => array( 'admin.php?page=zero-spam-network&tab=settings', true ),
		'settings'         => array( 'admin.php?page=zero-spam-settings', false ),
		'network-settings' => array( 'admin.php?page=zero-spam-network&tab=settings', true ),
		'no-lockout'       => array( 'admin.php?page=zero-spam-rules&tab=no-lockout', false ),
		'allowlist'        => array( 'admin.php?page=zero-spam-rules&tab=allowlist', false ),
		'proxies'          => array( 'admin.php?page=zero-spam-settings&section=proxies', false ),
	);

	/**
	 * Address of a Zero Spam admin view.
	 *
	 * @since 6.0.0
	 *
	 * @param string $view activity, api-monitoring, license, settings, no-lockout, allowlist, proxies, network-activity, network-license or network-settings.
	 * @return string Unescaped admin URL, or '' for an unknown view.
	 */
	public static function admin_link( string $view ): string {
		if ( ! isset( self::ADMIN_LINKS[ $view ] ) ) {
			return '';
		}

		list( $path, $network ) = self::ADMIN_LINKS[ $view ];

		return $network ? network_admin_url( $path ) : admin_url( $path );
	}

	/**
	 * Address of the activity log: the Activity screen, or the network
	 * page's Statistics tab.
	 *
	 * @since 6.0.0
	 *
	 * @param bool $network Whether the network admin's activity is wanted.
	 * @return string Unescaped admin URL.
	 */
	public static function activity_url( bool $network = false ): string {
		return self::admin_link( $network ? 'network-activity' : 'activity' );
	}

	/**
	 * Returns a clean domain name
	 *
	 * @param string $domain Domain name.
	 */
	public static function clean_domain( $domain ) {
		$domain_url = esc_url( $domain );

		return str_ireplace( 'www.', '', wp_parse_url( $domain_url, PHP_URL_HOST ) );
	}

	/**
	 * Returns the time since two dates.
	 *
	 * @param string $date1 First date.
	 * @param string $date2 Second date.
	 * @param string $period Period to return (d = days, y = years, m = months, h = hours, i = minutes, s = seconds, f = microseconds).
	 */
	public static function time_since( $date1, $date2, $period = 'd' ) {
		$first_date  = new \DateTime( $date1 );
		$second_date = new \DateTime( $date2 );
		$diff        = $first_date->diff( $second_date );

		return $diff->$period;
	}

	/**
	 * Recursive sanitation for an array.
	 *
	 * Keys are sanitized as well as values: PHP turns a submitted field name such
	 * as `field[<img src=x onerror=…>]` into an array key, so keys are just as
	 * attacker-controlled as values.
	 *
	 * @param mixed  $data Array (or single value) to sanitize.
	 * @param string $type  Type of sanitization.
	 */
	public static function sanitize_array( $data, $type = 'sanitize_text_field' ) {
		if ( ! is_array( $data ) ) {
			switch ( $type ) {
				case 'sanitize_text_field':
					$data = sanitize_text_field( $data );
					break;
				case 'esc_html':
					$data = esc_html( $data );
					break;
				default:
					$data = sanitize_text_field( $data );
			}
		} else {
			$sanitized = array();
			foreach ( $data as $key => $value ) {
				$key = is_string( $key ) ? sanitize_text_field( $key ) : $key;

				if ( is_array( $value ) ) {
					$sanitized[ $key ] = self::sanitize_array( $value, $type );
				} else {
					switch ( $type ) {
						case 'sanitize_text_field':
							$sanitized[ $key ] = sanitize_text_field( $value );
							break;
						case 'esc_html':
							$sanitized[ $key ] = esc_html( $value );
							break;
						default:
							$sanitized[ $key ] = sanitize_text_field( $value );
					}
				}
			}
			$data = $sanitized;
		}

		return $data;
	}

	/**
	 * Deletes the error log
	 */
	public static function delete_error_log() {
		$upload_dir = wp_upload_dir();
		$upload_dir = $upload_dir['basedir'];
		$file       = $upload_dir . '/zerospam.log';

		if ( file_exists( $file ) ) {
			wp_delete_file( $file );
		}
	}

	/**
	 * Returns an array from the Zero Spam error log.
	 */
	public static function get_error_log() {
		global $wp_filesystem;
		if ( empty( $wp_filesystem ) ) {
			require_once ABSPATH . '/wp-admin/includes/file.php';
			WP_Filesystem();
		}

		$upload_dir = wp_upload_dir();
		$upload_dir = $upload_dir['basedir'];
		$file       = $upload_dir . '/zerospam.log';

		if ( $file && file_exists( $file ) ) {
			$text = $wp_filesystem->get_contents( $file );
			if ( ! $text ) {
				return false;
			}

			return $text;
		}

		return false;
	}

	/**
	 * Determines if an email is valid.
	 *
	 * Its domain must be able to receive email: it has a mail server (MX) or,
	 * without one, an IPv4 or IPv6 address (RFC 5321, section 5.1). When the
	 * DNS server gives no answer the address is accepted: that says nothing
	 * about the sender.
	 *
	 * @param string $email Email address.
	 */
	public static function is_email( $email ) {
		if ( ! is_email( $email ) ) {
			return false;
		}

		// Check the email domain.
		if ( function_exists( 'checkdnsrr' ) ) {
			$email_domain = substr( $email, strpos( $email, '@' ) + 1 );
			$dns_types    = array(
				'MX'   => DNS_MX,
				'A'    => DNS_A,
				'AAAA' => DNS_AAAA,
			);

			foreach ( $dns_types as $name => $type ) {
				if ( checkdnsrr( $email_domain, $name ) ) {
					return true;
				}

				// checkdnsrr() also says false when the lookup failed; dns_get_record() returns false only then (an empty array for no records).
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A failed lookup raises a warning; it is handled here.
				if ( function_exists( 'dns_get_record' ) && false === @dns_get_record( $email_domain, $type ) ) {
					return true;
				}
			}

			return false;
		}

		return true;
	}

	/**
	 * Determines if an email has been blocked by it's domain.
	 *
	 * @param string $email Email address.
	 */
	public static function is_email_domain_blocked( $email ) {
		$blocked_domains = self::blocked_email_domain_index();
		$domain          = explode( '@', (string) $email );
		$domain          = trim( (string) array_pop( $domain ) );

		return '' !== $domain && isset( $blocked_domains[ $domain ] );
	}

	/**
	 * Returns the saved blocked email domains.
	 *
	 * @return string[]|false
	 */
	public static function get_blocked_email_domains() {
		$domains = array_keys( self::blocked_email_domain_index() );

		return empty( $domains ) ? false : array_map( 'strval', $domains );
	}

	/**
	 * The blocked email domains as a lookup (domain => true), parsed once per
	 * request for each list value: a form may check several addresses, and
	 * the list can hold tens of thousands of domains (#404).
	 *
	 * @return array<string, true>
	 */
	private static function blocked_email_domain_index(): array {
		static $source = null;
		static $index  = array();

		$raw = \ZeroSpam\Core\Settings::get_settings( 'blocked_email_domains' );
		if ( is_array( $raw ) ) {
			$raw = implode( "\n", array_filter( $raw, 'is_scalar' ) ); // A list stored as an array still blocks.
		}
		if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
			return array();
		}

		// Settings keeps the value for the request, so an unchanged list is the
		// same string and this comparison is immediate; a changed list is parsed again.
		if ( $raw !== $source ) {
			$index = array();
			foreach ( explode( "\n", $raw ) as $line ) {
				$line = trim( $line );
				// A plain domain is what sanitize_text_field() would return anyway;
				// only other lines need it (it costs regular expressions per line).
				if ( '' !== $line && ! preg_match( '/^[A-Za-z0-9.-]+$/', $line ) ) {
					$line = sanitize_text_field( $line );
				}
				if ( '' !== $line && '0' !== $line ) {
					$index[ $line ] = true;
				}
			}
			$source = $raw;
		}

		return $index;
	}

	/**
	 * Returns list of recommended blocked email domains.
	 */
	public static function blocked_email_domains() {
		global $wp_filesystem;
		if ( empty( $wp_filesystem ) ) {
			require_once ABSPATH . '/wp-admin/includes/file.php';
			WP_Filesystem();
		}

		$text = $wp_filesystem->get_contents( ZEROSPAM_PATH . 'assets/disposable-email-domains.txt' );
		if ( ! $text ) {
			return false;
		}

		$emails_array = explode( "\n", $text );
		$emails_array = array_map( 'trim', $emails_array );
		$emails_array = array_filter( $emails_array ); // Remove empty lines.

		return $emails_array;
	}

	/**
	 * Refreshes the .htaccess file
	 */
	public static function refresh_htaccess() {
		// Check IP Block Method setting.
		$settings = \ZeroSpam\Core\Settings::get_settings( 'block_method' );

		if ( ! $settings || 'php' === $settings ) {
			return false;
		}

		// A network shares one .htaccess at its root, which only the main site
		// writes: a subsite's own addresses would replace the main site's.
		// Every site still blocks its addresses in PHP.
		if ( is_multisite() && ! is_main_site() ) {
			return false;
		}

		// Also called outside wp-admin (the update migration runs on any request).
		if ( ! function_exists( 'get_home_path' ) || ! function_exists( 'insert_with_markers' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/misc.php';
		}

		/**
		 * Filters the path of the .htaccess file Zero Spam writes its deny rules to.
		 *
		 * @since 5.7.14
		 *
		 * @param string $htaccess_file Full path. Default: .htaccess in the WordPress home directory.
		 */
		$htaccess_file = (string) apply_filters( 'zerospam_htaccess_file', get_home_path() . '.htaccess' );
		if ( wp_is_writable( $htaccess_file ) ) {
			// No IP is blocked any more: the empty list clears the rules between
			// the markers, so the last unblocked address is not left denied.
			$lines = self::htaccess_rules( (string) $settings );

			if ( insert_with_markers( $htaccess_file, 'Zero Spam for WordPress', $lines ) ) {
				return true;
			} else {
				self::log( 'Unable to update the .htacess file, unknown error.' );
			}
		} else {
			self::log( 'Unable to update the .htacess file, unwriteable.' );
		}

		return false;
	}

	/**
	 * The .htaccess deny rules for the IPs blocked now.
	 *
	 * Administrator addresses that are never locked out (Admin_Safe_IPs) are
	 * left out, as they are in the PHP block check.
	 *
	 * @param string $method Block method: `htaccess_legacy` or `htaccess_modern`.
	 * @return string[] Rule lines, empty when no IP is denied.
	 */
	public static function htaccess_rules( string $method ): array {
		$denied_ips = array();
		$safe_ips   = \ZeroSpam\Core\Admin_Safe_IPs::get_ips();

		foreach ( (array) \ZeroSpam\Includes\DB::get_blocked() as $record ) {
			$details = \ZeroSpam\Core\Access::get_blocked_details( $record );
			if ( $details['blocked'] && ! in_array( (string) $details['details']['user_ip'], $safe_ips, true ) ) {
				$denied_ips[] = $details['details']['user_ip'];
			}
		}

		if ( ! $denied_ips ) {
			return array();
		}

		if ( 'htaccess_legacy' === $method ) {
			return array( 'Deny from ' . implode( ' ', $denied_ips ) );
		}

		if ( 'htaccess_modern' === $method ) {
			return array(
				'<RequireAll>',
				'Require all granted',
				'Require not ip ' . implode( ' ', $denied_ips ),
				'</RequireAll>',
			);
		}

		return array();
	}

	/**
	 * Update a plugin settings.
	 *
	 * @param string $key Setting key.
	 * @param string $value Setting value.
	 */
	public static function update_setting( $key, $value ) {
		$settings = \ZeroSpam\Core\Settings::get_settings_without_lists();
		if ( empty( $settings[ $key ] ) ) {
			self::log( $key . ' is not a valid setting key.' );
			return false;
		}

		// Handle blocked_email_domains separately — it uses a standalone option
		// to prevent autoloading large data on every page load.
		if ( 'blocked_email_domains' === $key ) {
			update_option( 'zerospam_blocked_email_domains', $value, false );
			return true;
		}

		$module          = $settings[ $key ]['module'];
		$module_settings = get_option( "zero-spam-$module" );

		if ( ! is_array( $module_settings ) ) {
			$module_settings = array();
		}

		$module_settings[ $key ] = $value;

		update_option( "zero-spam-$module", $module_settings, true );

		// Saved settings make the site configured (and end a pending first-run setup).
		\ZeroSpam\Core\Admin\Onboarding::settings_saved();

		return true;
	}

	/**
	 * Write an entry to a log file in the uploads directory.
	 *
	 * @param mixed  $entry String or array of the information to write to the log.
	 * @param string $mode Optional. The type of write. See 'mode' at https://www.php.net/manual/en/function.fopen.php.
	 * @param string $file Optional. The file basename for the .log file.
	 * @return boolean|int Number of bytes written to the lof file, false otherwise.
	 */
	public static function log( $entry, $mode = 'a', $file = 'zerospam' ) {
		// Get WordPress uploads directory.
		$upload_dir = wp_upload_dir();
		$upload_dir = $upload_dir['basedir'];

		// If the entry is array, json_encode.
		if ( is_array( $entry ) ) {
			$entry = wp_json_encode( $entry );
		}

		// Sanitize the file name to prevent path traversal.
		$file = sanitize_file_name( $file );

		// Only allow append mode for safety.
		$allowed_modes = array( 'a', 'w' );
		if ( ! in_array( $mode, $allowed_modes, true ) ) {
			$mode = 'a';
		}

		// Write the log file.
		$file_path   = $upload_dir . '/' . $file . '.log';
		$file_handle = fopen( $file_path, $mode ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $file_handle ) {
			return false;
		}

		$bytes = fwrite( $file_handle, current_time( 'mysql' ) . '::' . $entry . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		fclose( $file_handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return $bytes;
	}

	/**
	 * Cache for allowed words to avoid repeated lookups within a single request.
	 *
	 * @since 5.7.8
	 * @var array|false|null
	 */
	private static $allowed_words_cache = null;

	/**
	 * Cache for minimum disallowed word length setting within a single request.
	 *
	 * @since 5.7.8
	 * @var int|null
	 */
	private static $min_length_cache = null;

	/**
	 * Returns the list of POST field keys that should be excluded from
	 * disallowed word and blocked email domain checks.
	 *
	 * These are system/security token fields that contain non-user-input data
	 * (e.g. CAPTCHA response tokens, nonces, form metadata) and should never
	 * be validated against the disallowed words list.
	 *
	 * @since 5.7.8
	 *
	 * @return array Filterable array of field key names to skip.
	 */
	public static function get_excluded_fields() {
		$excluded = array(
			// Contact Form 7 internal fields.
			'_wpcf7',
			'_wpcf7_version',
			'_wpcf7_locale',
			'_wpcf7_unit_tag',
			'_wpcf7_container_post',
			'_wpcf7_posted_data_hash',
			'_wpcf7_recaptcha_response',
			// Cloudflare Turnstile.
			'cf-turnstile-response',
			// Google reCAPTCHA.
			'g-recaptcha-response',
			// hCaptcha.
			'h-captcha-response',
			'hcaptcha-widget-id',
			// Zero Spam's own fields.
			'zerospam_david_walsh_key',
			// WordPress internals.
			'_wpnonce',
			'_wp_http_referer',
			// Gravity Forms internals.
			'is_submit',
			'gform_submit',
			'gform_unique_id',
			'gform_target_page_number',
			'gform_source_page_number',
			'gform_field_values',
			// Formidable internals.
			'frm_action',
			'form_id',
			'frm_submit_entry',
			'_wp_original_http_referer',
		);

		// Add the honeypot field name so it's not double-checked.
		$excluded[] = self::get_honeypot();

		/**
		 * Filters the list of POST field keys excluded from spam content checks.
		 *
		 * Use this to add custom fields (e.g. third-party CAPTCHA tokens) that
		 * should not be validated against the disallowed words list.
		 *
		 * @param array $excluded Array of field key names to skip.
		 */
		return apply_filters( 'zerospam_excluded_fields', $excluded );
	}

	/**
	 * Forgets the allowed words and minimum word length read in this request
	 * (after they are changed).
	 *
	 * @since 6.0.0
	 */
	public static function reset_word_caches(): void {
		self::$allowed_words_cache = null;
		self::$min_length_cache    = null;
	}

	/**
	 * Returns the cached minimum disallowed word length setting.
	 *
	 * @since 5.7.8
	 *
	 * @return int Minimum word length (0 means check all words).
	 */
	public static function get_min_disallowed_length() {
		if ( null !== self::$min_length_cache ) {
			return self::$min_length_cache;
		}

		$value                  = \ZeroSpam\Core\Settings::get_settings( 'disallowed_min_length' );
		self::$min_length_cache = max( 0, intval( $value ) );

		return self::$min_length_cache;
	}

	/**
	 * Returns the user-configured allowed words list.
	 *
	 * Allowed words are excluded from disallowed word matching to prevent
	 * false positives when a user's email, domain, or business name contains
	 * a string that appears in the blocklist.
	 *
	 * @since 5.7.8
	 *
	 * @return array|false Array of lowercase allowed word strings, or false if none.
	 */
	public static function get_allowed_words() {
		if ( null !== self::$allowed_words_cache ) {
			return self::$allowed_words_cache;
		}

		$settings = \ZeroSpam\Core\Settings::get_settings( 'allowed_words' );
		if ( empty( $settings ) ) {
			self::$allowed_words_cache = false;
			return false;
		}

		$words = explode( "\n", $settings );
		$words = array_map(
			function ( $w ) {
				return strtolower( trim( $w ) );
			},
			$words
		);
		$words = array_filter( $words );

		self::$allowed_words_cache = empty( $words ) ? false : $words;

		return self::$allowed_words_cache;
	}

	/**
	 * Checks an array of form fields for blocked email domains and disallowed words.
	 *
	 * Centralized validation used by form integration modules. Automatically
	 * skips excluded system/token fields returned by get_excluded_fields().
	 *
	 * @since 5.7.8
	 *
	 * @param array $fields              Key-value array of field names to values.
	 * @param bool  $check_blocked_emails Whether to check for blocked email domains.
	 * @param bool  $check_disallowed     Whether to check against the disallowed words list.
	 * @return array Array of validation error type strings (e.g. 'blocked_email_domain', 'disallowed_list').
	 */
	public static function check_fields_for_spam( $fields, $check_blocked_emails = true, $check_disallowed = true ) {
		$errors          = array();
		$excluded_fields = self::get_excluded_fields();

		foreach ( $fields as $key => $value ) {
			if ( ! is_string( $value ) || empty( trim( $value ) ) ) {
				continue;
			}

			// Skip system/security token fields.
			if ( in_array( $key, $excluded_fields, true ) ) {
				continue;
			}

			$value = trim( $value );

			// Check for blocked email domains.
			// If a blocked domain is found, break immediately — no need to
			// also run the disallowed words check on the same value.
			if ( $check_blocked_emails && self::is_email( $value ) && self::is_email_domain_blocked( $value ) ) {
				$errors[] = 'blocked_email_domain';
				break;
			}

			// Check against disallowed words list.
			// Note: email values that pass the blocked domain check above will
			// still be checked here for disallowed words, as whole words
			// (is_disallowed()): an address can hold a spam word, but not by
			// accident in the middle of someone's name.
			if ( $check_disallowed && self::is_disallowed( $value ) ) {
				$errors[] = 'disallowed_list';
				break;
			}
		}

		return $errors;
	}

	/**
	 * Temporarily filters the disallowed_keys option to remove allowed words.
	 *
	 * Used to make wp_check_comment_disallowed_list() respect the allowed words
	 * setting. Call remove_allowed_words_filter() to clean up after use.
	 *
	 * @since 5.7.8
	 */
	public static function add_allowed_words_filter() {
		add_filter( 'option_disallowed_keys', array( __CLASS__, 'filter_disallowed_keys' ) );
	}

	/**
	 * Removes the temporary disallowed_keys filter.
	 *
	 * @since 5.7.8
	 */
	public static function remove_allowed_words_filter() {
		remove_filter( 'option_disallowed_keys', array( __CLASS__, 'filter_disallowed_keys' ) );
	}

	/**
	 * Filters the disallowed_keys option value to strip out allowed words
	 * and words below the minimum length threshold.
	 *
	 * @since 5.7.8
	 *
	 * @param string $value The raw disallowed_keys option value.
	 * @return string Filtered disallowed_keys value.
	 */
	public static function filter_disallowed_keys( $value ) {
		if ( empty( $value ) ) {
			return $value;
		}

		$allowed_words = self::get_allowed_words();
		$min_length    = self::get_min_disallowed_length();

		if ( ! $allowed_words && 0 === $min_length ) {
			return $value;
		}

		$words    = explode( "\n", $value );
		$filtered = array();

		foreach ( $words as $word ) {
			$trimmed = trim( $word );
			if ( empty( $trimmed ) ) {
				continue;
			}

			// Skip words below minimum length.
			if ( $min_length > 0 && mb_strlen( $trimmed ) < $min_length ) {
				continue;
			}

			// Skip words in the allowed list.
			if ( $allowed_words && in_array( strtolower( $trimmed ), $allowed_words, true ) ) {
				continue;
			}

			$filtered[] = $word;
		}

		return implode( "\n", $filtered );
	}

	/**
	 * Validates submitted data against the WP core disallowed list.
	 *
	 * Respects the allowed words setting and minimum word length threshold
	 * to reduce false positives from short blacklist entries or strings that
	 * legitimately appear in user email addresses and domains.
	 *
	 * @since 5.0.0
	 * @since 5.7.8 Added allowed words and minimum word length support.
	 * @since 6.0.0 Entries match whole inside email addresses (matches_whole()).
	 *
	 * @param string $content The content to check.
	 * @return bool True if the content contains a disallowed word.
	 */
	public static function is_disallowed( $content ) {
		$disallowed_keys = trim( get_option( 'disallowed_keys' ) );
		if ( empty( $disallowed_keys ) ) {
			return false;
		}

		$allowed_words    = self::get_allowed_words();
		$min_length       = self::get_min_disallowed_length();
		$disallowed_words = explode( "\n", $disallowed_keys );

		// Ensure HTML tags are not being used to bypass the list of disallowed characters and words.
		$content  = wp_strip_all_tags( $content );
		$is_email = (bool) is_email( $content );

		foreach ( (array) $disallowed_words as $word ) {
			$word = trim( $word );

			if ( empty( $word ) ) {
				continue;
			}

			// Skip words below the minimum length threshold.
			if ( $min_length > 0 && mb_strlen( $word ) < $min_length ) {
				continue;
			}

			// Skip words that are in the allowed list.
			if ( $allowed_words && in_array( strtolower( $word ), $allowed_words, true ) ) {
				continue;
			}

			// Most of a long list is not in the content at all: no regular expression for those.
			if ( false === stripos( $content, $word ) ) {
				continue;
			}

			$has_at = false !== strpos( $word, '@' );

			if ( ! $is_email && ! $has_at ) {
				return true;
			}

			if ( self::matches_whole( $word, $content, $has_at ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a disallowed entry appears whole in an email address.
	 *
	 * A list entry such as "ugg" or "123@" must not refuse hugg@example.com or
	 * jane123@example.com: people do not choose what their address happens to
	 * contain. An edge of the entry that is a letter or digit must not run on
	 * into another one, and an entry with an @ must match the whole name or
	 * domain label next to it, so "123@" also passes jane.123@example.com. An
	 * edge that is punctuation, as in "@gmai.", is the entry's own boundary.
	 *
	 * @since 6.0.0
	 *
	 * @param string $word    The list entry.
	 * @param string $content The content.
	 * @param bool   $has_at  Whether the entry holds an @.
	 * @return bool True if it appears whole.
	 */
	private static function matches_whole( string $word, string $content, bool $has_at ): bool {
		// Bytes above 0x7F are the letters of other alphabets (no /u: invalid UTF-8 would stop every match).
		$letters = 'a-z0-9\\x80-\\xff';
		$before  = ctype_alnum( $word[0] ) ? '(?<![' . $letters . ( $has_at ? '._+\\-' : '' ) . '])' : '';
		$after   = ctype_alnum( substr( $word, -1 ) ) ? '(?![' . $letters . ( $has_at ? '\\-' : '' ) . '])' : '';

		return 1 === preg_match( '#' . $before . preg_quote( $word, '#' ) . $after . '#i', $content );
	}

	/**
	 * Returns the default detection meta title.
	 *
	 * Nothing in the plugin has called it since 6.0.0 (the 5.x screens that
	 * showed it are gone), so the `zerospam_detection_title` filter no longer
	 * fires on its own. Removed in 7.0.0.
	 *
	 * @deprecated 6.0.1 No replacement.
	 *
	 * @param string $setting_msg_key Optional. Setting message key.
	 */
	public static function detection_title( $setting_msg_key = false ) {
		_deprecated_function( __METHOD__, '6.0.1' );

		$title = __( 'Blocked for Suspected Malicious IP/Spam', 'zero-spam' );

		return apply_filters_deprecated( 'zerospam_detection_title', array( $title, $setting_msg_key ), '6.0.1' );
	}

	/**
	 * The default message a blocked submission gets.
	 *
	 * It is shown for every failed check (a form's hidden trap, disallowed
	 * words, a blocked email domain, a reputation lookup), so it does not say
	 * that the visitor's IP address was flagged: most of the time it was not.
	 *
	 * @since 6.0.0
	 *
	 * @return string The message.
	 */
	public static function spam_message(): string {
		return __( 'This looks like spam, so it wasn\'t accepted. If we got that wrong, please try again or contact the site owner.', 'zero-spam' );
	}

	/**
	 * Returns the default detection message.
	 *
	 * @param string $setting_msg_key Optional. Setting message key.
	 */
	public static function detection_message( $setting_msg_key = false ) {
		$message = self::spam_message();

		if ( $setting_msg_key && ! empty( ZeroSpam\Core\Settings::get_settings( $setting_msg_key ) ) ) {
			$message = ZeroSpam\Core\Settings::get_settings( $setting_msg_key );
		}

		return apply_filters( 'zerospam_detection_message', $message, $setting_msg_key );
	}

	/**
	 * Returns an array of countries.
	 *
	 * @access public
	 *
	 * @param string|false $key Optional. Country code to return the name of.
	 */
	public static function countries( $key = false ) {
		$countries = apply_filters(
			'zerospam_countries',
			array(
				'AF' => 'Afghanistan',
				'AL' => 'Albania',
				'DZ' => 'Algeria',
				'AS' => 'American Samoa',
				'AD' => 'Andorra',
				'AO' => 'Angola',
				'AI' => 'Anguilla',
				'AQ' => 'Antarctica',
				'AG' => 'Antigua and Barbuda',
				'AR' => 'Argentina',
				'AM' => 'Armenia',
				'AW' => 'Aruba',
				'AU' => 'Australia',
				'AT' => 'Austria',
				'AZ' => 'Azerbaijan',
				'BS' => 'Bahamas',
				'BH' => 'Bahrain',
				'BD' => 'Bangladesh',
				'BB' => 'Barbados',
				'BY' => 'Belarus',
				'BE' => 'Belgium',
				'BZ' => 'Belize',
				'BJ' => 'Benin',
				'BM' => 'Bermuda',
				'BT' => 'Bhutan',
				'BO' => 'Bolivia',
				'BA' => 'Bosnia and Herzegovina',
				'BW' => 'Botswana',
				'BV' => 'Bouvet Island',
				'BR' => 'Brazil',
				'IO' => 'British Indian Ocean Territory',
				'BN' => 'Brunei Darussalam',
				'BG' => 'Bulgaria',
				'BF' => 'Burkina Faso',
				'BI' => 'Burundi',
				'KH' => 'Cambodia',
				'CM' => 'Cameroon',
				'CA' => 'Canada',
				'CV' => 'Cape Verde',
				'KY' => 'Cayman Islands',
				'CF' => 'Central African Republic',
				'TD' => 'Chad',
				'CL' => 'Chile',
				'CN' => 'China',
				'CX' => 'Christmas Island',
				'CC' => 'Cocos (Keeling) Islands',
				'CO' => 'Colombia',
				'KM' => 'Comoros',
				'CG' => 'Congo',
				'CD' => 'Congo, the Democratic Republic of the',
				'CK' => 'Cook Islands',
				'CR' => 'Costa Rica',
				'CI' => 'Cote D\'Ivoire',
				'HR' => 'Croatia',
				'CU' => 'Cuba',
				'CY' => 'Cyprus',
				'CZ' => 'Czech Republic',
				'DK' => 'Denmark',
				'DJ' => 'Djibouti',
				'DM' => 'Dominica',
				'DO' => 'Dominican Republic',
				'EC' => 'Ecuador',
				'EG' => 'Egypt',
				'SV' => 'El Salvador',
				'GQ' => 'Equatorial Guinea',
				'ER' => 'Eritrea',
				'EE' => 'Estonia',
				'ET' => 'Ethiopia',
				'FK' => 'Falkland Islands (Malvinas)',
				'FO' => 'Faroe Islands',
				'FJ' => 'Fiji',
				'FI' => 'Finland',
				'FR' => 'France',
				'GF' => 'French Guiana',
				'PF' => 'French Polynesia',
				'TF' => 'French Southern Territories',
				'GA' => 'Gabon',
				'GM' => 'Gambia',
				'GE' => 'Georgia',
				'DE' => 'Germany',
				'GH' => 'Ghana',
				'GI' => 'Gibraltar',
				'GR' => 'Greece',
				'GL' => 'Greenland',
				'GD' => 'Grenada',
				'GP' => 'Guadeloupe',
				'GU' => 'Guam',
				'GT' => 'Guatemala',
				'GN' => 'Guinea',
				'GW' => 'Guinea-Bissau',
				'GY' => 'Guyana',
				'HT' => 'Haiti',
				'HM' => 'Heard Island and Mcdonald Islands',
				'VA' => 'Holy See (Vatican City State)',
				'HN' => 'Honduras',
				'HK' => 'Hong Kong',
				'HU' => 'Hungary',
				'IS' => 'Iceland',
				'IN' => 'India',
				'ID' => 'Indonesia',
				'IR' => 'Iran, Islamic Republic of',
				'IQ' => 'Iraq',
				'IE' => 'Ireland',
				'IL' => 'Israel',
				'IT' => 'Italy',
				'JM' => 'Jamaica',
				'JP' => 'Japan',
				'JO' => 'Jordan',
				'KZ' => 'Kazakhstan',
				'KE' => 'Kenya',
				'KI' => 'Kiribati',
				'KP' => 'Korea, Democratic People\'s Republic of',
				'KR' => 'Korea, Republic of',
				'KW' => 'Kuwait',
				'KG' => 'Kyrgyzstan',
				'LA' => 'Lao People\'s Democratic Republic',
				'LV' => 'Latvia',
				'LB' => 'Lebanon',
				'LS' => 'Lesotho',
				'LR' => 'Liberia',
				'LY' => 'Libyan Arab Jamahiriya',
				'LI' => 'Liechtenstein',
				'LT' => 'Lithuania',
				'LU' => 'Luxembourg',
				'MO' => 'Macao',
				'MK' => 'Macedonia, the Former Yugoslav Republic of',
				'MG' => 'Madagascar',
				'MW' => 'Malawi',
				'MY' => 'Malaysia',
				'MV' => 'Maldives',
				'ML' => 'Mali',
				'MT' => 'Malta',
				'MH' => 'Marshall Islands',
				'MQ' => 'Martinique',
				'MR' => 'Mauritania',
				'MU' => 'Mauritius',
				'YT' => 'Mayotte',
				'MX' => 'Mexico',
				'FM' => 'Micronesia, Federated States of',
				'MD' => 'Moldova, Republic of',
				'MC' => 'Monaco',
				'MN' => 'Mongolia',
				'MS' => 'Montserrat',
				'MA' => 'Morocco',
				'MZ' => 'Mozambique',
				'MM' => 'Myanmar',
				'NA' => 'Namibia',
				'NR' => 'Nauru',
				'NP' => 'Nepal',
				'NL' => 'Netherlands',
				'AN' => 'Netherlands Antilles',
				'NC' => 'New Caledonia',
				'NZ' => 'New Zealand',
				'NI' => 'Nicaragua',
				'NE' => 'Niger',
				'NG' => 'Nigeria',
				'NU' => 'Niue',
				'NF' => 'Norfolk Island',
				'MP' => 'Northern Mariana Islands',
				'NO' => 'Norway',
				'OM' => 'Oman',
				'PK' => 'Pakistan',
				'PW' => 'Palau',
				'PS' => 'Palestinian Territory, Occupied',
				'PA' => 'Panama',
				'PG' => 'Papua New Guinea',
				'PY' => 'Paraguay',
				'PE' => 'Peru',
				'PH' => 'Philippines',
				'PN' => 'Pitcairn',
				'PL' => 'Poland',
				'PT' => 'Portugal',
				'PR' => 'Puerto Rico',
				'QA' => 'Qatar',
				'RE' => 'Reunion',
				'RO' => 'Romania',
				'RU' => 'Russian Federation',
				'RW' => 'Rwanda',
				'SH' => 'Saint Helena',
				'KN' => 'Saint Kitts and Nevis',
				'LC' => 'Saint Lucia',
				'PM' => 'Saint Pierre and Miquelon',
				'VC' => 'Saint Vincent and the Grenadines',
				'WS' => 'Samoa',
				'SM' => 'San Marino',
				'ST' => 'Sao Tome and Principe',
				'SA' => 'Saudi Arabia',
				'SN' => 'Senegal',
				'CS' => 'Serbia and Montenegro',
				'SC' => 'Seychelles',
				'SL' => 'Sierra Leone',
				'SG' => 'Singapore',
				'SK' => 'Slovakia',
				'SI' => 'Slovenia',
				'SB' => 'Solomon Islands',
				'SO' => 'Somalia',
				'ZA' => 'South Africa',
				'GS' => 'South Georgia and the South Sandwich Islands',
				'ES' => 'Spain',
				'LK' => 'Sri Lanka',
				'SD' => 'Sudan',
				'SR' => 'Suriname',
				'SJ' => 'Svalbard and Jan Mayen',
				'SZ' => 'Swaziland',
				'SE' => 'Sweden',
				'CH' => 'Switzerland',
				'SY' => 'Syrian Arab Republic',
				'TW' => 'Taiwan, Province of China',
				'TJ' => 'Tajikistan',
				'TZ' => 'Tanzania, United Republic of',
				'TH' => 'Thailand',
				'TL' => 'Timor-Leste',
				'TG' => 'Togo',
				'TK' => 'Tokelau',
				'TO' => 'Tonga',
				'TT' => 'Trinidad and Tobago',
				'TN' => 'Tunisia',
				'TR' => 'Turkey',
				'TM' => 'Turkmenistan',
				'TC' => 'Turks and Caicos Islands',
				'TV' => 'Tuvalu',
				'UG' => 'Uganda',
				'UA' => 'Ukraine',
				'AE' => 'United Arab Emirates',
				'GB' => 'United Kingdom',
				'US' => 'United States',
				'UM' => 'United States Minor Outlying Islands',
				'UY' => 'Uruguay',
				'UZ' => 'Uzbekistan',
				'VU' => 'Vanuatu',
				'VE' => 'Venezuela',
				'VN' => 'Viet Nam',
				'VG' => 'Virgin Islands, British',
				'VI' => 'Virgin Islands, U.S.',
				'WF' => 'Wallis and Futuna',
				'EH' => 'Western Sahara',
				'YE' => 'Yemen',
				'ZM' => 'Zambia',
				'ZW' => 'Zimbabwe',
			)
		);

		if ( $key ) {
			if ( ! empty( $countries[ $key ] ) ) {
				return $countries[ $key ];
			}

			return false;
		}

		return $countries;
	}

	/**
	 * Returns a country flag image URL.
	 *
	 * Unused since 6.0.0: the admin builds flag URLs from its bootstrap
	 * (`boot.urls.flags`). Removed in 7.0.0.
	 *
	 * @deprecated 6.0.1 No replacement.
	 *
	 * @param string $country_code Two-character country code.
	 */
	public static function country_flag_url( $country_code ) {
		_deprecated_function( __METHOD__, '6.0.1' );

		return plugins_url( 'assets/img/flags/' . strtolower( $country_code ) . '.svg', ZEROSPAM );
	}

	/**
	 * Outputs a honeypot field
	 *
	 * @since 5.0.0
	 * @access public
	 *
	 * @return string Returns a HTML honeypot field.
	 */
	public static function honeypot_field() {
		return '<input type="text" name="' . esc_attr( self::get_honeypot() ) . '" value="" style="display: none !important;" />';
	}

	/**
	 * Returns the generated key for checking submissions.
	 *
	 * @access public
	 *
	 * @param bool $regenerate Optional. Whether to generate a new key.
	 * @return string A unique key used for the 'honeypot' field.
	 */
	public static function get_honeypot( $regenerate = false ) {
		$key = get_option( 'wpzerospam_honeypot' );
		if ( ! $key || $regenerate ) {
			$key = wp_generate_password( 5, false, false );
			update_option( 'wpzerospam_honeypot', $key );
		}

		return $key;
	}

	/**
	 * Returns a cache key
	 *
	 * @param array|string $args  Key parts.
	 * @param string|false $table Optional. Prefix (usually a table or service name).
	 */
	public static function cache_key( $args, $table = false ) {
		if ( is_array( $args ) ) {
			$args = implode( '_', $args );
		}

		return sanitize_title( $table . '_' . $args );
	}

	/**
	 * Performs an HTTP request using the GET method and returns its response.
	 *
	 * @param string $endpoint URL to retrieve.
	 * @param array  $args     Request arguments.
	 */
	public static function remote_get( $endpoint, $args = array() ) {
		$response = wp_remote_get( $endpoint, $args );
		if ( is_array( $response ) && ! is_wp_error( $response ) ) {
			return wp_remote_retrieve_body( $response );
		} elseif ( is_wp_error( $response ) ) {
			self::log( $response->get_error_message() );
		}

		return false;
	}

	/**
	 * Performs an HTTP request using the POST method and returns its response.
	 *
	 * @param string $endpoint URL to retrieve.
	 * @param array  $args     Request arguments.
	 */
	public static function remote_post( $endpoint, $args = array() ) {
		$response = wp_remote_post( $endpoint, $args );
		if ( is_array( $response ) && ! is_wp_error( $response ) ) {
			return wp_remote_retrieve_body( $response );
		} elseif ( is_wp_error( $response ) ) {
			self::log( $response->get_error_message() );
		}

		return false;
	}

	/**
	 * Returns the current URL
	 *
	 * @param array $params Array of URL parameters to append to the URL.
	 */
	public static function current_url( $params = array() ) {
		$request_uri = ! empty( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : false;

		$url  = ( isset( $_SERVER['HTTPS'] ) && 'on' === $_SERVER['HTTPS'] ? 'https' : 'http' ) . '://';
		$url .= ! empty( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : '';
		$url .= $request_uri ? $request_uri : '';

		if ( $request_uri && $params ) {

			if ( strpos( $request_uri, '?' ) ) {
				$url .= '&' . implode( '&', $params );
			} else {
				$url .= '?' . implode( '&', $params );
			}
		}

		return $url;
	}

	/**
	 * Checks if an IP is on the whitelist.
	 *
	 * @since 5.0.0
	 * @access public
	 *
	 * Addresses are compared in canonical form (see User::normalize_ip()), so
	 * `2001:DB8::1` on the list matches a visitor seen as `2001:db8:0:0::1`.
	 *
	 * @param string|false $ip IP address.
	 */
	public static function is_whitelisted( $ip ) {
		if ( ! is_string( $ip ) || '' === $ip ) {
			return false;
		}

		$settings = ZeroSpam\Core\Settings::get_settings_without_lists();

		if ( empty( $settings['ip_whitelist']['value'] ) || ! is_string( $settings['ip_whitelist']['value'] ) ) {
			return false;
		}

		$ip_normalized = User::normalize_ip( $ip );

		foreach ( (array) preg_split( '/\R/', $settings['ip_whitelist']['value'] ) as $whitelisted_ip ) {
			$whitelisted_ip = trim( (string) $whitelisted_ip );
			if ( '' === $whitelisted_ip ) {
				continue;
			}

			// Non-IP values (a Debug IP mock, for example) are compared as entered.
			$whitelisted_normalized = User::normalize_ip( $whitelisted_ip );
			if ( '' !== $ip_normalized && '' !== $whitelisted_normalized ? $whitelisted_normalized === $ip_normalized : $whitelisted_ip === $ip ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Cloudflare's IP ranges.
	 *
	 * @see https://www.cloudflare.com/ips/
	 *
	 * @return array
	 */
	public static function cloudflare_ip_ranges() {
		$ranges = array(
			'173.245.48.0/20',
			'103.21.244.0/22',
			'103.22.200.0/22',
			'103.31.4.0/22',
			'141.101.64.0/18',
			'108.162.192.0/18',
			'190.93.240.0/20',
			'188.114.96.0/20',
			'197.234.240.0/22',
			'198.41.128.0/17',
			'162.158.0.0/15',
			'104.16.0.0/13',
			'104.24.0.0/14',
			'172.64.0.0/13',
			'131.0.72.0/22',
			'2400:cb00::/32',
			'2606:4700::/32',
			'2803:f800::/32',
			'2405:b500::/32',
			'2405:8100::/32',
			'2a06:98c0::/29',
			'2c0f:f248::/32',
		);

		/**
		 * Filters the IP ranges Cloudflare connects from.
		 *
		 * @param array $ranges CIDR ranges.
		 */
		return (array) apply_filters( 'zerospam_cloudflare_ip_ranges', $ranges );
	}

	/**
	 * Checks if an IP address is within a CIDR range (IPv4 or IPv6).
	 *
	 * @param string $ip   IP address.
	 * @param string $cidr CIDR range (or a single IP address).
	 * @return bool
	 */
	public static function ip_in_range( $ip, $cidr ) {
		$parts  = explode( '/', (string) $cidr, 2 );
		$ip_bin = @inet_pton( (string) $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$net    = @inet_pton( $parts[0] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		if ( false === $ip_bin || false === $net || strlen( $ip_bin ) !== strlen( $net ) ) {
			return false;
		}

		$max_bits = strlen( $ip_bin ) * 8;
		$bits     = isset( $parts[1] ) && is_numeric( $parts[1] ) ? (int) $parts[1] : $max_bits;
		if ( $bits < 0 || $bits > $max_bits ) {
			return false;
		}

		$bytes = intdiv( $bits, 8 );
		if ( substr( $ip_bin, 0, $bytes ) !== substr( $net, 0, $bytes ) ) {
			return false;
		}

		$remaining = $bits % 8;
		if ( 0 === $remaining ) {
			return true;
		}

		$mask = ( 0xff << ( 8 - $remaining ) ) & 0xff;

		return ( ord( $ip_bin[ $bytes ] ) & $mask ) === ( ord( $net[ $bytes ] ) & $mask );
	}

	/**
	 * Parses a list of IP addresses and CIDR ranges (IPv4 and IPv6).
	 *
	 * Entries may be separated by new lines, commas or spaces, as admins paste
	 * them from their host's documentation. Duplicates are dropped. Ranges
	 * broader than /8 (IPv4) or /32 (IPv6) are rejected as too broad: trusting
	 * them as proxies would trust almost every visitor's X-Forwarded-For.
	 *
	 * @param mixed $value String list, or an array of entries.
	 * @return array{valid: string[], invalid: string[], too_broad: string[]} Valid
	 *         entries, entries that are not an IP address or range, and ranges
	 *         that are too broad.
	 */
	public static function parse_ip_ranges( $value ): array {
		$parsed = array(
			'valid'     => array(),
			'invalid'   => array(),
			'too_broad' => array(),
		);

		if ( is_array( $value ) ) {
			$entries = array_map(
				static function ( $entry ) {
					return is_scalar( $entry ) ? (string) $entry : '';
				},
				$value
			);
		} elseif ( is_string( $value ) ) {
			$entries = preg_split( '/[\s,]+/', $value );
		} else {
			return $parsed;
		}

		foreach ( (array) $entries as $entry ) {
			$entry = trim( (string) $entry );
			if ( '' === $entry ) {
				continue;
			}

			$unmapped = self::unmap_ip_range( $entry );

			if ( null === $unmapped || ! self::is_ip_range( $unmapped ) ) {
				$key = 'invalid';
			} elseif ( self::is_too_broad_range( $unmapped ) ) {
				$key = 'too_broad';
			} else {
				$key   = 'valid';
				$entry = $unmapped;
			}

			if ( ! in_array( $entry, $parsed[ $key ], true ) ) {
				$parsed[ $key ][] = $entry;
			}
		}

		return $parsed;
	}

	/**
	 * Rewrites an IPv4-mapped IPv6 address or range (`::ffff:192.0.2.1`,
	 * `::ffff:192.0.2.0/120`) as IPv4 (`192.0.2.1`, `192.0.2.0/24`).
	 *
	 * Visitor addresses are compared in IPv4 form (User::normalize_ip()), so a
	 * mapped range would silently never match.
	 *
	 * @param string $entry IP address or CIDR range.
	 * @return string|null The entry (rewritten when mapped), or null for a
	 *                     mapped range wider than the IPv4 space (/96).
	 */
	public static function unmap_ip_range( string $entry ): ?string {
		$parts = explode( '/', $entry, 2 );
		if ( false === strpos( $parts[0], ':' ) || false === filter_var( $parts[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			return $entry;
		}

		$binary = inet_pton( $parts[0] );
		if ( false === $binary || str_repeat( "\0", 10 ) . "\xff\xff" !== substr( $binary, 0, 12 ) ) {
			return $entry;
		}

		$ipv4 = inet_ntop( substr( $binary, 12 ) );
		if ( false === $ipv4 ) {
			return null;
		}

		if ( ! isset( $parts[1] ) ) {
			return $ipv4;
		}

		if ( 1 !== preg_match( '/^\d{1,3}$/', $parts[1] ) || (int) $parts[1] < 96 || (int) $parts[1] > 128 ) {
			return null;
		}

		return $ipv4 . '/' . ( (int) $parts[1] - 96 );
	}

	/**
	 * The entries parse_ip_ranges() dropped, as text for a notice: invalid
	 * entries as entered, too-broad ranges with the reason.
	 *
	 * The result is not escaped.
	 *
	 * @param array{invalid: string[], too_broad: string[]} $parsed Result of parse_ip_ranges().
	 * @return string[]
	 */
	public static function describe_dropped_ip_ranges( array $parsed ): array {
		$dropped = $parsed['invalid'];

		foreach ( $parsed['too_broad'] as $range ) {
			$dropped[] = sprintf(
				/* translators: %s: CIDR range, e.g. 0.0.0.0/0 */
				__( '%s (too broad: would trust every visitor\'s X-Forwarded-For)', 'zero-spam' ),
				$range
			);
		}

		return $dropped;
	}

	/**
	 * Whether a string is an IP address or a CIDR range.
	 *
	 * @param string $entry IP address (192.0.2.1, 2001:db8::1) or range (192.0.2.0/24, 2001:db8::/32).
	 * @return bool
	 */
	public static function is_ip_range( string $entry ): bool {
		$parts = explode( '/', $entry );
		if ( count( $parts ) > 2 || ! rest_is_ip_address( $parts[0] ) ) {
			return false;
		}

		if ( 1 === count( $parts ) ) {
			return true;
		}

		$max_bits = false === strpos( $parts[0], ':' ) ? 32 : 128;

		return 1 === preg_match( '/^\d{1,3}$/', $parts[1] ) && (int) $parts[1] <= $max_bits;
	}

	/**
	 * Whether a CIDR range is broader than /8 (IPv4) or /32 (IPv6).
	 *
	 * @param string $entry IP address or CIDR range (see is_ip_range()).
	 * @return bool
	 */
	public static function is_too_broad_range( string $entry ): bool {
		$parts = explode( '/', $entry );
		if ( 2 !== count( $parts ) ) {
			return false;
		}

		$min_prefix = false === strpos( $parts[0], ':' ) ? 8 : 32;

		return (int) $parts[1] < $min_prefix;
	}

	/**
	 * Gets the visitor's country code from a header set by a trusted proxy.
	 *
	 * Visitors can send any header they like, so country headers are only used
	 * when the request actually came through the proxy that sets them, judged
	 * with the same trusted-proxy list as the visitor IP (User::get_ip()):
	 * - `CF-IPCountry` when the connection comes from a Cloudflare IP address
	 *   or a configured proxy (the "Trusted Proxy IPs" setting or the
	 *   `zerospam_trusted_proxies` filter).
	 * - `X-Forwarded-Country` (Cloudways) only from a configured proxy, never
	 *   from Cloudflare, which passes the visitor's own header through.
	 * Sites that restore the visitor's IP at the web server (so the proxy's IP
	 * isn't visible) and only accept traffic through the proxy can opt in with
	 * the `zerospam_trust_country_headers` filter.
	 *
	 * @return string|false Two-character country code or false.
	 */
	public static function get_proxy_country_code() {
		$remote_addr = User::get_remote_addr();

		/**
		 * Filters whether country headers are trusted regardless of where the
		 * request came from. Only enable this when every request reaches the
		 * site through a proxy that overwrites these headers.
		 *
		 * @param bool $trust Whether to trust country headers. Default false.
		 */
		$trust_headers = (bool) apply_filters( 'zerospam_trust_country_headers', false );

		$from_configured_proxy = $trust_headers || ( '' !== $remote_addr && User::is_configured_proxy( $remote_addr ) );
		$from_cloudflare       = '' !== $remote_addr && User::is_cloudflare_ip( $remote_addr );

		$country = false;

		if ( ( $from_configured_proxy || $from_cloudflare ) && ! empty( $_SERVER['HTTP_CF_IPCOUNTRY'] ) ) {
			$country = sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_IPCOUNTRY'] ) );
		}

		if ( ! $country && $from_configured_proxy && ! empty( $_SERVER['HTTP_X_FORWARDED_COUNTRY'] ) ) {
			$country = sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_COUNTRY'] ) );
		}

		if ( ! $country ) {
			return false;
		}

		$country = strtoupper( $country );

		return preg_match( '/^[A-Z0-9]{2}$/', $country ) ? $country : false;
	}

	/**
	 * Get an IP address geolocation information.
	 *
	 * @param string $ip IP address to lookup.
	 * @return boolean|array False if geolocation is unavailable or array of location information.
	 */
	public static function geolocation( $ip ) {
		// Check for cached geolocation data (1 week cache).
		$cache_key = 'zerospam_geo_' . md5( $ip );
		$cached    = get_transient( $cache_key );
		if ( false !== $cached ) {
			return self::add_proxy_country( $cached );
		}

		// The standardized location array that will be returned.
		$location_details = array(
			'type'           => false,
			'hostname'       => false,
			'timezone'       => false,
			'organization'   => false,
			'continent_code' => false,
			'continent_name' => false,
			'country_code'   => false,
			'country_name'   => false,
			'zip'            => false,
			'region_code'    => false,
			'region_name'    => false,
			'city'           => false,
			'latitude'       => false,
			'longitude'      => false,
		);

		// 1. The country code set by a trusted proxy is added after caching
		// (see add_proxy_country()), since it comes from the request, not the IP.

		// 2. Query the ipstack API.
		$ipstack_location = \ZeroSpam\Modules\ipstack::get_geolocation( $ip );
		if ( ! empty( $ipstack_location ) ) {
			// ipstack API key provided, process the response.
			if ( ! empty( $ipstack_location['error'] ) ) {
				// ipstack returned an error, log it for future reference.
				self::log( wp_json_encode( $ipstack_location['error'] ) );
			} else {
				// Add available location info to the standardized array.
				if ( ! empty( $ipstack_location['type'] ) ) {
					$location_details['type'] = $ipstack_location['type'];
				}

				if ( ! empty( $ipstack_location['continent_code'] ) ) {
					$location_details['continent_code'] = $ipstack_location['continent_code'];
				}

				if ( ! empty( $ipstack_location['continent_name'] ) ) {
					$location_details['continent_name'] = $ipstack_location['continent_name'];
				}

				if ( ! empty( $ipstack_location['country_code'] ) ) {
					$location_details['country_code'] = $ipstack_location['country_code'];
				}

				if ( ! empty( $ipstack_location['country_name'] ) ) {
					$location_details['country_name'] = $ipstack_location['country_name'];
				}

				if ( ! empty( $ipstack_location['region_code'] ) ) {
					$location_details['region_code'] = $ipstack_location['region_code'];
				}

				if ( ! empty( $ipstack_location['region_name'] ) ) {
					$location_details['region_name'] = $ipstack_location['region_name'];
				}

				if ( ! empty( $ipstack_location['city'] ) ) {
					$location_details['city'] = $ipstack_location['city'];
				}

				if ( ! empty( $ipstack_location['zip'] ) ) {
					$location_details['zip'] = $ipstack_location['zip'];
				}

				if ( ! empty( $ipstack_location['latitude'] ) ) {
					$location_details['latitude'] = $ipstack_location['latitude'];
				}

				if ( ! empty( $ipstack_location['longitude'] ) ) {
					$location_details['longitude'] = $ipstack_location['longitude'];
				}
			}
		}
		// 2. Query ipbase. The filter's first argument is the IP (historical); a
		// callback that returns anything but an array leaves the details as they are.
		$filtered = apply_filters( 'zero_spam_ip_address_details', $ip, $location_details );
		if ( is_array( $filtered ) ) {
			$location_details = $filtered;
		}

		// 3. Query the IPinfo API.
		$ipinfo_location = ZeroSpam\Modules\IPinfoModule::get_geolocation( $ip );
		if ( ! empty( $ipinfo_location ) ) {
			// IPinfo token provided, process the response.
			// Add available location info to the standardized array.
			if ( ! empty( $ipinfo_location['hostname'] ) ) {
				$location_details['hostname'] = $ipinfo_location['hostname'];
			}

			if ( ! empty( $ipinfo_location['city'] ) ) {
				$location_details['city'] = $ipinfo_location['city'];
			}

			if ( ! empty( $ipinfo_location['region'] ) ) {
				$location_details['region_name'] = $ipinfo_location['region'];
			}

			if ( ! empty( $ipinfo_location['country'] ) ) {
				$location_details['country_code'] = $ipinfo_location['country'];
			}

			if ( ! empty( $ipinfo_location['org'] ) ) {
				$location_details['organization'] = $ipinfo_location['org'];
			}

			if ( ! empty( $ipinfo_location['postal'] ) ) {
				$location_details['zip'] = $ipinfo_location['postal'];
			}

			if ( ! empty( $ipinfo_location['timezone'] ) ) {
				$location_details['timezone'] = $ipinfo_location['timezone'];
			}

			if ( ! empty( $ipinfo_location['country_name'] ) ) {
				$location_details['country_name'] = $ipinfo_location['country_name'];
			}

			if ( ! empty( $ipinfo_location['latitude'] ) ) {
				$location_details['latitude'] = $ipinfo_location['latitude'];
			}

			if ( ! empty( $ipinfo_location['longitude'] ) ) {
				$location_details['longitude'] = $ipinfo_location['longitude'];
			}
		}

		// Cache the result: a week when a provider answered, 15 minutes when
		// none did (a refused key, a timeout), so location rules apply again soon.
		$answered = array() !== array_filter( $location_details );
		set_transient( $cache_key, $location_details, $answered ? WEEK_IN_SECONDS : 15 * MINUTE_IN_SECONDS );

		return self::add_proxy_country( $location_details );
	}

	/**
	 * Adds the country code from a trusted proxy header when the geolocation
	 * APIs didn't provide one.
	 *
	 * @param array $location_details Location details.
	 * @return array
	 */
	private static function add_proxy_country( $location_details ) {
		if ( is_array( $location_details ) && empty( $location_details['country_code'] ) ) {
			$header_country = self::get_proxy_country_code();
			if ( $header_country ) {
				$location_details['country_code'] = $header_country;
			}
		}

		return $location_details;
	}
}
