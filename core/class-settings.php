<?php
/**
 * Settings class
 *
 * @package ZeroSpam
 */

namespace ZeroSpam\Core;

// Security Note: Blocks direct access to the plugin PHP files.
defined( 'ABSPATH' ) || die();

/**
 * Settings
 */
class Settings {

	/**
	 * Core settings registered before the `zerospam_settings` filter runs.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	public static $settings = array();

	/**
	 * Core setting sections.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	public static $sections = array();

	/**
	 * The registry without lists kept for the request, by blog ID.
	 *
	 * @var array<int, array{signature: string, settings: array<string, array<string, mixed>>}>
	 */
	private static array $without_lists = array();

	/**
	 * The lists' values (Settings_Schema::OWN_OPTIONS), read once per request
	 * and site, by key: blog id => key => signature and value.
	 *
	 * @var array<int, array<string, array{signature: string, value: mixed}>>
	 */
	private static array $lists = array();

	/**
	 * Returns the plugin setting sections
	 */
	public static function get_sections() {
		// Deprecated.
		self::$sections['general'] = array(
			'title' => __( 'General settings', 'zero-spam' ),
		);

		// Since v5.4.
		self::$sections['settings'] = array(
			'title' => __( 'Settings', 'zero-spam' ),
		);

		return apply_filters( 'zerospam_setting_sections', self::$sections );
	}

	/**
	 * Validates that a setting definition contains all required keys.
	 *
	 * Settings registered via the `zerospam_settings` filter must include
	 * `type` and `module` keys. Invalid settings are skipped to prevent
	 * PHP 8.x "Undefined array key" warnings.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $setting Setting definition array.
	 * @return bool True if the setting is valid, false otherwise.
	 */
	public static function is_valid_setting( $key, $setting ) {
		if ( ! is_array( $setting ) ) {
			return false;
		}

		$required = array( 'type', 'module' );
		$missing  = array();

		foreach ( $required as $field ) {
			if ( empty( $setting[ $field ] ) ) {
				$missing[] = $field;
			}
		}

		if ( $missing ) {
			if ( defined( 'ZEROSPAM_DEBUG' ) && ZEROSPAM_DEBUG ) {
				Utilities::log(
					sprintf(
						/* translators: 1: setting key, 2: comma-separated list of missing keys */
						'Zero Spam: setting "%1$s" skipped — missing required key(s): %2$s.',
						$key,
						implode( ', ', $missing )
					)
				);
			}

			return false;
		}

		return true;
	}

	/**
	 * Updates core disallowed words.
	 *
	 * @return bool Whether the recommended list was read and stored (since 6.0.0).
	 */
	public static function update_disallowed_words() {
		global $wp_filesystem;
		if ( empty( $wp_filesystem ) ) {
			require_once ABSPATH . '/wp-admin/includes/file.php';
			WP_Filesystem();
		}
		$text = $wp_filesystem->get_contents( ZEROSPAM_PATH . 'assets/blacklist.txt' );

		if ( ! $text ) {
			return false;
		}

		// Prevent autoloading large options.
		// See https://10up.github.io/Engineering-Best-Practices/php/#performance.
		update_option( 'disallowed_keys', $text, false );

		return true;
	}

	/**
	 * Replaces the blocked email domains with Zero Spam's recommended list.
	 *
	 * Writes only the `zerospam_blocked_email_domains` option (not autoloaded),
	 * as the REST action does. Before 6.0.0 it also rewrote the whole
	 * `zero-spam-settings` option with resolved values, which on a network
	 * turned every network default into a site override.
	 *
	 * @since 6.0.0 Writes the blocked email domains option only.
	 *
	 * @return bool Whether the recommended list was read and stored.
	 */
	public static function update_blocked_email_domains() {
		$domains = \ZeroSpam\Core\Utilities::blocked_email_domains();

		if ( ! $domains ) {
			return false;
		}

		// Prevent autoloading large options.
		// See https://10up.github.io/Engineering-Best-Practices/php/#performance.
		update_option( 'zerospam_blocked_email_domains', trim( implode( "\n", $domains ) ), false );

		return true;
	}

