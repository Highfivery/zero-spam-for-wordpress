<?php
/**
 * Tests for first-run setup and "What's new in 6.0".
 *
 * @package ZeroSpam\Tests
 */

declare( strict_types=1 );

use ZeroSpam\Core\Admin\Admin_App;
use ZeroSpam\Core\Admin\Onboarding;
use ZeroSpam\Core\Settings;
use ZeroSpam\Includes\Migrations;
use ZeroSpam\Includes\Network_Settings;
use ZeroSpam\Includes\Network_Settings_Manager;
use ZeroSpam\Tests\TestCase;

/**
 * First-run setup is flagged by the activation hook only on a fresh install
 * activated on its own; a bulk or network activation gets the recommended
 * settings on the next page load instead. The
 * Overview then shows the setup (and preloads what it needs), the legacy
 * welcome notice stays away, and the ui/onboarding route ends it. The
 * v6_whats_new migration flags upgraded sites only, and can run again.
 *
 * @covers \ZeroSpam\Core\Admin\Onboarding
 * @covers \ZeroSpam\Includes\Rest\Onboarding_Controller
 * @covers \ZeroSpam\Core\Admin\Admin_App::view_for
 * @covers \ZeroSpam\Core\Admin\Admin_App::preload_paths
 */
class Test_Onboarding extends TestCase {

	/**
	 * Route under test.
	 */
	const ROUTE = '/zero-spam/v1/ui/onboarding';

	/**
	 * A fresh site: no settings, no flags.
	 */
	public function set_up(): void {
		parent::set_up();

		foreach ( array( 'zero-spam-settings', 'zero-spam-comments', 'zero-spam-last-update', Onboarding::OPTION, Onboarding::STEPS_OPTION, Onboarding::WHATS_NEW_OPTION, 'zerospam_configured' ) as $option ) {
			delete_option( $option );
		}
		unset( $_REQUEST['action'], $_REQUEST['action2'], $_SERVER[ Onboarding::SETUP_HEADER ] );
	}

	/**
	 * Removes request and flag state.
	 */
	public function tear_down(): void {
		unset( $_REQUEST['action'], $_REQUEST['action2'], $_GET['page'] );
		remove_all_filters( 'zerospam_news_feed_enabled' );

		parent::tear_down();
	}

	/**
	 * A fresh install activated on its own gets the setup (through the real
	 * activation function).
	 */
	public function test_fresh_activation_flags_the_setup(): void {
		$this->as_role( 'administrator' );

		zerospam_plugin_activation( false );

		$this->assertTrue( Onboarding::is_pending() );
		$this->assertSame( 'pending', get_option( Onboarding::OPTION ) );
	}

	/**
	 * A site that has Zero Spam settings keeps them and gets no setup.
	 */
	public function test_activation_with_settings_does_not_flag(): void {
		update_option( 'zero-spam-settings', array( 'log_blocked_ips' => 'enabled' ) );

		Onboarding::on_activation( false );

		$this->assertFalse( Onboarding::is_pending() );
	}

	/**
	 * A network activation never flags the setup.
	 */
	public function test_network_activation_does_not_flag(): void {
		Onboarding::on_activation( true );

		$this->assertFalse( Onboarding::is_pending() );
	}

	/**
	 * A bulk activation (Bulk actions → Activate, either selector) does not
	 * flag the setup.
	 */
	public function test_bulk_activation_does_not_flag(): void {
		$_REQUEST['action'] = 'activate-selected';
		Onboarding::on_activation( false );
		$this->assertFalse( Onboarding::is_pending() );

		unset( $_REQUEST['action'] );
		$_REQUEST['action']  = '-1';
		$_REQUEST['action2'] = 'activate-selected';
		Onboarding::on_activation( false );
		$this->assertFalse( Onboarding::is_pending() );

		unset( $_REQUEST['action2'] );
		$_REQUEST['action'] = 'activate';
		Onboarding::on_activation( false );
		$this->assertTrue( Onboarding::is_pending(), 'A single activation from the Plugins screen does.' );
	}

