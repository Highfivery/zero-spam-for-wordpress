<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- includes/class-autoloader.php maps Setup_Notice to this file name.
/**
 * Offers the recommended checks where nobody has set Zero Spam up.
 *
 * @package ZeroSpam
 */

declare( strict_types=1 );

namespace ZeroSpam\Core\Admin;

// Security Note: Blocks direct access to the plugin PHP files.
defined( 'ABSPATH' ) || die();

/**
 * The notice of a site or network where Zero Spam is active and every check
 * is off because nobody has set it up (Onboarding::needs_setup() and
 * network_needs_setup()). Nothing is turned on until an administrator
 * presses the button.
 *
 * Shown on the Dashboard and Plugins screens and in Zero Spam's own areas,
 * but not on the Overview, which has the first-run setup and the protection
 * status. A dismissal covers the site (Notices, `setup`) or the network
 * (NETWORK_DISMISSED) for good.
 *
 * @since 6.1.1
 */
final class Setup_Notice {

	/**
	 * Action (admin-post and nonce) of the notice's buttons.
	 */
	const ACTION = 'zerospam_setup_notice';

	/**
	 * ID of the site notice in Notices.
	 */
	const NOTICE_ID = 'setup';

	/**
	 * Network option set once the network notice is dismissed.
	 */
	const NETWORK_DISMISSED = 'zerospam_network_setup_dismissed';

	/**
	 * Site transient (plus the network ID) with whether the network needs
	 * setup: `yes` or `no`. The answer reads every site's options.
	 */
	const NETWORK_CACHE = 'zerospam_network_needs_setup_';

	/**
	 * Query argument of the page the button returns to: `on`, `already` or `failed`.
	 */
	const RESULT = 'zerospam-setup';

