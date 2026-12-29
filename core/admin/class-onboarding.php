<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- includes/class-autoloader.php maps Onboarding to this file name.
/**
 * First-run setup and the "What's new in 6.0" panel: when each is shown.
 *
 * @package ZeroSpam
 */

declare( strict_types=1 );

namespace ZeroSpam\Core\Admin;

use ZeroSpam\Core\Admin_Safe_IPs;
use ZeroSpam\Core\Settings;
use ZeroSpam\Core\Settings_Schema;
use ZeroSpam\Core\User;
use ZeroSpam\Includes\Migrations;
use ZeroSpam\Includes\Network_Report;
use ZeroSpam\Includes\Network_Settings;
use ZeroSpam\Includes\Network_Settings_Manager;
use ZeroSpam\Includes\Rest\Protection_Controller;
use ZeroSpam\Modules\Security\Security;

// Security Note: Blocks direct access to the plugin PHP files.
defined( 'ABSPATH' ) || die();

/**
 * First-run setup, and the recommended settings where nobody sees the setup.
 *
 * Two site flags for the 6.0 admin:
 *
 * - `zerospam_onboarding` = `pending`: a fresh install whose administrator
 *   has not been through first-run setup yet. Set by the activation hook
 *   only when the site has no Zero Spam settings and the plugin was
 *   activated on its own (not network-wide, not in a bulk activation).
 *   The Overview shows the setup instead while it is set; finishing or
 *   skipping the setup removes it (`zero-spam/v1/ui/onboarding`).
 *   Activated in bulk or network-wide, the same option holds
 *   `recommended` or `recommended-network` until the next page load,
 *   when apply_recommended() turns the recommended checks on.
 * - `zerospam_whats_new` = `6.0.0`: a site upgraded from 5.x, set by the
 *   `v6_whats_new` migration. The Overview then shows the "What's new in
 *   6.0" tile to each administrator until they dismiss it (the per-user
 *   `whats_new_seen` preference, ui/prefs).
 *
 * The setup is about the site, not the user: whether the site is already
 * configured (`zerospam_configured`, or stored core settings) decides what
 * Skip and the first step do, and each administrator's step is kept per
 * site (`zerospam_onboarding_steps`, user ID => step). Saving settings
 * outside the setup (the Settings screens, REST, WP-CLI, autoconfigure)
 * marks the site configured and ends a pending setup; the setup's own
 * requests carry the `X-ZeroSpam-Setup` header so they do not.
 *
 * Neither shows anything outside Zero Spam's own screens. A site nobody has
 * set up gets a notice on the Dashboard and Plugins screens (Setup_Notice).
 *
 * @since 6.0.0
 */
final class Onboarding {

	/**
	 * Site option flagging a fresh install for first-run setup.
	 *
	 * @var string
	 */
	const OPTION = 'zerospam_onboarding';

	/**
	 * Value of OPTION while the setup has not been finished or skipped.
	 *
	 * @var string
	 */
	const PENDING = 'pending';

	/**
	 * Value of OPTION after a bulk activation: the next page load applies
	 * the recommended settings to this site.
	 *
	 * @since 6.1.0
	 *
	 * @var string
	 */
	const RECOMMENDED = 'recommended';

	/**
	 * Value of OPTION while the recommended settings are being stored: a
	 * request that finds it, and no other running, finishes the work.
	 *
	 * @since 6.1.0
	 *
	 * @var string
	 */
	const RECOMMENDED_STARTED = 'recommended-started';

	/**
	 * Value of OPTION after a network activation (on the site it ran on):
	 * the next page load there stores the recommended network defaults.
	 *
	 * @since 6.1.0
	 *
	 * @var string
	 */
	const RECOMMENDED_NETWORK = 'recommended-network';

	/**
	 * Site option naming the release whose "What's new" panel to show.
	 *
	 * @var string
	 */
	const WHATS_NEW_OPTION = 'zerospam_whats_new';

	/**
	 * The release the "What's new" panel describes.
	 *
	 * @var string
	 */
	const WHATS_NEW_VERSION = '6.0.0';

	/**
	 * Site option holding each administrator's setup step on this site
	 * (user ID => step 1–4). Not autoloaded; removed when the setup ends.
	 *
	 * @var string
	 */
	const STEPS_OPTION = 'zerospam_onboarding_steps';

