<?php
/**
 * Tests for the Elementor Pro forms module.
 *
 * @package ZeroSpam\Tests
 */

declare( strict_types=1 );

use ZeroSpam\Core\Settings;
use ZeroSpam\Modules\DavidWalsh\DavidWalsh;
use ZeroSpam\Modules\Elementor\Elementor;
use ZeroSpam\Plugin;
use ZeroSpam\Tests\TestCase;

/**
 * The module loads only with Elementor Pro, and its validators stop spam
 * through Elementor Pro's Ajax_Handler the way Elementor Pro expects.
 *
 * Elementor Pro is not installed in the test environment: its form record
 * and AJAX handler are replaced by small recording doubles.
 *
 * @covers \ZeroSpam\Modules\Elementor\Elementor
 * @covers \ZeroSpam\Plugin
 */
class Test_Elementor extends TestCase {

	/**
	 * Elementor Pro's main plugin file, as is_plugin_active() sees it.
	 */
	const ELEMENTOR_PRO = 'elementor-pro/elementor-pro.php';

	/**
	 * Clears the submitted form data.
	 */
	public function tear_down(): void {
		$_POST = array();

		parent::tear_down();
	}

	/**
	 * Marks Elementor Pro as active (restored with the database after the test).
	 */
	private function activate_elementor_pro(): void {
		update_option( 'active_plugins', array_merge( (array) get_option( 'active_plugins', array() ), array( self::ELEMENTOR_PRO ) ) );
	}

	/**
	 * Runs Plugin::init_modules() again, as it runs when the plugin loads.
	 */
	private function run_init_modules(): void {
		$method = new ReflectionMethod( Plugin::class, 'init_modules' );
		$method->invoke( Plugin::instance() );
	}

	/**
	 * Every hook callback that belongs to an Elementor module instance.
	 *
	 * @return string[] Hook names.
	 */
	private function hooks_with_elementor_callbacks(): array {
		global $wp_filter;

		$hooks = array();
		foreach ( $wp_filter as $hook_name => $hook ) {
			foreach ( $hook->callbacks as $callbacks ) {
				foreach ( $callbacks as $callback ) {
					if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof Elementor ) {
						$hooks[] = (string) $hook_name;
					}
				}
			}
		}