	/**
	 * Hooks the notices and their buttons.
	 */
	public function __construct() {
		add_action( 'admin_notices', array( $this, 'render' ) );
		add_action( 'network_admin_notices', array( $this, 'render' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
		add_filter( 'removable_query_args', array( $this, 'removable_query_args' ) );
	}

	/**
	 * Removes the result from the address bar, so a reload does not repeat it.
	 *
	 * @param string[] $args Query arguments.
	 * @return string[]
	 */
	public function removable_query_args( $args ) {
		$args[] = self::RESULT;

		return $args;
	}

	/**
	 * Prints the notice, or the result of its button.
	 */
	public function render(): void {
		$network = is_network_admin();

		if ( ! current_user_can( $network ? 'manage_network_options' : 'manage_options' ) || ! self::is_screen() ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only chooses which message to show.
		$result = isset( $_GET[ self::RESULT ] ) && is_string( $_GET[ self::RESULT ] ) ? sanitize_key( wp_unslash( $_GET[ self::RESULT ] ) ) : '';

		$due = self::is_due( $network );

		if ( ! $due ) {
			// Failed, but no longer due: another request or administrator was first.
			if ( in_array( $result, array( 'on', 'already', 'failed' ), true ) ) {
				$this->render_result( $network, 'on' === $result );
			}
			return;
		}

		$text = $network
			? __( 'Zero Spam is active on this network, but its spam checks are off because nobody has set it up. Comments, registrations, logins and forms are not checked for spam.', 'zero-spam' )
			: __( 'Zero Spam is active, but its spam checks are off because nobody has set it up. Comments, registrations, logins and forms are not checked for spam.', 'zero-spam' );
		$more = $network
			? __( 'The recommended checks run on your own server. The button also turns on the other recommended settings, such as the log of blocked visitors. They become the default for every site, and each site can still change them.', 'zero-spam' )
			: __( 'The recommended checks run on your own server. The button also turns on the other recommended settings, such as the log of blocked visitors. You can change them at any time.', 'zero-spam' );
		$url  = $network ? network_admin_url( 'admin.php?page=' . Admin_App::NETWORK_SLUG . '&tab=settings' ) : admin_url( Onboarding::is_pending() ? 'admin.php?page=zero-spam' : 'admin.php?page=zero-spam-protection' );
		?>
		<div class="notice notice-warning" id="zerospam-setup-notice">
			<?php if ( 'failed' === $result ) : ?>
				<p role="alert"><strong><?php esc_html_e( 'The checks could not be turned on. Please try again, or choose the settings yourself.', 'zero-spam' ); ?></strong></p>
			<?php endif; ?>
			<p><strong><?php esc_html_e( 'Zero Spam:', 'zero-spam' ); ?></strong> <?php echo esc_html( $text ); ?></p>
			<p><?php echo esc_html( $more ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
				<input type="hidden" name="scope" value="<?php echo $network ? 'network' : 'site'; ?>">
				<?php wp_nonce_field( self::ACTION ); ?>
				<p>
					<button type="submit" name="do" value="enable" class="button button-primary"><?php esc_html_e( 'Turn on recommended checks', 'zero-spam' ); ?></button>
					<a href="<?php echo esc_url( $url ); ?>" class="button button-secondary"><?php esc_html_e( 'Choose settings myself', 'zero-spam' ); ?></a>
					<button type="submit" name="do" value="dismiss" class="button button-secondary" aria-label="<?php esc_attr_e( 'Dismiss the Zero Spam setup notice', 'zero-spam' ); ?>"><?php esc_html_e( 'Dismiss', 'zero-spam' ); ?></button>
				</p>
			</form>
		</div>
		<?php
	}

	/**
	 * Turns the recommended checks on, or dismisses the notice (admin-post handler).
	 */
	public function handle(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked below; the scope only decides which capability is needed.
		$network = is_multisite() && isset( $_POST['scope'] ) && 'network' === $_POST['scope'];
		$enable  = isset( $_POST['do'] ) && 'enable' === $_POST['do'];
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( ! current_user_can( $network ? 'manage_network_options' : 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'zero-spam' ), 403 );
		}

		check_admin_referer( self::ACTION );

		$result = null;
		if ( $enable ) {
			$result = $network ? Onboarding::turn_on_for_network() : Onboarding::turn_on_for_site();
			if ( $network ) {
				delete_site_transient( self::NETWORK_CACHE . get_current_network_id() );
			}
		} elseif ( $network ) {
			update_site_option( self::NETWORK_DISMISSED, 1 );
		} else {
			Notices::dismiss( self::NOTICE_ID );
		}

		$back = wp_get_referer();
		$back = $back ? $back : ( $network ? network_admin_url() : admin_url() );
		$back = remove_query_arg( self::RESULT, $back );

		wp_safe_redirect( null === $result ? $back : add_query_arg( self::RESULT, $result, $back ) );
		exit;
	}

	/**
	 * Says what the button did, on a site or network that is set up.
	 *
	 * @param bool $network   Whether it was pressed for the network.
	 * @param bool $turned_on Whether it turned the checks on; if not, somebody else set Zero Spam up first.
	 */
	private function render_result( bool $network, bool $turned_on ): void {
		if ( $turned_on ) {
			$text = __( 'The recommended checks are on. Services that send visitor data elsewhere stay off until you turn them on.', 'zero-spam' );
		} else {
			$text = $network
				? __( 'This network, or one of its sites, already has Zero Spam settings, so the button changed nothing.', 'zero-spam' )
				: __( 'Zero Spam is already set up on this site, so the button changed nothing.', 'zero-spam' );
		}

		$url = $network ? network_admin_url( 'admin.php?page=' . Admin_App::NETWORK_SLUG . '&tab=settings' ) : admin_url( 'admin.php?page=zero-spam-protection' );
		?>
		<div class="notice <?php echo $turned_on ? 'notice-success' : 'notice-info'; ?> is-dismissible" id="zerospam-setup-notice" role="status">
			<p>
				<strong><?php esc_html_e( 'Zero Spam:', 'zero-spam' ); ?></strong>
				<?php echo esc_html( $text ); ?>
				<a href="<?php echo esc_url( $url ); ?>"><?php esc_html_e( 'Review the settings', 'zero-spam' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Whether the notice is due and was not dismissed. The cheapest questions
	 * come first; the network's answer is cached for an hour, and the button
	 * asks again before it changes anything.
	 *
	 * @param bool $network Whether to answer for the network.
	 */
	private static function is_due( bool $network ): bool {
		if ( ! $network ) {
			return ! Onboarding::is_configured() && null === Notices::dismissed( self::NOTICE_ID ) && Onboarding::needs_setup();
		}

		if ( get_site_option( self::NETWORK_DISMISSED ) || ! is_plugin_active_for_network( ZEROSPAM_PLUGIN_BASE ) || Onboarding::network_has_settings() ) {
			return false;
		}

		$cache = self::NETWORK_CACHE . get_current_network_id();
		$needs = get_site_transient( $cache );
		if ( ! in_array( $needs, array( 'yes', 'no' ), true ) ) {
			$needs = Onboarding::network_needs_setup() ? 'yes' : 'no';
			set_site_transient( $cache, $needs, HOUR_IN_SECONDS );
		}

		return 'yes' === $needs;
	}

	/**
	 * Whether the current screen shows the notice.
	 */
	private static function is_screen(): bool {
		$area = Admin_App::current_area();
		if ( null !== $area ) {
			return 'overview' !== $area;
		}

		$screen = get_current_screen();

		return $screen && in_array( $screen->id, array( 'dashboard', 'plugins', 'dashboard-network', 'plugins-network' ), true );
	}
}