	/**
	 * On a network, activating on one site flags that site only; a network
	 * activation flags none.
	 *
	 * @group ms-required
	 */
	public function test_site_activation_on_a_network_flags_that_site_only(): void {
		$site = self::factory()->blog->create();

		switch_to_blog( $site );
		delete_option( 'zero-spam-settings' );
		Onboarding::on_activation( false );
		$this->assertTrue( Onboarding::is_pending() );
		restore_current_blog();

		$this->assertFalse( Onboarding::is_pending(), 'The main site is not flagged.' );

		switch_to_blog( $site );
		delete_option( Onboarding::OPTION );
		Onboarding::on_activation( true );
		$this->assertFalse( Onboarding::is_pending() );
		restore_current_blog();
	}

	/**
	 * A bulk activation turns the recommended checks on at the next page
	 * load, without anything that sends visitor data to another service.
	 */
	public function test_bulk_activation_applies_the_recommended_settings(): void {
		$_REQUEST['action'] = 'activate-selected';
		zerospam_plugin_activation( false );
		$this->assertSame( Onboarding::RECOMMENDED, get_option( Onboarding::OPTION ) );
		$this->assertFalse( Settings::get_settings( 'verify_comments' ), 'Nothing is applied while plugins are still being activated.' );

		Onboarding::apply_recommended();

		foreach ( array( 'verify_comments', 'verify_login', 'verify_registrations' ) as $key ) {
			$this->assertSame( 'enabled', Settings::get_settings( $key ), $key );
		}
		$this->assertEmpty( Settings::get_settings( 'share_data' ) );
		$this->assertEmpty( Settings::get_settings( 'stop_forum_spam' ) );
		$this->assertFalse( get_option( Onboarding::OPTION ) );
		$this->assertTrue( Onboarding::is_configured() );
	}

	/**
	 * Settings the owner saved before the next page load are kept, and a
	 * site that has settings is never flagged.
	 */
	public function test_bulk_activation_keeps_the_owners_settings(): void {
		$_REQUEST['action'] = 'activate-selected';
		Onboarding::on_activation( false );
		update_option( 'zerospam_configured', 1 );
		update_option( 'zero-spam-comments', array( 'verify_comments' => '' ) );

		Onboarding::apply_recommended();

		$this->assertFalse( Settings::get_settings( 'verify_comments' ) );
		$this->assertFalse( get_option( Onboarding::OPTION ) );

		update_option( 'zero-spam-settings', array( 'log_blocked_ips' => '' ) );
		Onboarding::on_activation( false );
		$this->assertFalse( get_option( Onboarding::OPTION ) );
	}

	/**
	 * Neither a page load without a flag nor a pending setup applies anything.
	 */
	public function test_apply_recommended_leaves_other_sites_alone(): void {
		Onboarding::apply_recommended();
		$this->assertFalse( Onboarding::is_configured() );

		Onboarding::on_activation( false );
		Onboarding::apply_recommended();
		$this->assertTrue( Onboarding::is_pending() );
		$this->assertFalse( Onboarding::is_configured() );
	}

	/**
	 * It runs on init, after the migrations.
	 */
	public function test_apply_recommended_is_hooked(): void {
		$this->assertSame( 20, has_action( 'init', array( Onboarding::class, 'apply_recommended' ) ) );
	}

	/**
	 * Services that need a key and get visitors' addresses wait for the owner,
	 * also when a key is there already.
	 */
	public function test_bulk_activation_leaves_services_to_the_owner(): void {
		$_REQUEST['action'] = 'activate-selected';
		Onboarding::on_activation( false );
		Onboarding::apply_recommended();

		$this->assertSame( 'enabled', Settings::get_settings( 'verify_comments' ) );
		$this->assertEmpty( Settings::get_settings( 'zerospam' ) );
		$this->assertEmpty( Settings::get_settings( 'project_honeypot' ) );
	}

	/**
	 * A site with only a module's settings (REST, WP-CLI or the network's
	 * "Apply to sites" in 5.x) is not a new site.
	 */
	public function test_bulk_activation_keeps_a_site_with_module_settings(): void {
		update_option( 'zero-spam-comments', array( 'verify_comments' => '' ) );
		$_REQUEST['action'] = 'activate-selected';
		Onboarding::on_activation( false );

		$this->assertFalse( get_option( Onboarding::OPTION ) );
	}

