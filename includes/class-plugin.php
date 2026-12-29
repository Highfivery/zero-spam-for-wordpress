<?php
/**
 * Main plugin class
 *
 * @package ZeroSpam
 */

namespace ZeroSpam;

// Security Note: Blocks direct access to the plugin PHP files.
defined( 'ABSPATH' ) || die();

/**
 * Main plugin class
 */
class Plugin {

	/**
	 * Instance
	 *
	 * @var Plugin
	 */
	public static $instance = null;

	/**
	 * Constructor
	 */
	private function __construct() {
		$this->register_autoloader();
		$this->init_modules();

		add_filter( 'zerospam_types', array( $this, 'types' ), 10, 1 );
		add_filter( 'zerospam_failed_types', array( $this, 'failed_types' ), 10, 1 );
		add_action( 'zero_spam_flagged_attempt', array( $this, 'flagged_attempt' ), 10, 3 );
	}

	/**
	 * Register autoloader
	 */
	private function register_autoloader() {
		require_once ZEROSPAM_PATH . 'includes/class-autoloader.php';

		Autoloader::run();
	}

	/**
	 * Instance
	 */
	public static function instance() {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Add to failed types
	 *
	 * @param array $types Array of failed types.
	 */
	public function failed_types( $types ) {
		$types['honeypot']             = __( 'Honeypot', 'zero-spam' );
		$types['blocked_email_domain'] = __( 'Blocked Email Domain', 'zero-spam' );
		$types['blocked']              = __( 'Blocked IP', 'zero-spam' );
		$types['blocked_network']      = __( 'Blocked by your network', 'zero-spam' );

		return $types;
	}

	/**
	 * Initializes modules
	 */
	private function init_modules() {
		// Keeps the settings schema cache in step with stored settings.
		\ZeroSpam\Core\Settings_Schema::register_hooks();

		// Debug module.
		new \ZeroSpam\Modules\Debug();

		if ( is_admin() ) {
			// Plugins screen links and the license error notice.
			new \ZeroSpam\Core\Admin\Admin();

			// Administrator addresses that are never locked out: the notice after one is saved.
			new \ZeroSpam\Core\Admin_Safe_IPs();
			// Warns when visitors appear to share one IP address (unknown proxy or CDN).
			new \ZeroSpam\Core\Admin\Shared_IP_Warning();
			// Offers the recommended checks where nobody has set Zero Spam up (since 6.1.1).
			new \ZeroSpam\Core\Admin\Setup_Notice();
			// The admin: top-level Zero Spam menu, its pages and assets (since 6.0.0).
			new \ZeroSpam\Core\Admin\Admin_App();
			// The 5.x screens' addresses redirect to the 6.0 pages (since 6.0.0).
			new \ZeroSpam\Core\Admin\Legacy_Redirects();
			// The 5.x screens' AJAX actions and form handlers, deprecated (removed in 7.0.0).
			new \ZeroSpam\Includes\Legacy_Endpoints();
			// Hooks of the 5.x screens: a deprecation notice when something still uses one (removed in 7.0.0).
			new \ZeroSpam\Core\Deprecated_Hooks();
		}

		// Register REST API routes.
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );

		// Preform the firewall access check.
		new \ZeroSpam\Core\Access();

		// Emailed rescue links for administrators who blocked themselves.
		new \ZeroSpam\Core\Rescue_Link();

		// Database functionality.
		new \ZeroSpam\Includes\DB();

		// Migrations — runs one-time data migrations on plugin update.
		new \ZeroSpam\Includes\Migrations();

		// Recommended settings after a bulk or network activation, once every module and migration has run.
		add_action( 'init', array( \ZeroSpam\Core\Admin\Onboarding::class, 'apply_recommended' ), 20 );

		// Site security.
		new \ZeroSpam\Modules\Security\Security();

		// Zero Spam module.
		new \ZeroSpam\Modules\Zero_Spam();

		// API Monitoring module.
		new \ZeroSpam\Modules\API_Monitoring();

		// API Usage Alerts.
		new \ZeroSpam\Includes\API_Usage_Alerts();

		// Unified Dashboard Widget - use plugins_loaded for multisite compatibility.
		if ( is_admin() ) {
			add_action( 'plugins_loaded', array( $this, 'init_dashboard_widget' ), 20 );
		}

		// Site Admin Overrides (network sites): locked and unchanged network settings are never stored by a site.
		if ( is_multisite() && ! is_network_admin() ) {
			new \ZeroSpam\Includes\Admin\Site_Admin_Overrides();
		}

		// Stats Aggregation (multisite only).
		if ( is_multisite() ) {
			new \ZeroSpam\Includes\Stats_Aggregator();
		}

		// Network Settings (multisite only).
		if ( is_multisite() ) {
			new \ZeroSpam\Includes\Network_Settings();
			new \ZeroSpam\Includes\Network_Notifications();
			// Keeps the network page's cached overview in step with network and site settings (since 6.0.0).
			\ZeroSpam\Includes\Network_Report::register_hooks();
		}

		// Stop Forum Spam module.
		new \ZeroSpam\Modules\StopForumSpam();

		// Project Honeypot module.
		new \ZeroSpam\Modules\ProjectHoneypot();

		// ipbase module.
		new \ZeroSpam\Modules\ipbase\ipbase();

		// IPinfo module.
		new \ZeroSpam\Modules\IPinfoModule();

		// ipstack module.
		new \ZeroSpam\Modules\ipstack();

		// David Walsh module.
		new \ZeroSpam\Modules\DavidWalsh\DavidWalsh();

		// WordPress comments module.
		new \ZeroSpam\Modules\Comments\Comments();

		// WordPress registration module.
		new \ZeroSpam\Modules\Registration\Registration();

		// WordPress login module.
		new \ZeroSpam\Modules\Login\Login();

		// Used to check if a plugin is installed & active.
		include_once ABSPATH . 'wp-admin/includes/plugin.php';

		// GiveWP plugin module.
		if ( is_plugin_active( 'give/give.php' ) ) {
			new \ZeroSpam\Modules\Give\Give();
		}

		// Contact Form 7 plugin module.
		if ( is_plugin_active( 'contact-form-7/wp-contact-form-7.php' ) ) {
			new \ZeroSpam\Modules\ContactForm7\ContactForm7();
		}

		// WPForms plugin module.
		if (
			is_plugin_active( 'wpforms-lite/wpforms.php' ) ||
			is_plugin_active( 'wpforms/wpforms.php' )
		) {
			new \ZeroSpam\Modules\WPForms\WPForms();
		}

		// Formidable plugin module.
		if ( is_plugin_active( 'formidable/formidable.php' ) ) {
			new \ZeroSpam\Modules\Formidable\Formidable();
		}

		// Fluent Forms plugin module.
		if ( is_plugin_active( 'fluentform/fluentform.php' ) ) {
			new \ZeroSpam\Modules\FluentForms\FluentForms();
		}

		// Mailchimp for WordPress plugin module.
		if ( is_plugin_active( 'mailchimp-for-wp/mailchimp-for-wp.php' ) ) {
			new \ZeroSpam\Modules\MailchimpForWP\MailchimpForWP();
		}

		// Zero Spam WooCommerce module.
		if ( is_plugin_active( 'woocommerce/woocommerce.php' ) ) {
			new \ZeroSpam\Modules\WooCommerce\WooCommerce();
		}

		// Zero Spam Gravity Forms module.
		if ( is_plugin_active( 'gravityforms/gravityforms.php' ) ) {
			new \ZeroSpam\Modules\GravityForms\GravityForms();
		}

		// ProfilePress (formerly WP User Avatar) module.
		if ( is_plugin_active( 'wp-user-avatar/wp-user-avatar.php' ) ) {
			new \ZeroSpam\Modules\WPUserAvatar\WPUserAvatar();
		}

		// Elementor Pro forms module (forms are an Elementor Pro feature).
		if ( is_plugin_active( 'elementor-pro/elementor-pro.php' ) ) {
			new \ZeroSpam\Modules\Elementor\Elementor();
		}
	}