	/**
	 * Most administrators whose step is kept.
	 *
	 * @var int
	 */
	const MAX_STEPS = 50;

	/**
	 * Request header the setup's own writes carry.
	 *
	 * @var string
	 */
	const SETUP_HEADER = 'HTTP_X_ZEROSPAM_SETUP';

	/**
	 * Site option held while one request applies the recommended settings.
	 *
	 * @since 6.1.0
	 *
	 * @var string
	 */
	const LOCK_OPTION = 'zerospam_onboarding_lock';

	/**
	 * Recommended switches that are left for the owner to turn on: both send
	 * visitors' addresses to another service, and both need a key first.
	 *
	 * @since 6.1.0
	 *
	 * @var string[]
	 */
	const NEEDS_OWNER = array( 'zerospam', 'project_honeypot' );

	/**
	 * Sections of Protection_Controller::SWITCHES that check no visitor.
	 *
	 * @since 6.1.1
	 *
	 * @var string[]
	 */
	const NOT_CHECKS = array( 'security', 'api-monitoring', 'debug' );

	/**
	 * Activation: flags a fresh install for first-run setup, or for the
	 * recommended settings.
	 *
	 * The setup is only for a plugin activated on this site alone. A network
	 * activation covers sites nobody is looking at, and a bulk activation
	 * leaves the administrator on the Plugins screen with other plugins to
	 * set up, so those get the recommended settings on the next page load
	 * (before 6.1.0 their checks stayed off). Never when Zero Spam settings
	 * are stored already, on this site or, for a network activation, on the
	 * network or any of its sites: what runs today stays as it is.
	 *
	 * @since 6.1.0 Flags bulk and network activations for the recommended settings.
	 *
	 * @param bool $network_wide Whether the plugin is being network activated.
	 */
	public static function on_activation( bool $network_wide ): void {
		if ( $network_wide ) {
			if ( is_multisite() && self::is_unused_network() ) {
				update_option( self::OPTION, self::RECOMMENDED_NETWORK, true );
			}
			return;
		}

		if ( false !== get_option( 'zero-spam-settings' ) ) {
			return;
		}

		if ( ! self::is_bulk_activation() ) {
			update_option( self::OPTION, self::PENDING, true );
		} elseif ( ! self::is_configured() && ! self::sites_have_settings( array( get_current_blog_id() ) ) ) {
			update_option( self::OPTION, self::RECOMMENDED, true );
		}
	}

	/**
	 * Applies the recommended settings a bulk or network activation left to
	 * the next page load (`init`): only then are every module's settings
	 * registered, those of plugins activated in the same request included.
	 *
	 * They are the settings "Skip setup" applies, without NEEDS_OWNER: none
	 * of them sends visitor data to another service (WordPress.org
	 * guideline 7). One request does it; the flag goes once they are stored.
	 *
	 * @since 6.1.0
	 */
	public static function apply_recommended(): void {
		if ( ! in_array( get_option( self::OPTION ), array( self::RECOMMENDED, self::RECOMMENDED_STARTED, self::RECOMMENDED_NETWORK ), true ) || ! Migrations::acquire_lock( self::LOCK_OPTION ) ) {
			return;
		}

		try {
			self::forget_cached_options();

			$flag = get_option( self::OPTION );
			$done = false;

			if ( self::RECOMMENDED === $flag || self::RECOMMENDED_STARTED === $flag ) {
				// auto_configure() sets zerospam_configured last: without it, a started run did not finish.
				if ( self::RECOMMENDED_STARTED === $flag ? ! get_option( 'zerospam_configured' ) : ! self::is_configured() ) {
					update_option( self::OPTION, self::RECOMMENDED_STARTED, true );
					self::turn_on_recommended();
				}
				$done = self::is_configured();
			} elseif ( self::RECOMMENDED_NETWORK === $flag ) {
				$done = ! is_multisite() || self::network_has_settings() || self::recommend_to_network();
			}

			if ( $done ) {
				delete_option( self::OPTION );
			}
		} finally {
			delete_option( self::LOCK_OPTION );
		}
	}

	/**
	 * Stores the recommended settings on this site, without NEEDS_OWNER.
	 * What the network has set, locked or not, stays the network's.
	 *
	 * @since 6.1.1
	 */
	public static function turn_on_recommended(): void {
		Settings::auto_configure( array_merge( self::NEEDS_OWNER, self::network_keys() ) );
	}