	/**
	 * Only one request applies them; another leaves the flag alone.
	 */
	public function test_apply_recommended_runs_in_one_request(): void {
		$_REQUEST['action'] = 'activate-selected';
		Onboarding::on_activation( false );
		$this->assertTrue( Migrations::acquire_lock( Onboarding::LOCK_OPTION ) );

		Onboarding::apply_recommended();
		$this->assertFalse( Onboarding::is_configured() );
		$this->assertSame( Onboarding::RECOMMENDED, get_option( Onboarding::OPTION ) );

		delete_option( Onboarding::LOCK_OPTION );
		Onboarding::apply_recommended();
		$this->assertTrue( Onboarding::is_configured() );
		$this->assertFalse( get_option( Onboarding::LOCK_OPTION ) );
	}

	/**
	 * A run that stopped halfway (the core settings are stored, the rest is
	 * not) is finished by the next request.
	 */
	public function test_apply_recommended_finishes_a_stopped_run(): void {
		update_option( Onboarding::OPTION, Onboarding::RECOMMENDED_STARTED );
		update_option( 'zero-spam-settings', array( 'log_blocked_ips' => 'enabled' ) );

		Onboarding::apply_recommended();

		$this->assertSame( 'enabled', Settings::get_settings( 'verify_comments' ) );
		$this->assertFalse( get_option( Onboarding::OPTION ) );
	}

	/**
	 * A site whose settings cannot be read counts as set up.
	 *
	 * @group ms-required
	 */
	public function test_network_activation_stops_when_a_site_cannot_be_read(): void {
		global $wpdb;
		delete_site_option( Network_Settings::META_KEY );
		$id = self::factory()->blog->create();
		$wpdb->update( $wpdb->blogs, array( 'archived' => 1 ), array( 'blog_id' => $id ) );
		clean_blog_cache( $id );

		$break = static fn( $query ) => str_replace( $wpdb->get_blog_prefix( $id ) . 'options', $wpdb->base_prefix . 'missing_options', $query );
		add_filter( 'query', $break );
		Onboarding::on_activation( true );
		remove_filter( 'query', $break );
		$this->assertFalse( get_option( Onboarding::OPTION ) );

		Onboarding::on_activation( true );
		$this->assertSame( Onboarding::RECOMMENDED_NETWORK, get_option( Onboarding::OPTION ) );
	}

	/**
	 * A network activation stores unlocked network defaults: existing and new
	 * sites follow them. No site gets an email, and the audit log has one
	 * automatic entry.
	 *
	 * @group ms-required
	 */
	public function test_network_activation_protects_every_site(): void {
		update_site_option( Network_Settings::META_KEY, array( 'settings' => array() ) );
		$site = self::factory()->blog->create();
		reset_phpmailer_instance();
		wp_set_current_user( self::factory()->user->create() );

		zerospam_plugin_activation( true );
		$this->assertSame( Onboarding::RECOMMENDED_NETWORK, get_option( Onboarding::OPTION ) );
		Onboarding::apply_recommended();
		$this->assertFalse( get_option( Onboarding::OPTION ) );

		$store = get_site_option( Network_Settings::META_KEY );
		$this->assertSame( 'enabled', $store['settings']['verify_comments']['value'] );
		$this->assertFalse( $store['settings']['verify_comments']['locked'] );
		foreach ( array( 'share_data', 'stop_forum_spam', 'zerospam', 'project_honeypot', 'widget_enabled', 'comment_spam_message' ) as $key ) {
			$this->assertArrayNotHasKey( $key, $store['settings'] );
		}

		$this->assertSame( 'enabled', Settings::get_settings( 'verify_login' ), 'The main site.' );
		foreach ( array( $site, self::factory()->blog->create() ) as $id ) {
			switch_to_blog( $id );
			$this->assertSame( 'enabled', Settings::get_settings( 'verify_comments' ) );
			restore_current_blog();
		}

		$this->assertFalse( tests_retrieve_phpmailer_instance()->get_sent(), 'No site is emailed.' );

		$admin = self::factory()->user->create();
		grant_super_admin( $admin );
		wp_set_current_user( $admin );
		$log = array_values(
			array_filter(
				( new Network_Settings_Manager() )->get_audit_log(),
				static fn( $row ) => 'migrate' === ( (array) $row )['action_type']
			)
		);
		$this->assertCount( 1, $log );
		$row = (array) $log[0];
		$this->assertSame( 0, (int) $row['user_id'] );
		$this->assertSame( '', $row['user_login'] );
		$this->assertSame( '', $row['ip_address'] );
	}