		return $hooks;
	}

	/**
	 * Hooks a fresh module, as WordPress's init would.
	 */
	private function init_module(): Elementor {
		$module = new Elementor();
		$module->init();
		self::reset_static_caches();

		return $module;
	}

	/**
	 * The submission data of the newest Elementor log row, decoded.
	 *
	 * @return array<string, mixed>
	 */
	private function last_elementor_log(): array {
		global $wpdb;

		$json = $wpdb->get_var( $wpdb->prepare( 'SELECT submission_data FROM `' . $this->log_table() . '` WHERE log_type = %s ORDER BY log_id DESC LIMIT 1', 'elementor' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed table name.

		return (array) json_decode( (string) $json, true );
	}

	/**
	 * Enables the module's protection.
	 */
	private function enable(): void {
		$this->set_setting( 'elementor_enabled', 'enabled', 'elementor' );
	}

	/**
	 * A recording stand-in for ElementorPro\Modules\Forms\Classes\Ajax_Handler.
	 */
	private function ajax_handler(): object {
		return new class() {
			/**
			 * Field errors, keyed by field ID ('' for the form).
			 *
			 * @var array<string, string>
			 */
			public array $errors = array();

			/**
			 * Form-level error messages.
			 *
			 * @var string[]
			 */
			public array $messages = array();

			/**
			 * Records a field error.
			 *
			 * @param string $field   Field ID.
			 * @param string $message Message.
			 */
			public function add_error( $field, $message = '' ): self {
				$this->errors[ $field ] = $message;

				return $this;
			}

			/**
			 * Records a form-level message.
			 *
			 * @param string $message Message.
			 */
			public function add_error_message( $message ): self {
				$this->messages[] = $message;

				return $this;
			}
		};
	}

	/**
	 * A stand-in for ElementorPro\Modules\Forms\Classes\Form_Record.
	 */
	private function record(): object {
		return new class() {
			/**
			 * Returns a form setting.
			 *
			 * @param string $setting Setting key.
			 * @return mixed
			 */
			public function get_form_settings( $setting ) {
				return 'form_name' === $setting ? 'Contact' : null;
			}
		};
	}

	/**
	 * A form field as Elementor Pro passes it to the validation hooks.
	 *
	 * @param string $type  Field type.
	 * @param string $value Submitted value.
	 * @return array<string, mixed>
	 */
	private function field( string $type, string $value ): array {
		return array(
			'id'        => 'field_' . $type,
			'type'      => $type,
			'title'     => ucfirst( $type ),
			'value'     => $value,
			'raw_value' => $value,
			'required'  => false,
		);
	}

	/**
	 * Without Elementor Pro (the test environment), the plugin does not load the module.
	 */
	public function test_module_is_not_loaded_without_elementor_pro(): void {
		$this->assertSame( array(), $this->hooks_with_elementor_callbacks(), 'Nothing from the module is hooked after the plugin loaded.' );

		$this->run_init_modules();

		$this->assertSame( array(), $this->hooks_with_elementor_callbacks() );
		$this->assertArrayNotHasKey( 'elementor', apply_filters( 'zerospam_setting_sections', array() ) );
	}

	/**
	 * With Elementor Pro active, the plugin loads the module.
	 */
	public function test_module_is_loaded_with_elementor_pro(): void {
		$this->activate_elementor_pro();

		$this->run_init_modules();

		$this->assertSame( array( 'init', 'zerospam_settings', 'zerospam_log_secret_fields' ), $this->hooks_with_elementor_callbacks() );
	}

	/**
	 * The module registers its section and settings, stored in zero-spam-elementor.
	 */
	public function test_registers_settings_section(): void {
		$this->activate_elementor_pro();
		$this->init_module();

		$sections = apply_filters( 'zerospam_setting_sections', array() );
		$this->assertArrayHasKey( 'elementor', $sections );
		$this->assertArrayNotHasKey( 'icon', $sections['elementor'], 'The 5.x section icons were removed in 6.0.0.' );

		$registry = Settings::get_settings();
		foreach ( array( 'elementor_enabled', 'elementor_flagged_msg', 'elementor_log_flagged_attempts' ) as $key ) {
			$this->assertSame( 'elementor', $registry[ $key ]['module'] ?? null, "{$key} is stored in zero-spam-elementor." );
			$this->assertSame( 'elementor', $registry[ $key ]['section'] ?? null, "{$key} is in the Elementor section." );
		}

		$this->assertArrayHasKey( 'elementor', apply_filters( 'zerospam_types', array() ) );
	}

	/**
	 * Form validation is only hooked when protection is enabled.
	 */
	public function test_validation_is_hooked_only_when_enabled(): void {
		$module = $this->init_module();
		$this->assertFalse( has_action( 'elementor_pro/forms/validation/text', array( $module, 'validate_text' ) ) );

		$this->enable();
		$module = $this->init_module();

		$this->assertSame( 10, has_action( 'elementor_pro/forms/validation/email', array( $module, 'validate_email' ) ) );
		$this->assertSame( 10, has_action( 'elementor_pro/forms/validation/text', array( $module, 'validate_text' ) ) );
		$this->assertSame( 10, has_action( 'elementor_pro/forms/validation/textarea', array( $module, 'validate_text' ) ) );
		$this->assertFalse( has_action( 'elementor_pro/forms/validation/html', array( $module, 'validate_text' ) ), 'HTML fields carry no visitor input.' );
	}

	/**
	 * A disallowed word in a text field is rejected on that field, with the message escaped, and logged.
	 */
	public function test_disallowed_word_is_rejected_and_logged(): void {
		update_option( 'disallowed_keys', 'cheap-pills' );
		$this->set_setting( 'elementor_flagged_msg', '<b>Blocked</b>', 'elementor' );
		$this->set_setting( 'elementor_log_flagged_attempts', 'enabled', 'elementor' );
		$module  = $this->init_module();
		$handler = $this->ajax_handler();

		$module->validate_text( $this->field( 'textarea', 'Buy cheap-pills now' ), $this->record(), $handler );

		$this->assertSame( array( 'field_textarea' => '&lt;b&gt;Blocked&lt;/b&gt;' ), $handler->errors );
		$this->assertSame( 1, $this->count_log_rows( array( 'log_type' => 'elementor' ) ) );
	}

	/**
	 * Clean text passes.
	 */
	public function test_clean_text_passes(): void {
		update_option( 'disallowed_keys', 'cheap-pills' );
		$handler = $this->ajax_handler();

		( new Elementor() )->validate_text( $this->field( 'text', 'Hello there' ), $this->record(), $handler );

		$this->assertSame( array(), $handler->errors );
	}

	/**
	 * An email on a blocked domain is rejected; others pass.
	 */
	public function test_blocked_email_domain_is_rejected_and_logged(): void {
		update_option( 'zerospam_blocked_email_domains', "spam.test\n" );
		$this->set_setting( 'elementor_flagged_msg', 'Spam & <i>bots</i>', 'elementor' );
		$this->set_setting( 'elementor_log_flagged_attempts', 'enabled', 'elementor' );
		$module  = $this->init_module();
		$handler = $this->ajax_handler();

		$module->validate_email( $this->field( 'email', 'someone@example.org' ), $this->record(), $handler );
		$this->assertSame( array(), $handler->errors );
		$this->assertSame( 0, $this->count_log_rows( array( 'log_type' => 'elementor' ) ) );

		$module->validate_email( $this->field( 'email', 'bot@spam.test' ), $this->record(), $handler );
		$this->assertSame( array( 'field_email' => 'Spam &amp; &lt;i&gt;bots&lt;/i&gt;' ), $handler->errors );

		$this->assertSame( 1, $this->count_log_rows( array( 'log_type' => 'elementor' ) ) );
		$logged = $this->last_elementor_log();
		$this->assertSame( 'blocked_email_domain', $logged['failed'] ?? null );
		$this->assertSame(
			array(
				'form'  => 'Contact',
				'field' => 'field_email',
				'value' => 'bot@spam.test',
			),
			$logged['data'] ?? null
		);
	}

	/**
	 * A submission without a valid David Walsh token is stopped, not just given a message, and logged.
	 */
	public function test_missing_david_walsh_token_stops_submission(): void {
		$this->set_setting( 'elementor_log_flagged_attempts', 'enabled', 'elementor' );
		$module     = $this->init_module();
		$davidwalsh = ( new ReflectionClass( DavidWalsh::class ) )->newInstanceWithoutConstructor();
		add_filter( 'zerospam_preprocess_elementor_submission', array( $davidwalsh, 'validate_post' ), 10, 3 );
		$handler = $this->ajax_handler();

		$_POST = array( 'form_fields' => array( 'name' => 'Bot' ) );
		$module->validate_davidwalsh( $this->record(), $handler );

		$this->assertNotSame( array(), $handler->errors, 'Elementor Pro only stops a submission that has errors.' );
		$this->assertCount( 1, $handler->messages );

		$this->assertSame( 1, $this->count_log_rows( array( 'log_type' => 'elementor' ) ) );
		$logged = $this->last_elementor_log();
		$this->assertSame( 'david_walsh', $logged['failed'] ?? null );
		$this->assertSame( 'Contact', $logged['data']['form'] ?? null );
		$this->assertSame( array( 'name' => 'Bot' ), $logged['data']['post']['form_fields'] ?? null );
	}

	/**
	 * On Elementor pages, the module asks the David Walsh module to enqueue its script.
	 */
	public function test_add_scripts_enqueues_david_walsh_script(): void {
		global $wp_scripts;

		$saved_scripts = $wp_scripts;
		$wp_scripts    = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Fresh registry for this test; restored below.

		try {
			$this->set_setting( 'davidwalsh', 'enabled', 'davidwalsh' );
			$this->enable();

			$davidwalsh = ( new ReflectionClass( DavidWalsh::class ) )->newInstanceWithoutConstructor();
			$davidwalsh->init();
			$davidwalsh->scripts();
			$this->init_module();

			$this->assertFalse( wp_script_is( 'zerospam-davidwalsh', 'enqueued' ) );

			do_action( 'elementor/frontend/after_enqueue_scripts' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Elementor's own hook name.

			$this->assertTrue( wp_script_is( 'zerospam-davidwalsh', 'enqueued' ) );
		} finally {
			$wp_scripts = $saved_scripts; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the registry saved above.
		}
	}

	/**
	 * A submission with a valid David Walsh token passes.
	 */
	public function test_valid_david_walsh_token_passes(): void {
		$davidwalsh = ( new ReflectionClass( DavidWalsh::class ) )->newInstanceWithoutConstructor();
		add_filter( 'zerospam_preprocess_elementor_submission', array( $davidwalsh, 'validate_post' ), 10, 3 );
		$handler = $this->ajax_handler();

		$_POST = array(
			'form_fields'              => array( 'name' => 'Person' ),
			'zerospam_david_walsh_key' => DavidWalsh::generate_token(),
		);
		( new Elementor() )->validate_davidwalsh( $this->record(), $handler );

		$this->assertSame( array(), $handler->errors );
		$this->assertSame( array(), $handler->messages );
	}
}