	/**
	 * Add to the types array
	 *
	 * @param array $types Types of detections.
	 */
	public function types( $types ) {
		$types['blocked'] = array(
			'label' => __( 'Blocked', 'zero-spam' ),
		);

		return $types;
	}

	/**
	 * Register REST API routes.
	 */
	public function register_rest_routes() {
		$settings_controller = new \ZeroSpam\Includes\Rest\Settings_Controller();
		$settings_controller->register_routes();

		$api_usage_controller = new \ZeroSpam\Includes\Rest\API_Usage_Controller();
		$api_usage_controller->register_routes();

		// License status and key (since 6.0.0).
		$license_controller = new \ZeroSpam\Includes\Rest\License_Controller();
		$license_controller->register_routes();

		// The current user's admin preferences (since 6.0.0).
		$ui_prefs_controller = new \ZeroSpam\Includes\Rest\UI_Prefs_Controller();
		$ui_prefs_controller->register_routes();

		// Detection statistics, the activity log, undo, rules and protection modules (since 6.0.0).
		$data_controllers = array(
			new \ZeroSpam\Includes\Rest\Stats_Controller(),
			new \ZeroSpam\Includes\Rest\Activity_Controller(),
			new \ZeroSpam\Includes\Rest\Undo_Controller(),
			new \ZeroSpam\Includes\Rest\Rules_Controller(),
			new \ZeroSpam\Includes\Rest\Protection_Controller(),
		);
		foreach ( $data_controllers as $data_controller ) {
			$data_controller->register_routes();
		}

		// News and security notices from zerospam.org (since 6.0.0).
		$news_controller = new \ZeroSpam\Includes\Rest\News_Controller();
		$news_controller->register_routes();

		// Settings actions, export and import (since 6.0.0).
		$settings_actions_controller = new \ZeroSpam\Includes\Rest\Settings_Actions_Controller();
		$settings_actions_controller->register_routes();

		// Self-test of the site's protection (since 6.0.0).
		$self_test_controller = new \ZeroSpam\Includes\Rest\Self_Test_Controller();
		$self_test_controller->register_routes();

		// The Help screen's guides and first-run setup (since 6.0.0).
		$help_docs_controller = new \ZeroSpam\Includes\Rest\Help_Docs_Controller();
		$help_docs_controller->register_routes();
		$onboarding_controller = new \ZeroSpam\Includes\Rest\Onboarding_Controller();
		$onboarding_controller->register_routes();

		// Dismissing the admin notices (since 6.0.0).
		$notices_controller = new \ZeroSpam\Includes\Rest\Notices_Controller();
		$notices_controller->register_routes();

		// Network Settings REST API (multisite only).
		if ( is_multisite() ) {
			$network_settings_controller = new \ZeroSpam\Includes\Rest\Network_Settings_Controller();
			$network_settings_controller->register_routes();

			// The 6.0 network page: overview, sites, comparison, statistics, network-wide blocks and notifications (since 6.0.0).
			$network_controller = new \ZeroSpam\Includes\Rest\Network_Controller();
			$network_controller->register_routes();
		}
	}