	/**
	 * A network where one site already runs Zero Spam is left as it is.
	 *
	 * @group ms-required
	 */
	public function test_network_activation_leaves_running_sites_alone(): void {
		delete_site_option( Network_Settings::META_KEY );
		$own = self::factory()->blog->create();
		switch_to_blog( $own );
		update_option( 'zero-spam-comments', array( 'verify_comments' => 'enabled' ) );
		restore_current_blog();

		Onboarding::on_activation( true );
		$this->assertFalse( get_option( Onboarding::OPTION ) );
	}

	/**
	 * Network settings of 5.x that are not merged yet count as settings.
	 *
	 * @group ms-required
	 */
	public function test_network_activation_waits_for_old_network_settings(): void {
		delete_site_option( Network_Settings::META_KEY );
		update_site_option( Migrations::LEGACY_NETWORK_OPTION, array( 'verify_login' => '' ) );
		Onboarding::on_activation( true );
		$this->assertFalse( get_option( Onboarding::OPTION ) );
		delete_site_option( Migrations::LEGACY_NETWORK_OPTION );
	}

	/**
	 * A network with settings of its own keeps them, and a bulk activation on
	 * one of its sites follows them.
	 *
	 * @group ms-required
	 */
	public function test_network_settings_are_kept(): void {
		$store = array(
			'settings' => array(
				'verify_comments' => array(
					'value'  => '',
					'locked' => false,
				),
			),
		);
		update_site_option( Network_Settings::META_KEY, $store );

		Onboarding::on_activation( true );
		$this->assertFalse( get_option( Onboarding::OPTION ) );

		$_REQUEST['action'] = 'activate-selected';
		Onboarding::on_activation( false );
		Onboarding::apply_recommended();
		$this->assertFalse( Settings::get_settings( 'verify_comments' ) );
		$this->assertSame( 'enabled', Settings::get_settings( 'verify_login' ) );
		$this->assertSame( $store, get_site_option( Network_Settings::META_KEY ) );
	}

	/**
	 * Upgraded sites show "What's new"; fresh installs and sites waiting
	 * for the setup do not; the migration can run again and keeps a value.
	 */
	public function test_whats_new_migration(): void {
		// Fresh install.
		$this->assertTrue( Onboarding::migrate_whats_new() );
		$this->assertSame( '', Onboarding::whats_new() );

		// Waiting for first-run setup.
		update_option( 'zero-spam-last-update', '5.7.14' );
		update_option( Onboarding::OPTION, Onboarding::PENDING );
		Onboarding::migrate_whats_new();
		$this->assertSame( '', Onboarding::whats_new() );

		// Upgraded from 5.x.
		delete_option( Onboarding::OPTION );
		Onboarding::migrate_whats_new();
		$this->assertSame( '6.0.0', Onboarding::whats_new() );

		// Again: nothing changes.
		Onboarding::migrate_whats_new();
		$this->assertSame( '6.0.0', get_option( Onboarding::WHATS_NEW_OPTION ) );

		// An upgraded site with settings but no version marker counts too.
		delete_option( Onboarding::WHATS_NEW_OPTION );
		delete_option( 'zero-spam-last-update' );
		update_option( 'zero-spam-settings', array( 'max_logs' => 5000 ) );
		Onboarding::migrate_whats_new();
		$this->assertSame( '6.0.0', Onboarding::whats_new() );
	}

	/**
	 * The migration is registered as v6_whats_new and runs through the
	 * migration runner once.
	 */
	public function test_whats_new_migration_runs_once_from_the_runner(): void {
		$migrations = new Migrations();
		$keys       = array_keys( ( new ReflectionMethod( Migrations::class, 'get_migrations' ) )->invoke( $migrations ) );
		$this->assertContains( 'v6_whats_new', $keys );

		update_option( Migrations::COMPLETED_OPTION, array_values( array_diff( $keys, array( 'v6_whats_new' ) ) ) );
		update_option( 'zero-spam-last-update', '5.7.14' );

		$migrations->run();

		$this->assertSame( '6.0.0', Onboarding::whats_new() );
		$this->assertContains( 'v6_whats_new', get_option( Migrations::COMPLETED_OPTION ) );
	}

	/**
	 * A stored value that is not a version is ignored.
	 */
	public function test_whats_new_ignores_a_malformed_value(): void {
		update_option( Onboarding::WHATS_NEW_OPTION, '<b>6</b>' );

		$this->assertSame( '', Onboarding::whats_new() );
	}