	/**
	 * Whether nobody has set this site up and none of its checks is on, so
	 * the recommended ones can be offered (Setup_Notice): a site activated in
	 * bulk or for the whole network before 6.1.0, or one whose first-run
	 * setup was never finished. Not when settings are stored here (what is
	 * off is then the owner's choice), when a check is on through the
	 * network's defaults, or when the network decides every check itself.
	 *
	 * @since 6.1.1
	 */
	public static function needs_setup(): bool {
		if ( self::is_configured() || in_array( get_option( self::OPTION ), array( self::RECOMMENDED, self::RECOMMENDED_STARTED, self::RECOMMENDED_NETWORK ), true ) ) {
			return false;
		}

		$settings = Settings::get_settings_without_lists();
		$offered  = false;

		foreach ( array_diff_key( Protection_Controller::SWITCHES, array_flip( self::NOT_CHECKS ) ) as $switches ) {
			foreach ( $switches as $key ) {
				if ( ! isset( $settings[ $key ] ) || Settings_Schema::is_default_on( $settings[ $key ] ) ) {
					continue;
				}

				if ( 'enabled' === ( $settings[ $key ]['value'] ?? null ) ) {
					return false;
				}

				$offered = $offered || ( 'enabled' === ( $settings[ $key ]['recommended'] ?? null ) && ! in_array( $key, array_merge( self::NEEDS_OWNER, self::network_keys() ), true ) );
			}
		}

		// Last, because it costs a query: 5.x could store a module's settings without the flag.
		return $offered && ! self::sites_have_settings( array( get_current_blog_id() ) );
	}

	/**
	 * Whether the recommended checks can be offered for the whole network:
	 * neither it nor any of its sites has Zero Spam settings (the rule a
	 * network activation follows).
	 *
	 * @since 6.1.1
	 */
	public static function network_needs_setup(): bool {
		return is_multisite() && self::RECOMMENDED_NETWORK !== get_option( self::OPTION ) && self::is_unused_network();
	}

	/**
	 * Turns the recommended checks on for this site because an administrator
	 * asked, unless it was set up meanwhile.
	 *
	 * @since 6.1.1
	 *
	 * @return string `on`, `already` (nothing changed) or `failed`.
	 */
	public static function turn_on_for_site(): string {
		return self::turn_on_locked(
			static function (): string {
				if ( ! self::needs_setup() ) {
					return 'already';
				}
				self::turn_on_recommended();

				return self::is_configured() ? 'on' : 'failed';
			}
		);
	}

	/**
	 * Turns the recommended checks on as defaults for every site because a
	 * network administrator asked, unless the network is in use already.
	 *
	 * @since 6.1.1
	 *
	 * @return string `on`, `already` (nothing changed) or `failed`.
	 */
	public static function turn_on_for_network(): string {
		return self::turn_on_locked(
			static function (): string {
				if ( ! self::network_needs_setup() ) {
					return 'already';
				}

				return self::recommend_to_network( get_current_user_id() ) ? 'on' : 'failed';
			}
		);
	}

	/**
	 * Runs one of the two above, one request at a time and with fresh options.
	 *
	 * @param callable $work Returns the result.
	 * @return string The result; `failed` while another request holds the lock.
	 */
	private static function turn_on_locked( callable $work ): string {
		if ( ! Migrations::acquire_lock( self::LOCK_OPTION ) ) {
			return 'failed';
		}

		try {
			self::forget_cached_options();

			return $work();
		} finally {
			delete_option( self::LOCK_OPTION );
		}
	}

	/**
	 * Another request may have set the site or network up since this one read
	 * its options.
	 */
	private static function forget_cached_options(): void {
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( self::OPTION, 'options' );
		wp_cache_delete( get_current_network_id() . ':' . Network_Settings::META_KEY, 'site-options' );
		wp_cache_delete( get_current_network_id() . ':notoptions', 'site-options' );
	}

	/**
	 * Keys of the settings the network has set, locked or not.
	 *
	 * @return string[]
	 */
	private static function network_keys(): array {
		return array_map( 'strval', array_keys( Network_Settings::cached_without_lists()['settings'] ) );
	}