	/**
	 * Configures the plugin's recommended settings.
	 *
	 * @since 6.0.0 The `$skip_keys` parameter: settings left as they are, for
	 *              example those the network administrator has locked. A
	 *              value the site already stores for one is kept unchanged.
	 *
	 * @since 6.0.0 Only settings with a recommended value are written; every
	 *              other setting keeps what the site stores, and one the site
	 *              does not store stays unset. Before, every setting was stored
	 *              with its resolved value, which on a network site turned
	 *              network defaults (the IP Allowlist among them) into site
	 *              overrides.
	 *
	 * @param string[] $skip_keys Optional. Setting keys not to configure. Default none.
	 */
	public static function auto_configure( array $skip_keys = array() ) {
		$modules = self::get_settings_by_module();

		foreach ( $modules as $module => $setting ) {
			$stored               = get_option( "zero-spam-$module" );
			$recommended_settings = array();
			foreach ( $setting as $key => $args ) {
				// Skip action-type settings (buttons) that don't store values.
				if ( ! empty( $args['type'] ) && 'html' === $args['type'] ) {
					continue;
				}

				if ( in_array( $key, $skip_keys, true ) ) {
					if ( is_array( $stored ) && array_key_exists( $key, $stored ) ) {
						$recommended_settings[ $key ] = $stored[ $key ];
					}
					continue;
				}

				if ( isset( $args['recommended'] ) ) {
					$recommended_settings[ $key ] = $args['recommended'];
				} elseif ( is_array( $stored ) && array_key_exists( $key, $stored ) ) {
					// No recommendation: the site keeps its own value, and a setting it never stored keeps following its default (or the network's).
					$recommended_settings[ $key ] = $stored[ $key ];
				}
			}

			// Handle blocked_email_domains separately — uses standalone option.
			if ( isset( $recommended_settings['blocked_email_domains'] ) ) {
				$blocked_domains = $recommended_settings['blocked_email_domains'];
				if ( $blocked_domains && ! in_array( 'blocked_email_domains', $skip_keys, true ) ) {
					update_option( 'zerospam_blocked_email_domains', $blocked_domains, false );
				}
				unset( $recommended_settings['blocked_email_domains'] );
			}

			update_option( "zero-spam-$module", $recommended_settings );
		}

		update_option( 'zerospam_configured', 1 );

		// Ends a pending first-run setup, unless the setup applied them itself.
		\ZeroSpam\Core\Admin\Onboarding::settings_saved();
	}

	/**
	 * Returns settings by modules.
	 */
	public static function get_settings_by_module() {
		$settings = self::get_settings();
		$modules  = array();

		foreach ( $settings as $key => $setting ) {
			if ( ! self::is_valid_setting( $key, $setting ) ) {
				continue;
			}

			if ( ! array_key_exists( $setting['module'], $modules ) ) {
				$modules[ $setting['module'] ] = array(
					$key => $setting,
				);
			} else {
				$modules[ $setting['module'] ][ $key ] = $setting;
			}
		}

		return $modules;
	}

	/**
	 * Returns the plugin settings.
	 *
	 * Reading one setting uses the registry kept for the request
	 * (get_settings_without_lists()); only the whole registry and the blocked
	 * email domains read that list, which can be about 1.1 MB (since 6.0.1).
	 *
	 * @param string $key Setting key to retrieve.
	 */
	public static function get_settings( $key = false ) {
		if ( $key && ! isset( Settings_Schema::OWN_OPTIONS[ $key ] ) ) {
			$settings = self::get_settings_without_lists();

			return ! empty( $settings[ $key ]['value'] ) ? $settings[ $key ]['value'] : false;
		}

		if ( $key ) {
			// A list: the whole registry has to be built to resolve it, so keep
			// the answer for the request (a form may check several addresses, #404).
			$blog_id   = get_current_blog_id();
			$signature = self::filters_signature();

			if ( isset( self::$lists[ $blog_id ][ $key ] ) && $signature === self::$lists[ $blog_id ][ $key ]['signature'] ) {
				return self::$lists[ $blog_id ][ $key ]['value'];
			}

			$settings = self::build( true );
			$value    = ! empty( $settings[ $key ]['value'] ) ? $settings[ $key ]['value'] : false;

			self::$lists[ $blog_id ][ $key ] = array(
				'signature' => $signature,
				'value'     => $value,
			);

			return $value;
		}

		return self::build( true );
	}