	/**
	 * The route: administrators only; GET gives the state, POST done ends
	 * the setup, anything else is refused.
	 */
	public function test_route(): void {
		update_option( Onboarding::OPTION, Onboarding::PENDING );
		update_option( Onboarding::WHATS_NEW_OPTION, '6.0.0' );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->rest( 'GET', self::ROUTE )->get_status() );
		$this->as_role( 'editor' );
		$this->assertSame( 403, $this->rest( 'POST', self::ROUTE, array( 'status' => 'done' ) )->get_status() );
		$this->assertTrue( Onboarding::is_pending(), 'An editor cannot end it.' );

		$this->as_role( 'administrator' );
		$this->assertSame(
			array(
				'pending'    => true,
				'configured' => false,
				'step'       => 0,
				'whats_new'  => '6.0.0',
			),
			$this->rest( 'GET', self::ROUTE )->get_data()
		);
		$this->assertSame( 400, $this->rest( 'POST', self::ROUTE, array( 'status' => 'later' ) )->get_status() );

		$response = $this->rest( 'POST', self::ROUTE, array( 'status' => 'done' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( $response->get_data()['pending'] );
		$this->assertFalse( Onboarding::is_pending() );
	}

	/**
	 * While the setup is pending the Overview shows it, preloads the shell
	 * and the settings schema (not the Overview's data), and tells the app;
	 * other areas are unchanged.
	 */
	public function test_overview_shows_the_setup_while_pending(): void {
		add_filter( 'zerospam_news_feed_enabled', '__return_false' );
		$this->as_role( 'administrator' );

		$this->assertSame( 'overview', Admin_App::view_for( 'overview' ) );

		update_option( Onboarding::OPTION, Onboarding::PENDING );
		$this->assertSame( 'onboarding', Admin_App::view_for( 'overview' ) );
		$this->assertSame( 'help', Admin_App::view_for( 'help' ) );

		$paths = Admin_App::preload_paths( 'onboarding' );
		$this->assertContains( '/zero-spam/v1/settings/schema', $paths );
		$this->assertContains( '/zero-spam/v1/protection/modules', $paths );
		$this->assertNotContains( '/zero-spam/v1/stats/timeseries', $paths );

		$boot = ( new Admin_App() )->bootstrap( 'overview' );
		$this->assertTrue( $boot['onboarding'] );
		$this->assertFalse( ( new Admin_App() )->bootstrap( 'help' )['onboarding'] );
	}

	/**
	 * The page shell prints the setup's own skeleton while it is pending.
	 */
	public function test_shell_prints_the_setup_skeleton(): void {
		$this->as_role( 'administrator' );
		update_option( Onboarding::OPTION, Onboarding::PENDING );
		$_GET['page'] = 'zero-spam';

		ob_start();
		( new Admin_App() )->render_page();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'zs-skel-onb', $html );
		$this->assertStringNotContainsString( 'zs-skel-side', $html );
	}

	/**
	 * The bootstrap names the "What's new" release on upgraded sites only.
	 */
	public function test_bootstrap_names_the_whats_new_release(): void {
		$this->as_role( 'administrator' );
		$app = new Admin_App();

		$this->assertSame( '', $app->bootstrap( 'overview' )['whatsNew'] );

		update_option( Onboarding::WHATS_NEW_OPTION, '6.0.0' );
		$this->assertSame( '6.0.0', $app->bootstrap( 'overview' )['whatsNew'] );
		$this->assertSame( '', $app->bootstrap( 'network' )['whatsNew'] );
	}

	/**
	 * A site is configured once settings were saved through any path, or
	 * when core settings are stored some other way (provisioning).
	 */
	public function test_configured_follows_the_site_settings(): void {
		$this->assertFalse( Onboarding::is_configured() );

		update_option( 'zero-spam-settings', array( 'log_blocked_ips' => 'enabled' ) );
		$this->assertTrue( Onboarding::is_configured(), 'Stored core settings count (provisioning).' );

		delete_option( 'zero-spam-settings' );
		update_option( 'zerospam_configured', 1 );
		$this->assertTrue( Onboarding::is_configured() );
	}

