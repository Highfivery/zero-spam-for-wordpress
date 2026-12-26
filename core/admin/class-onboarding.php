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
use ZeroSpam\Includes\Network_Settings;
use ZeroSpam\Includes\Settings_Resolver;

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
 * Neither shows anything outside Zero Spam's own screens.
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
	 * Activation: flags a fresh install for first-run setup, or for the
	 * recommended settings.
	 *
	 * The setup is only for a plugin activated on this site alone. A network
	 * activation covers sites nobody is looking at, and a bulk activation
	 * leaves the administrator on the Plugins screen with other plugins to
	 * set up, so those get the recommended settings on the next page load
	 * (before 6.1.0 their checks stayed off). Never when the site, or for a
	 * network activation the network, has stored Zero Spam settings: a
	 * reactivation keeps its configuration.
	 *
	 * @since 6.1.0 Flags bulk and network activations for the recommended settings.
	 *
	 * @param bool $network_wide Whether the plugin is being network activated.
	 */
	public static function on_activation( bool $network_wide ): void {
		if ( $network_wide ) {
			if ( is_multisite() && ! self::network_has_settings() ) {
				update_option( self::OPTION, self::RECOMMENDED_NETWORK, true );
			}
			return;
		}

		if ( false !== get_option( 'zero-spam-settings' ) ) {
			return;
		}

		update_option( self::OPTION, self::is_bulk_activation() ? self::RECOMMENDED : self::PENDING, true );
	}

	/**
	 * Applies the recommended settings a bulk or network activation left to
	 * the next page load (`init`): only then are every module's settings
	 * registered, those of plugins activated in the same request included.
	 *
	 * They are the settings "Skip setup" applies. None of them sends visitor
	 * data to another service (WordPress.org guideline 7).
	 *
	 * @since 6.1.0
	 */
	public static function apply_recommended(): void {
		$flag = get_option( self::OPTION );

		if ( self::RECOMMENDED === $flag ) {
			if ( ! self::is_configured() ) {
				// What the network has set, locked or not, stays the network's.
				Settings::auto_configure( array_map( 'strval', array_keys( Network_Settings::cached_without_lists()['settings'] ) ) );
			}
			delete_option( self::OPTION );
		} elseif ( self::RECOMMENDED_NETWORK === $flag ) {
			if ( is_multisite() && ! self::network_has_settings() ) {
				self::recommend_to_network();
			}
			delete_option( self::OPTION );
		}
	}

	/**
	 * Whether the network administrator has stored any network setting.
	 */
	private static function network_has_settings(): bool {
		$store = Settings_Schema::normalize_network_store( get_site_option( Network_Settings::META_KEY, array() ) );

		return ! empty( $store['settings'] );
	}

	/**
	 * Stores the recommended switches as network defaults, not locked: every
	 * site without its own value follows them, sites added later included,
	 * and the network administrator changes them in one place. Only
	 * switches: the other settings' own defaults are the recommended values,
	 * and a message stored here would reach every site in one language.
	 */
	private static function recommend_to_network(): void {
		$modules = array();
		foreach ( Settings::get_settings_without_lists() as $key => $setting ) {
			if ( 'checkbox' === ( $setting['type'] ?? '' ) && 'enabled' === ( $setting['recommended'] ?? null ) && ! empty( $setting['module'] ) ) {
				$modules[ $setting['module'] ][ $key ] = 'enabled';
			}
		}

		foreach ( $modules as $module => $values ) {
			Settings_Resolver::update_settings( $module, 'network', $values );
		}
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