	/**
	 * The settings registry without the value of the blocked email domains,
	 * built once per request.
	 *
	 * For whatever runs on every request and does not need that list; the
	 * entry has no `value`, on a network too. It is built
	 * again when a settings option changes (Settings_Schema::reset_cache()), on
	 * another site, and when filters_signature() changes.
	 *
	 * @since 6.0.1
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function get_settings_without_lists(): array {
		$blog_id   = get_current_blog_id();
		$signature = self::filters_signature();

		if ( isset( self::$without_lists[ $blog_id ] ) && $signature === self::$without_lists[ $blog_id ]['signature'] ) {
			return self::$without_lists[ $blog_id ]['settings'];
		}

		$settings = self::build( false );

		self::$without_lists[ $blog_id ] = array(
			'signature' => $signature,
			'settings'  => $settings,
		);

		return $settings;
	}

	/**
	 * Forgets the registry kept for the request.
	 *
	 * @since 6.0.1
	 */
	public static function reset_cache(): void {
		self::$without_lists = array();
		self::$lists         = array();
	}

	/**
	 * Identifies what a `zerospam_settings` filter's answer may depend on: the
	 * filters in place, the current user (the developer guide's example) and
	 * how far the request got (conditional tags work once the query has run).
	 */
	private static function filters_signature(): string {
		global $wp_filter;

		$signature = (int) did_action( 'wp_loaded' ) . (int) did_action( 'wp' ) . '.' . did_action( 'set_current_user' );
		$hook      = $wp_filter['zerospam_settings'] ?? null;

		if ( $hook instanceof \WP_Hook ) {
			foreach ( $hook->callbacks as $priority => $callbacks ) {
				$signature .= '|' . $priority . ':' . implode( ',', array_keys( $callbacks ) );
			}
		}

		return $signature;
	}