	/**
	 * Action taken for flagged attempts
	 *
	 * @param string $module The associated module.
	 * @param string $signal The associated signal.
	 * @param array  $data   Additional attempt data.
	 */
	public function flagged_attempt( $module, $signal, $data ) {
		$details = array(
			'type'   => $module,
			'failed' => $signal,
			'data'   => $data,
		);

		if ( 'enabled' === \ZeroSpam\Core\Settings::get_settings( $module . '_log_flagged_attempts' ) ) {
			\ZeroSpam\Includes\DB::log( $module, $details );
		}

		if ( 'enabled' === \ZeroSpam\Core\Settings::get_settings( 'share_data' ) ) {
			do_action( 'zerospam_share_detection', $details );
		}
	}

	/**
	 * Initialize dashboard widget
	 *
	 * Called on plugins_loaded hook to ensure multisite context is properly set up.
	 * Skips instantiation entirely when the widget is disabled to avoid
	 * registering unnecessary hooks.
	 */
	public function init_dashboard_widget() {
		$options = get_option( 'zero-spam-settings' );

		if ( ! empty( $options['widget_enabled'] ) && 'enabled' === $options['widget_enabled'] ) {
			new \ZeroSpam\Core\Admin\Dashboard_Widget();
		}
	}
}

Plugin::instance();
