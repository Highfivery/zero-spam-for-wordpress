<?php
/**
 * Tests for the notice that offers the recommended checks.
 *
 * @package ZeroSpam\Tests
 */

declare( strict_types=1 );

use ZeroSpam\Core\Admin\Notices;
use ZeroSpam\Core\Admin\Onboarding;
use ZeroSpam\Core\Admin\Setup_Notice;
use ZeroSpam\Core\Settings;
use ZeroSpam\Includes\Network_Settings;
use ZeroSpam\Includes\Network_Settings_Manager;
use ZeroSpam\Tests\RedirectException;
use ZeroSpam\Tests\TestCase;

/**
 * Where nobody has set Zero Spam up and every check is off, administrators
 * see a notice. Nothing changes until one of them presses its button.
 *
 * @covers \ZeroSpam\Core\Admin\Setup_Notice
 * @covers \ZeroSpam\Core\Admin\Onboarding
 * @covers \ZeroSpam\Core\Admin\Notices
 */
class Test_Setup_Notice extends TestCase {

	/**
	 * A site activated in bulk before 6.1.0: no settings, no flags.
	 */
	public function set_up(): void {
		parent::set_up();

		foreach ( array( 'zero-spam-settings', 'zero-spam-comments', 'zero-spam-login', 'zero-spam-registration', 'zero-spam-davidwalsh', Onboarding::OPTION, Notices::OPTION, 'zerospam_configured' ) as $option ) {
			delete_option( $option );
		}
		delete_site_option( Network_Settings::META_KEY );
		delete_site_option( Setup_Notice::NETWORK_DISMISSED );
		$GLOBALS['plugin_page'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- No Zero Spam page.

		$this->as_role( 'administrator' );
		$this->admin_screen( 'dashboard' );
	}

	/**
	 * Removes request state.
	 */
	public function tear_down(): void {
		unset( $_GET[ Setup_Notice::RESULT ], $_POST['do'], $_POST['scope'], $_REQUEST['_wpnonce'], $_REQUEST['_wp_http_referer'] );
		$GLOBALS['plugin_page'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the screen.

		parent::tear_down();
	}

	/**
	 * What the notice prints.
	 */
	private function notice(): string {
		ob_start();
		( new Setup_Notice() )->render();

		return (string) ob_get_clean();
	}

	/**
	 * Presses one of the notice's buttons.
	 *
	 * @param string $button `enable` or `dismiss`.
	 * @param string $scope  `site` or `network`.
	 * @param string $nonce  Nonce, or '' for a valid one.
	 * @return Throwable|null How the request ended.
	 */
	private function press( string $button, string $scope = 'site', string $nonce = '' ): ?Throwable {
		$_POST['do']                  = $button;
		$_POST['scope']               = $scope;
		$_REQUEST['_wpnonce']         = '' !== $nonce ? $nonce : wp_create_nonce( Setup_Notice::ACTION );
		$_REQUEST['_wp_http_referer'] = admin_url( 'plugins.php' );
		add_filter(
			'wp_redirect',
			static function ( $location, $status ) {
				throw new RedirectException( (string) $location, (int) $status ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Caught below, never rendered.
			},
			1,
			2
		);

		try {
			( new Setup_Notice() )->handle();
		} catch ( WPDieException | RedirectException $e ) {
			return $e;
		}

		return null;
	}

	/**
	 * The notice says what is off and offers the checks, and showing it changes nothing.
	 */
	public function test_shown_where_nobody_set_the_site_up(): void {
		$html = $this->notice();

		$this->assertStringContainsString( 'id="zerospam-setup-notice"', $html );
		$this->assertStringContainsString( 'Turn on recommended checks', $html );
		$this->assertStringContainsString( 'value="dismiss"', $html );
		$this->assertStringContainsString( '_wpnonce', $html );
		$this->assertNotSame( 'enabled', Settings::get_settings( 'verify_comments' ) );
		$this->assertFalse( Onboarding::is_configured() );
	}

	/**
	 * Also while first-run setup waits to be finished.
	 */
	public function test_shown_while_the_setup_is_pending(): void {
		Onboarding::on_activation( false );

		$this->assertTrue( Onboarding::is_pending() );
		$this->assertStringContainsString( 'zerospam-setup-notice', $this->notice() );
	}

	/**
	 * Only for administrators, and only on the Dashboard, Plugins and Zero Spam's screens but the Overview.
	 */
	public function test_who_sees_it_and_where(): void {
		$this->admin_screen( 'plugins' );
		$this->assertNotSame( '', $this->notice() );

		$this->admin_screen( 'edit-post' );
		$this->assertSame( '', $this->notice() );

		foreach ( array( 'zero-spam' => false, 'zero-spam-protection' => true ) as $page => $shown ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short list.
			$GLOBALS['plugin_page'] = $page; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulates the page.
			$this->assertSame( $shown, '' !== $this->notice(), $page );
		}
		$GLOBALS['plugin_page'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the screen.

		$this->admin_screen( 'dashboard' );
		$this->as_role( 'editor' );
		$this->assertSame( '', $this->notice() );
	}

	/**
	 * Not where settings are stored (what is off is the owner's choice), a
	 * check is on, or the next page load turns the checks on by itself.
	 */
	public function test_not_shown_where_it_does_not_apply(): void {
		update_option( 'zerospam_configured', 1 );
		$this->assertSame( '', $this->notice(), 'Set up, everything off.' );
		delete_option( 'zerospam_configured' );

		update_option( 'zero-spam-comments', array( 'verify_comments' => 'enabled' ) );
		$this->assertSame( '', $this->notice(), 'A check is on.' );
		delete_option( 'zero-spam-comments' );

		update_option( Onboarding::OPTION, Onboarding::RECOMMENDED );
		$this->assertSame( '', $this->notice(), 'The checks are about to be turned on.' );
		delete_option( Onboarding::OPTION );

		$this->assertNotSame( '', $this->notice() );
	}

	/**
	 * The button turns the recommended checks on, and nothing that sends visitor data elsewhere.
	 */
	public function test_button_turns_the_checks_on(): void {
		$end = $this->press( 'enable' );

		$this->assertInstanceOf( RedirectException::class, $end );
		$this->assertStringContainsString( 'plugins.php?' . Setup_Notice::RESULT . '=on', $end->getMessage() );
		foreach ( array( 'verify_comments', 'verify_registrations', 'verify_login', 'davidwalsh' ) as $key ) {
			$this->assertSame( 'enabled', Settings::get_settings( $key ), $key );
		}
		foreach ( array( 'zerospam', 'project_honeypot', 'stop_forum_spam', 'share_data' ) as $key ) {
			$this->assertNotSame( 'enabled', Settings::get_settings( $key ), $key );
		}

		$this->assertSame( '', $this->notice() );
		$_GET[ Setup_Notice::RESULT ] = 'on';
		$this->assertStringContainsString( 'The recommended checks are on.', $this->notice() );
	}

	/**
	 * Pressed on an old page after the owner set the site up, the button changes nothing.
	 */
	public function test_button_keeps_the_owners_settings(): void {
		update_option( 'zero-spam-settings', array( 'share_data' => 'disabled' ) );
		update_option( 'zero-spam-comments', array( 'verify_comments' => 'disabled' ) );

		$end = $this->press( 'enable' );

		$this->assertSame( array( 'verify_comments' => 'disabled' ), get_option( 'zero-spam-comments' ) );
		$this->assertStringContainsString( Setup_Notice::RESULT . '=already', $end->getMessage() );
		$_GET[ Setup_Notice::RESULT ] = 'already';
		$html                         = $this->notice();
		$this->assertStringContainsString( 'changed nothing', $html );
		$this->assertStringNotContainsString( 'checks are on', $html );
	}

	/**
	 * 5.x could store one module's settings without marking the site as set up: those are a choice too.
	 */
	public function test_a_stored_module_setting_counts_as_set_up(): void {
		$own = array(
			'verify_comments'      => false,
			'comment_spam_message' => 'My own words',
		);
		update_option( 'zero-spam-comments', $own );

		$this->assertSame( '', $this->notice() );
		$this->press( 'enable' );
		$this->assertSame( $own, get_option( 'zero-spam-comments' ) );
	}

	/**
	 * While another request holds the lock nothing is written, and the page says so.
	 */
	public function test_button_waits_for_another_request(): void {
		$this->assertTrue( \ZeroSpam\Includes\Migrations::acquire_lock( Onboarding::LOCK_OPTION ) );

		$end = $this->press( 'enable' );

		$this->assertStringContainsString( Setup_Notice::RESULT . '=failed', $end->getMessage() );
		$this->assertFalse( Onboarding::is_configured() );
		$_GET[ Setup_Notice::RESULT ] = 'failed';
		$this->assertStringContainsString( 'could not be turned on', $this->notice() );
	}

	/**
	 * Dismissed once, the notice stays away and nothing is turned on.
	 */
	public function test_dismissal(): void {
		$this->assertInstanceOf( RedirectException::class, $this->press( 'dismiss' ) );

		$this->assertSame( '', $this->notice() );
		$this->assertFalse( Onboarding::is_configured() );
	}

	/**
	 * A bad nonce or a missing capability changes nothing.
	 */
	public function test_handler_checks_nonce_and_capability(): void {
		$this->assertInstanceOf( WPDieException::class, $this->press( 'enable', 'site', 'wrong' ) );
		$this->assertFalse( Onboarding::is_configured() );

		$this->as_role( 'editor' );
		$this->assertInstanceOf( WPDieException::class, $this->press( 'enable' ) );
		$this->assertFalse( Onboarding::is_configured() );
	}

	/**
	 * On a network that nobody set up, the network administrator turns the
	 * checks on for every site at once, as defaults without a lock.
	 *
	 * @group ms-required
	 */
	public function test_network_notice(): void {
		$site  = self::factory()->blog->create();
		$admin = self::factory()->user->create();
		grant_super_admin( $admin );
		wp_set_current_user( $admin );
		update_site_option( 'active_sitewide_plugins', array( ZEROSPAM_PLUGIN_BASE => time() ) );

		$this->admin_screen( 'dashboard-network' );
		$this->assertStringContainsString( 'value="network"', $this->notice() );

		$before = get_num_queries();
		$this->notice();
		$this->assertLessThanOrEqual( 1, get_num_queries() - $before, 'The second page does not read every site again.' );

		$this->press( 'enable', 'network' );
		$this->admin_screen( 'dashboard-network' );
		$this->assertSame( '', $this->notice() );

		// Pressed twice: the second press changes nothing and still gets an answer.
		$this->assertStringContainsString( Setup_Notice::RESULT . '=already', $this->press( 'enable', 'network' )->getMessage() );
		$this->admin_screen( 'dashboard-network' );
		$_GET[ Setup_Notice::RESULT ] = 'already';
		$this->assertStringContainsString( 'changed nothing', $this->notice() );
		unset( $_GET[ Setup_Notice::RESULT ] );

		$store = get_site_option( Network_Settings::META_KEY )['settings'];
		$this->assertSame( 'enabled', $store['verify_comments']['value'] );
		$this->assertFalse( $store['verify_comments']['locked'] );
		$this->assertArrayNotHasKey( 'zerospam', $store );

		$entry = (array) ( new Network_Settings_Manager() )->get_audit_log()[0];
		$this->assertSame( $admin, (int) $entry['user_id'] );

		switch_to_blog( $site );
		$this->assertSame( 'enabled', Settings::get_settings( 'verify_comments' ) );
		$this->admin_screen( 'dashboard' );
		$this->assertSame( '', $this->notice(), 'The site follows the network.' );
		restore_current_blog();
	}

	/**
	 * A network where one site has settings gets no network notice, and its
	 * button changes nothing. A site administrator cannot press it.
	 *
	 * @group ms-required
	 */
	public function test_network_with_a_running_site_is_left_alone(): void {
		$own = self::factory()->blog->create();
		switch_to_blog( $own );
		update_option( 'zero-spam-comments', array( 'verify_comments' => 'enabled' ) );
		restore_current_blog();
		update_site_option( 'active_sitewide_plugins', array( ZEROSPAM_PLUGIN_BASE => time() ) );

		$this->assertInstanceOf( WPDieException::class, $this->press( 'enable', 'network' ), 'A site administrator.' );

		$admin = self::factory()->user->create();
		grant_super_admin( $admin );
		wp_set_current_user( $admin );
		$this->admin_screen( 'dashboard-network' );
		$this->assertSame( '', $this->notice() );
		$this->press( 'enable', 'network' );
		$this->assertFalse( get_site_option( Network_Settings::META_KEY ) );
	}

	/**
	 * The network notice is dismissed for the network, not for its sites.
	 *
	 * @group ms-required
	 */
	public function test_network_dismissal(): void {
		$admin = self::factory()->user->create();
		grant_super_admin( $admin );
		wp_set_current_user( $admin );
		update_site_option( 'active_sitewide_plugins', array( ZEROSPAM_PLUGIN_BASE => time() ) );

		$this->press( 'dismiss', 'network' );

		$this->admin_screen( 'plugins-network' );
		$this->assertSame( '', $this->notice() );
		$this->admin_screen( 'dashboard' );
		$this->assertNotSame( '', $this->notice() );
	}
}