	/**
	 * Settings saved outside the setup (the Settings screen's PATCH)
	 * configure the site and end a pending setup; the setup's own saves
	 * (X-ZeroSpam-Setup) configure it and keep the setup going.
	 */
	public function test_saving_settings_outside_the_setup_ends_it(): void {
		$this->as_role( 'administrator' );
		update_option( Onboarding::OPTION, Onboarding::PENDING );

		$_SERVER[ Onboarding::SETUP_HEADER ] = '1';
		$this->assertSame( 200, $this->rest( 'PATCH', '/zero-spam/v1/settings', array( 'verify_comments' => true ) )->get_status() );
		$this->assertTrue( Onboarding::is_pending(), 'The setup\'s own save keeps it pending.' );
		$this->assertTrue( Onboarding::is_configured() );

		unset( $_SERVER[ Onboarding::SETUP_HEADER ] );
		$this->assertSame( 200, $this->rest( 'PATCH', '/zero-spam/v1/settings', array( 'verify_comments' => false ) )->get_status() );
		$this->assertFalse( Onboarding::is_pending(), 'A save from the Settings screen ends it.' );
	}

	/**
	 * WP-CLI (`wp zerospam set`, through Utilities::update_setting()) and the
	 * recommended settings (Settings::auto_configure(), also behind
	 * `wp zerospam autoconfigure`) end a pending setup too, unless the setup
	 * applied them.
	 */
	public function test_cli_and_autoconfigure_end_a_pending_setup(): void {
		$this->as_role( 'administrator' );
		update_option( Onboarding::OPTION, Onboarding::PENDING );

		$_SERVER[ Onboarding::SETUP_HEADER ] = '1';
		\ZeroSpam\Core\Settings::auto_configure();
		$this->assertTrue( Onboarding::is_pending() );
		unset( $_SERVER[ Onboarding::SETUP_HEADER ] );

		\ZeroSpam\Core\Utilities::update_setting( 'verify_comments', false );
		$this->assertFalse( Onboarding::is_pending() );

		update_option( Onboarding::OPTION, Onboarding::PENDING );
		\ZeroSpam\Core\Settings::auto_configure();
		$this->assertFalse( Onboarding::is_pending() );
	}

	/**
	 * Each administrator's step is kept per site, and the setup's end
	 * forgets them; the route saves and reports the step and whether the
	 * site is configured, and the page boot data carries both.
	 */
	public function test_steps_are_kept_per_user_and_end_with_the_setup(): void {
		update_option( Onboarding::OPTION, Onboarding::PENDING );
		$first = $this->as_role( 'administrator' );
		$this->assertSame( 200, $this->rest( 'POST', self::ROUTE, array( 'step' => 3 ) )->get_status() );
		$this->assertSame( 3, Onboarding::step() );
		$this->assertSame( 3, $this->rest( 'GET', self::ROUTE )->get_data()['step'] );

		$this->as_role( 'administrator' );
		$this->assertSame( 0, Onboarding::step(), 'Another administrator starts at the beginning.' );
		$boot = ( new Admin_App() )->bootstrap( 'overview' );
		$this->assertSame( 0, $boot['onboardingStep'] );
		$this->assertFalse( $boot['configured'] );

		wp_set_current_user( $first );
		$this->assertSame( 3, ( new Admin_App() )->bootstrap( 'overview' )['onboardingStep'] );

		$this->assertSame( 400, $this->rest( 'POST', self::ROUTE, array() )->get_status() );
		$this->rest( 'POST', self::ROUTE, array( 'status' => 'done' ) );
		$this->assertFalse( get_option( Onboarding::STEPS_OPTION ) );
		$this->assertSame( 0, Onboarding::step() );
	}

	/**
	 * On a network the step belongs to the site: an administrator at step 3
	 * on one site starts another site's setup at step 1.
	 *
	 * @group ms-required
	 */
	public function test_steps_are_kept_per_site_on_a_network(): void {
		$user = $this->as_role( 'administrator' );
		grant_super_admin( $user );
		$site = self::factory()->blog->create();

		update_option( Onboarding::OPTION, Onboarding::PENDING );
		Onboarding::save_step( 3 );

		switch_to_blog( $site );
		update_option( Onboarding::OPTION, Onboarding::PENDING );
		$this->assertSame( 0, Onboarding::step(), 'The other site starts at step 1.' );
		$this->assertFalse( Onboarding::is_configured(), 'Its own (absent) settings decide, not the other site\'s.' );
		Onboarding::complete();
		restore_current_blog();

		$this->assertSame( 3, Onboarding::step() );
		$this->assertTrue( Onboarding::is_pending(), 'Ending one site\'s setup leaves the other\'s.' );
		revoke_super_admin( $user );
	}
}