	/**
	 * Whether the network administrator has stored any network setting (also
	 * in the 5.x option, which a migration merges after the activation).
	 */
	public static function network_has_settings(): bool {
		$store = Settings_Schema::normalize_network_store( get_site_option( Network_Settings::META_KEY, array() ) );

		return ! empty( $store['settings'] ) || ! empty( get_site_option( Migrations::LEGACY_NETWORK_OPTION ) );
	}

	/**
	 * Whether neither the network nor any of its sites has Zero Spam
	 * settings. A network with more sites than Network_Report reads counts
	 * as used: its sites cannot all be checked.
	 */
	private static function is_unused_network(): bool {
		if ( self::network_has_settings() ) {
			return false;
		}

		// Archived and other inactive sites too: they follow the network when they return.
		$sites = array_map(
			'intval',
			get_sites(
				array(
					'fields'     => 'ids',
					'network_id' => get_current_network_id(),
					'number'     => Network_Report::MAX_SITES + 1,
				)
			)
		);

		return count( $sites ) <= Network_Report::MAX_SITES && ! self::sites_have_settings( $sites );
	}

	/**
	 * Whether any of the sites stores a Zero Spam setting of its own. The
	 * switches the migrations write down as on by themselves on a single site
	 * (Migrations::security_switches() and uninstall_flag()) are nobody's
	 * choice. Sites that cannot be read count as set up.
	 *
	 * @param int[] $sites Blog IDs.
	 */
	private static function sites_have_settings( array $sites ): bool {
		global $wpdb;

		foreach ( array_chunk( $sites, Network_Report::CHUNK ) as $chunk ) {
			$settings = Network_Report::stored_settings( $chunk );
			if ( '' !== $wpdb->last_error ) {
				return true;
			}

			foreach ( $settings as $stored ) {
				foreach ( array_merge( Security::DEFAULT_ON, array( 'delete_data_on_uninstall' ) ) as $key ) {
					if ( 'enabled' === ( $stored[ $key ] ?? null ) ) {
						unset( $stored[ $key ] );
					}
				}
				if ( $stored ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Stores the recommended switches as network defaults, not locked: every
	 * site without its own value follows them, sites added later included,
	 * and the network administrator changes them in one place. Only
	 * switches: the other settings' own defaults are the recommended values,
	 * and a message stored here would reach every site in one language. The
	 * dashboard widget stays each site's choice.
	 *
	 * Added as a new option in one write, so no site's administrator gets
	 * the "network settings changed" email, and recorded once in the audit
	 * log. After an activation the entry is automatic: the visitor whose
	 * request this is changed nothing.
	 *
	 * @param int $user_id The network administrator who asked for it, or 0 after an activation.
	 * @return bool Whether they were stored.
	 */
	private static function recommend_to_network( int $user_id = 0 ): bool {
		$values = array();
		foreach ( Settings::get_settings_without_lists() as $key => $setting ) {
			if ( 'checkbox' === ( $setting['type'] ?? '' ) && 'enabled' === ( $setting['recommended'] ?? null ) && ! in_array( $key, array_merge( self::NEEDS_OWNER, array( 'widget_enabled' ) ), true ) ) {
				$values[ $key ] = array(
					'value'      => 'enabled',
					'locked'     => false,
					'updated_by' => $user_id,
					'updated_at' => current_time( 'mysql' ),
				);
			}
		}

		// An empty store left by an earlier use would make this an update.
		delete_site_option( Network_Settings::META_KEY );
		if ( ! add_site_option( Network_Settings::META_KEY, array( 'settings' => $values ) ) ) {
			return false;
		}

		( new Network_Settings_Manager() )->record(
			'migrate',
			null,
			null,
			$user_id
				? __( 'Turned the recommended checks on for every site.', 'zero-spam' )
				: __( 'Turned the recommended checks on for every site, because the plugin was activated for the whole network.', 'zero-spam' ),
			array(),
			0,
			0 === $user_id
		);

		return true;
	}

	/**
	 * Whether the current request activates several plugins at once
	 * (Plugins screen, Bulk actions → Activate).
	 */
	public static function is_bulk_activation(): bool {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read only to decide whether to flag first-run setup; WordPress checked the bulk action's nonce before activating.
		foreach ( array( 'action', 'action2' ) as $field ) {
			if ( isset( $_REQUEST[ $field ] ) && 'activate-selected' === sanitize_key( wp_unslash( $_REQUEST[ $field ] ) ) ) {
				return true;
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		return false;
	}

	/**
	 * Whether first-run setup is pending on the current site.
	 */
	public static function is_pending(): bool {
		return self::PENDING === get_option( self::OPTION );
	}

	/**
	 * Marks first-run setup as done (finished or skipped).
	 */
	public static function complete(): void {
		delete_option( self::OPTION );
		delete_option( self::STEPS_OPTION );
	}

	/**
	 * Whether the site already has settings of its own: saved through any
	 * screen, route or command (`zerospam_configured`), or core settings
	 * stored some other way (provisioning). Skip and the first step then
	 * keep them instead of applying the recommended settings.
	 */
	public static function is_configured(): bool {
		return (bool) get_option( 'zerospam_configured' ) || false !== get_option( 'zero-spam-settings' );
	}

	/**
	 * Settings were saved on the current site: it is configured, and a
	 * pending setup ends unless the save came from the setup itself.
	 */
	public static function settings_saved(): void {
		if ( ! get_option( 'zerospam_configured' ) ) {
			update_option( 'zerospam_configured', 1 );
		}

		if ( self::is_pending() && ! self::in_setup_request() ) {
			self::complete();
		}
	}

	/**
	 * Whether the current request is one of the setup's own writes.
	 *
	 * The header only decides whether a save ends the setup; it grants
	 * nothing (every write still checks its own capability).
	 */
	public static function in_setup_request(): bool {
		return isset( $_SERVER[ self::SETUP_HEADER ] ) && '1' === sanitize_key( wp_unslash( $_SERVER[ self::SETUP_HEADER ] ) );
	}

	/**
	 * The current administrator's setup step on this site (1–4), or 0.
	 */
	public static function step(): int {
		$steps = get_option( self::STEPS_OPTION, array() );
		$user  = get_current_user_id();

		return is_array( $steps ) && isset( $steps[ $user ] ) ? max( 0, min( 4, (int) $steps[ $user ] ) ) : 0;
	}

	/**
	 * Saves the current administrator's setup step on this site.
	 *
	 * @param int $step Step, 0 (start again) to 4 (done screen).
	 */
	public static function save_step( int $step ): void {
		$steps = get_option( self::STEPS_OPTION, array() );
		$steps = is_array( $steps ) ? $steps : array();
		$user  = get_current_user_id();

		unset( $steps[ $user ] );
		if ( $step > 0 ) {
			$steps[ $user ] = min( 4, $step );
		}

		update_option( self::STEPS_OPTION, array_slice( $steps, -self::MAX_STEPS, null, true ), false );
	}

	/**
	 * The release whose "What's new" panel the site shows, or ''.
	 */
	public static function whats_new(): string {
		$version = get_option( self::WHATS_NEW_OPTION, '' );

		return is_string( $version ) && 1 === preg_match( '/^\d{1,3}\.\d{1,3}\.\d{1,3}$/', $version ) ? $version : '';
	}

	/**
	 * Migration `v6_whats_new`: an upgraded site shows "What's new in 6.0".
	 *
	 * A site counts as upgraded when an earlier version left its traces
	 * (`zero-spam-last-update`, written on every load since 5.x, or the
	 * core settings option). A fresh install has neither when this first
	 * runs, and one waiting for first-run setup is never upgraded. An
	 * existing value is kept, so the migration can run again safely.
	 *
	 * @return true
	 */
	public static function migrate_whats_new(): bool {
		if ( self::is_pending() ) {
			return true;
		}

		if ( false === get_option( 'zero-spam-last-update' ) && false === get_option( 'zero-spam-settings' ) ) {
			return true;
		}

		add_option( self::WHATS_NEW_OPTION, self::WHATS_NEW_VERSION, '', true );

		return true;
	}

	/**
	 * The current administrator's address when Zero Spam never locks it
	 * out (Admin_Safe_IPs), for the last step of the setup; '' otherwise.
	 */
	public static function safe_ip(): string {
		$ip = User::get_ip();

		return is_string( $ip ) && Admin_Safe_IPs::contains( $ip ) ? $ip : '';
	}
}