	/**
	 * Builds the settings registry.
	 *
	 * @param bool $with_lists Whether to read the blocked email domains.
	 * @return array<string, array<string, mixed>>
	 */
	private static function build( bool $with_lists ): array {
		$options = get_option( 'zero-spam-settings' );

		self::$settings['use_recommended_settings'] = array(
			'title'   => __( 'Use recommended settings', 'zero-spam' ),
			'desc'    => sprintf(
				wp_kses(
					/* translators: %s: url */
					__( 'Get maximum protection fast with one-click setup. Install and activate any <a href="%1$s" target="_blank" rel="noreferrer noopener">supported plugins</a> first. Every setting with a recommended value gets it; others keep theirs. Services that send data to another site, such as Stop Forum Spam and Usage Data Sharing, are left as they are.', 'zero-spam' ),
					array(
						'a' => array(
							'href'   => array(),
							'rel'    => array(),
							'target' => array(),
						),
					)
				),
				'https://github.com/Highfivery/zero-spam-for-wordpress/wiki/FAQ#what-plugins-are-supported-by-zero-spam-for-wordpress'
			),
			'module'  => 'settings',
			'section' => 'general',
			'type'    => 'html',
			'html'    => '', // Generated dynamically during render to avoid early nonce calls.
		);

		self::$settings['share_data'] = array(
			'title'   => __( 'Usage Data Sharing', 'zero-spam' ),
			'desc'    => __( 'Off unless you turn it on. When on, each blocked attempt is sent to zerospam.org to help block the same spammers on other sites: the visitor\'s IP address, any email address and name they entered, the reason it was blocked, and your site\'s address, name, tagline, administrator email, language and versions.', 'zero-spam' ),
			'module'  => 'settings',
			'section' => 'general',
			'type'    => 'checkbox',
			'options' => array(
				'enabled' => false,
			),
			'value'   => ! empty( $options['share_data'] ) ? $options['share_data'] : false,
			// No 'recommended' value: sending data to zerospam.org needs the site owner's own yes (WordPress.org guideline 7).
		);

		// On unless stored: a settings form stores an unticked checkbox as false, which turns it off.
		self::$settings['show_news'] = array(
			'title'       => __( 'Zero Spam news', 'zero-spam' ),
			'desc'        => __( 'Shows the latest articles and security notices from zerospam.org in the Zero Spam admin. Your site only downloads the public news feed; no site data is sent.', 'zero-spam' ),
			'module'      => 'settings',
			'section'     => 'general',
			'type'        => 'checkbox',
			'options'     => array(
				'enabled' => __( 'Show Zero Spam news and security notices in the admin.', 'zero-spam' ),
			),
			'value'       => is_array( $options ) && array_key_exists( 'show_news', $options ) ? $options['show_news'] : 'enabled',
			'default'     => 'enabled',
			'recommended' => 'enabled',
		);

		// wp_roles() initializes the roles global when needed.
		$roles       = wp_roles()->roles;
		$roles_array = array();

		foreach ( $roles as $role => $data ) {
			$roles_array[ $role ] = $data['name'];
		}

		self::$settings['widget_enabled'] = array(
			'title'       => __( 'Dashboard widget', 'zero-spam' ),
			'section'     => 'general',
			'module'      => 'settings',
			'type'        => 'checkbox',
			'options'     => array(
				'enabled' => __( 'Display the Zero Spam overview widget on the WordPress dashboard.', 'zero-spam' ),
			),
			'desc'        => __( 'Show the Zero Spam overview widget on the WordPress dashboard.', 'zero-spam' ),
			'value'       => ! empty( $options['widget_enabled'] ) ? $options['widget_enabled'] : false,
			'recommended' => 'enabled',
		);

		self::$settings['widget_visibility'] = array(
			'title'       => __( 'Dashboard widget visibility', 'zero-spam' ),
			'section'     => 'general',
			'module'      => 'settings',
			'type'        => 'select',
			'desc'        => __( 'Choose which user roles can see the dashboard widget. Only applies when the widget is enabled.', 'zero-spam' ),
			'options'     => $roles_array,
			'value'       => isset( $options['widget_visibility'] ) ? $options['widget_visibility'] : false,
			'recommended' => array( 'administrator' ),
			'multiple'    => true,
		);

		self::$settings['block_handler'] = array(
			'title'       => __( 'IP block handler', 'zero-spam' ),
			'desc'        => __( 'What happens when we block someone from visiting your site.', 'zero-spam' ),
			'section'     => 'general',
			'module'      => 'settings',
			'type'        => 'radio',
			'options'     => array(
				'redirect' => __( 'Send them to another website', 'zero-spam' ),
				'403'      => __( 'Show them an error message', 'zero-spam' ),
			),
			'value'       => ! empty( $options['block_handler'] ) ? $options['block_handler'] : 403,
			'recommended' => 403,
		);

		self::$settings['block_method'] = array(
			'title'       => __( 'IP block method', 'zero-spam' ),
			'desc'        => is_multisite() && ! is_main_site()
				? __( 'How the plugin blocks bad visitors. PHP is safer and recommended. On a network only the main site writes .htaccess, so this site blocks in PHP whichever you choose.', 'zero-spam' )
				: __( 'How the plugin blocks bad visitors. PHP is safer and recommended.', 'zero-spam' ),
			'section'     => 'general',
			'module'      => 'settings',
			'type'        => 'radio',
			'options'     => array(
				'htaccess_legacy' => __( '.htaccess (Apache servers < 2.4)', 'zero-spam' ),
				'htaccess_modern' => __( '.htaccess (Apache servers >= 2.4)', 'zero-spam' ),
				'php'             => __( 'PHP (Recommended)', 'zero-spam' ),
			),
			'value'       => ! empty( $options['block_method'] ) ? $options['block_method'] : 'php',
			'recommended' => 'php',
		);

		$message = __( 'Your IP address has been blocked due to detected spam/malicious activity.', 'zero-spam' );

		self::$settings['blocked_message'] = array(
			'title'       => __( 'Blocked message', 'zero-spam' ),
			'desc'        => __( 'The message blocked visitors see if you chose "Show them an error message" above.', 'zero-spam' ),
			'section'     => 'general',
			'module'      => 'settings',
			'type'        => 'text',
			'field_class' => 'large-text',
			'placeholder' => $message,
			'value'       => ! empty( $options['blocked_message'] ) ? $options['blocked_message'] : $message,
			'recommended' => $message,
		);

		self::$settings['blocked_redirect_url'] = array(
			'title'       => __( 'Blocked users redirect', 'zero-spam' ),
			'desc'        => __( 'The website address to send blocked visitors to if you chose "Send them to another website" above.', 'zero-spam' ),
			'section'     => 'general',
			'module'      => 'settings',
			'type'        => 'url',
			'field_class' => 'regular-text',
			'placeholder' => 'https://wordpress.org/plugins/zero-spam/',
			'value'       => ! empty( $options['blocked_redirect_url'] ) ? $options['blocked_redirect_url'] : 'https://wordpress.org/plugins/zero-spam/',
			'recommended' => 'https://wordpress.org/plugins/zero-spam/',
		);

		self::$settings['log_blocked_ips'] = array(
			'title'       => __( 'Log blocked IPs', 'zero-spam' ),
			'section'     => 'general',
			'module'      => 'settings',
			'type'        => 'checkbox',
			'desc'        => __( 'Keep a record of everyone we block. Turn off if you have a busy website to save database space.', 'zero-spam' ),
			'options'     => array(
				'enabled' => false,
			),
			'value'       => ! empty( $options['log_blocked_ips'] ) ? $options['log_blocked_ips'] : false,
			'recommended' => 'enabled',
		);

		self::$settings['max_logs'] = array(
			'title'       => __( 'Maximum log entries', 'zero-spam' ),
			'desc'        => __( 'How many blocked visitor records to keep. When this number is reached, the oldest records get deleted automatically.', 'zero-spam' ),
			'section'     => 'general',
			'module'      => 'settings',
			'type'        => 'number',
			'field_class' => 'small-text',
			'placeholder' => 10000,
			'value'       => ! empty( $options['max_logs'] ) ? $options['max_logs'] : 10000,
			'recommended' => 10000,
		);

		self::$settings['ip_whitelist'] = array(
			'title'       => __( 'IP Allowlist', 'zero-spam' ),
			'desc'        => __( 'IP addresses that should never be blocked, one per line. Recommended: your office\'s fixed address, if it has one.', 'zero-spam' ),
			'section'     => 'general',
			'module'      => 'settings',
			'type'        => 'textarea',
			'field_class' => 'regular-text code',
			'placeholder' => '',
			'value'       => ! empty( $options['ip_whitelist'] ) ? trim( $options['ip_whitelist'] ) : false,
		);

		self::$settings['trusted_proxies'] = array(
			'title'       => __( 'Trusted proxy IPs', 'zero-spam' ),
			'desc'        => __( 'If your site sits behind a CDN, load balancer or reverse proxy (for example Sucuri or a Kubernetes ingress), list its IP addresses or ranges here, one per line, e.g. 203.0.113.5 or 203.0.113.0/24. Zero Spam will then read the real visitor address that the proxy forwards, so the proxy must send it in an X-Forwarded-For or X-Real-IP header. If your proxy sits behind Cloudflare, it must also pass on Cloudflare\'s CF-Connecting-IP header. List internal hops between the proxy and your site too, such as a load balancer on 10.0.0.0/8. Cloudflare is recognised automatically. Leave empty if your site is not behind a proxy, or if your host already gives your site each visitor\'s own address, as Hostinger does with its CDN.', 'zero-spam' ),
			'section'     => 'general',
			'module'      => 'settings',
			'type'        => 'textarea',
			'field_class' => 'regular-text code',
			'placeholder' => '',
			'value'       => ! empty( $options['trusted_proxies'] ) && is_string( $options['trusted_proxies'] ) ? trim( $options['trusted_proxies'] ) : false,
		);

		self::$settings['blocked_email_domains'] = array(
			'title'       => __( 'Blocked email domains', 'zero-spam' ),
			'desc'        => __( 'Block email addresses from these domains (like "spam.com"). Put one per line.', 'zero-spam' ),
			'section'     => 'general',
			'module'      => 'settings',
			'type'        => 'textarea',
			'field_class' => 'regular-text code',
			'placeholder' => '',
		);

		if ( $with_lists ) {
			self::$settings['blocked_email_domains']['value'] = get_option( 'zerospam_blocked_email_domains', ! empty( $options['blocked_email_domains'] ) ? trim( $options['blocked_email_domains'] ) : false );
		}

		self::$settings['update_blocked_email_domains'] = array(
			'title'   => __( 'Use blocked email domains recommendation', 'zero-spam' ),
			'desc'    => sprintf(
				wp_kses(
					__( '<strong>WARNING:</strong> This will override all existing blocked email domains with Zero Spam\'s recommended domains.', 'zero-spam' ),
					array(
						'strong' => array(),
					)
				)
			),
			'section' => 'general',
			'module'  => 'settings',
			'type'    => 'html',
			'html'    => '', // Generated dynamically during render to avoid early nonce calls.
		);

		self::$settings['regenerate_honeypot'] = array(
			'title'   => __( 'Regenerate honeypot ID', 'zero-spam' ),
			'desc'    => sprintf(
				wp_kses(
					/* translators: %s: url */
					__( 'Helpful if spam is getting through. Current honeypot ID: <code>%s</code>', 'zero-spam' ),
					array(
						'code' => array(),
					)
				),
				\ZeroSpam\Core\Utilities::get_honeypot()
			),
			'section' => 'general',
			'module'  => 'settings',
			'type'    => 'html',
			'html'    => '', // Generated dynamically during render.
		);

		self::$settings['allowed_words'] = array(
			'title'       => __( 'Allowed words', 'zero-spam' ),
			'desc'        => __( 'Sometimes a word in the spam list accidentally matches part of your name, email, or website. Add those words here (one per line) so they won\'t be treated as spam. For example, if your email contains "ugg" and it keeps getting blocked, add "ugg" here to fix it.', 'zero-spam' ),
			'section'     => 'general',
			'module'      => 'settings',
			'type'        => 'textarea',
			'field_class' => 'regular-text code',
			'placeholder' => '',
			'value'       => ! empty( $options['allowed_words'] ) ? trim( $options['allowed_words'] ) : false,
		);

		self::$settings['disallowed_min_length'] = array(
			'title'       => __( 'Minimum disallowed word length', 'zero-spam' ),
			'desc'        => __( 'Only check spam words that are at least this many characters long. Very short words (like 3-4 characters) can accidentally match normal text and cause false alarms. Set to 0 to check all words. We recommend 4 or 5 if you\'re seeing false positives.', 'zero-spam' ),
			'section'     => 'general',
			'module'      => 'settings',
			'type'        => 'number',
			'field_class' => 'small-text',
			'placeholder' => 0,
			'value'       => isset( $options['disallowed_min_length'] ) ? absint( $options['disallowed_min_length'] ) : 0,
		);

		self::$settings['update_disallowed_words'] = array(
			'title'   => __( 'Override &amp; update core disallowed words', 'zero-spam' ),
			'desc'    => __( 'Update WP core\'s disallowed words option with <a href="https://github.com/splorp/wordpress-comment-blacklist/" target="_blank" rel="noreferrer noopener">splorp\'s Comment Blacklist for WordPress</a>. <strong>WARNING:</strong> This will override any existing words.', 'zero-spam' ),
			'section' => 'general',
			'module'  => 'settings',
			'type'    => 'html',
			'html'    => '', // Generated dynamically during render.
		);

		self::$settings['rescue_mode'] = array(
			'title'   => __( 'Rescue Mode', 'zero-spam' ),
			'section' => 'general',
			'module'  => 'settings',
			'type'    => 'html',
			'html'    => self::rescue_mode_status( defined( 'ZEROSPAM_RESCUE_KEY' ) ),
			'desc'    => __( 'Locked out? Blocked visitors who administer the site can ask for an emailed rescue link from the blocked page; it lets their browser in for one hour. You can also define ZEROSPAM_RESCUE_KEY in wp-config.php and visit any page with ?zerospam_rescue={KEY} appended; checks stay bypassed in that browser for one hour, long enough to log in.', 'zero-spam' ),
			'value'   => false,
		);

		$settings = apply_filters( 'zerospam_settings', self::$settings );

		// Ensure every setting has a section fallback.
		foreach ( $settings as $setting_key => &$s ) {
			if ( is_array( $s ) && empty( $s['section'] ) ) {
				$s['section'] = 'general';
			}
		}
		unset( $s );

		return $settings;
	}

	/**
	 * Status line of the Rescue Mode card.
	 *
	 * @since 5.7.14
	 *
	 * @param bool $key_defined Whether ZEROSPAM_RESCUE_KEY is defined.
	 * @return string HTML.
	 */
	private static function rescue_mode_status( bool $key_defined ): string {
		if ( $key_defined ) {
			return '<span style="color: green; font-weight: bold;">' . esc_html__( 'Active', 'zero-spam' ) . '</span> <span class="description">(' . esc_html__( 'Key defined in wp-config.php', 'zero-spam' ) . ')</span>';
		}

		return '<span style="color: #b32d2e;">' . esc_html__( 'Rescue key not set — the emailed rescue link still works. Define ZEROSPAM_RESCUE_KEY in wp-config.php for an always-on key.', 'zero-spam' ) . '</span>';
	}
}
