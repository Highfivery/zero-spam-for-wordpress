<?php
/**
 * Tests that passwords and card details never stay in the activity log.
 *
 * @package ZeroSpam\Tests
 */

declare( strict_types=1 );

use ZeroSpam\Includes\DB;
use ZeroSpam\Includes\Log_Privacy;
use ZeroSpam\Includes\Migrations;
use ZeroSpam\Modules\Elementor\Elementor;
use ZeroSpam\Modules\FluentForms\FluentForms;
use ZeroSpam\Modules\Formidable\Formidable;
use ZeroSpam\Modules\GravityForms\GravityForms;
use ZeroSpam\Modules\WooCommerce\WooCommerce;
use ZeroSpam\Tests\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/stubs/form-plugins.php';

/**
 * Before 6.0.4 a blocked WooCommerce registration was logged with its password.
 *
 * @covers \ZeroSpam\Includes\Log_Privacy
 * @covers \ZeroSpam\Includes\DB::log
 * @covers \ZeroSpam\Includes\Migrations::log_secrets
 */
class Test_Log_Privacy extends TestCase {

	/**
	 * The password typed in every test.
	 */
	const SECRET = 'S3cret-horse&"battery';

	/**
	 * Clears the submitted form data.
	 */
	public function tear_down(): void {
		$_POST = array();
		delete_option( 'zerospam_migration_cursor_log_secrets' );

		parent::tear_down();
	}

	/**
	 * The raw submission data of every log entry, oldest first.
	 *
	 * @return string[]
	 */
	private function stored(): array {
		return $GLOBALS['wpdb']->get_col( 'SELECT submission_data FROM `' . $this->log_table() . '` ORDER BY log_id' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed table name.
	}

	/**
	 * Asserts that no log entry holds the secret, in plain or as JSON text.
	 */
	private function assert_no_secret_stored(): void {
		foreach ( $this->stored() as $data ) {
			$this->assertStringNotContainsString( 'S3cret', $data );
			$this->assertStringNotContainsString( '4242', $data );
		}
	}

	/**
	 * A blocked WooCommerce registration keeps the email but not the password.
	 */
	public function test_woocommerce_registration(): void {
		$this->set_setting( 'log_blocked_woocommerce_registrations', 'enabled', 'woocommerce' );
		$_POST = array(
			'email'                                  => 'jane@example.com',
			'password'                               => self::SECRET,
			\ZeroSpam\Core\Utilities::get_honeypot() => 'bot',
		);

		( new WooCommerce() )->process_registration( 'jane', 'jane@example.com', new WP_Error() );

		$stored = $this->stored();
		$this->assertNotEmpty( $stored );
		$this->assert_no_secret_stored();

		$details = json_decode( $stored[0], true );
		$this->assertSame( Log_Privacy::REMOVED, $details['data']['password'] );
		$this->assertSame( 'jane@example.com', $details['data']['email'] );
		$this->assertSame( 'honeypot', $details['failed'] );
	}

	/**
	 * Submissions per form plugin whose field names say nothing, or that are
	 * nested in JSON. Each holds SECRET or a 4242 card number.
	 *
	 * @return array<string, array{string, array<string, mixed>}>
	 */
	public static function submissions(): array {
		return array(
			'GiveWP'        => array(
				'givewp',
				array(
					'data' => array(
						'give_first'             => 'Jane',
						'give_user_pass'         => self::SECRET,
						'give_user_pass_confirm' => self::SECRET,
						'card_number'            => '4242 4242 4242 4242',
						'card_cvc'               => '4242',
					),
				),
			),
			'WPForms'       => array(
				'wpforms',
				array(
					array(
						'name'      => 'Choose one',
						'value'     => self::SECRET,
						'value_raw' => self::SECRET,
						'id'        => 2,
						'type'      => 'password',
					),
					array(
						'name'  => 'Name',
						'value' => 'Jane',
						'id'    => 1,
						'type'  => 'text',
					),
				),
			),
			'Gravity Forms' => array(
				'gravityforms',
				array(
					'gform_submit' => '3',
					'input_1'      => 'Jane',
					'input_5'      => self::SECRET,
					'input_5_2'    => self::SECRET,
					'input_6_1'    => '4242424242424242',
				),
			),
			'Formidable'    => array(
				'formidable',
				array(
					'form_id'   => '4',
					'item_meta' => array(
						71        => 'Jane',
						72        => self::SECRET,
						'conf_72' => self::SECRET,
					),
				),
			),
			'Fluent Forms'  => array(
				'fluent_form',
				array(
					'insert_data' => array(
						'response' => wp_json_encode(
							array(
								'who'    => 'Jane',
								'choose' => self::SECRET,
							)
						),
					),
					'data'        => array(
						'who'    => 'Jane',
						'choose' => self::SECRET,
					),
					'form'        => array( 'id' => 9 ),
				),
			),
			'Elementor'     => array(
				'elementor',
				array(
					'data' => array(
						'post' => array(
							'form_id'     => 'abc123',
							'form_fields' => array(
								'who'     => 'Jane',
								'field_1' => self::SECRET,
							),
						),
					),
				),
			),
			'Mailchimp'     => array(
				'mailchimp4wp',
				array(
					'post' => array(
						'NAME'     => 'Jane',
						'PASSWORD' => self::SECRET,
					),
				),
			),
		);
	}

	/**
	 * Sets up the forms the form plugins would have stored, and the modules.
	 *
	 * @param array<string, mixed> $details Details of the submission.
	 * @return array<string, mixed> The details, with the ID of the Elementor page.
	 */
	private function with_forms( array $details ): array {
		new GravityForms();
		new Formidable();
		new FluentForms();
		new Elementor();

		// The Fluent Forms table does not exist here: answer its one query.
		add_filter(
			'query',
			static function ( $query ) {
				return str_contains( (string) $query, 'fluentform_forms' )
					? "SELECT '" . esc_sql( '{"fields":[{"element":"container","columns":[{"fields":[{"element":"input_password","attributes":{"name":"choose"}}]}]}]}' ) . "'"
					: $query;
			}
		);

		if ( isset( $details['data']['post'] ) ) {
			$page = self::factory()->post->create();
			update_post_meta( $page, '_elementor_data', '[{"id":"s1","elements":[{"id":"abc123","settings":{"form_fields":[{"custom_id":"who"},{"custom_id":"field_1","field_type":"password"}]}}]}]' );
			$details['data']['post']['post_id'] = (string) $page;
		}

		return $details;
	}

	/**
	 * New entries are written without secrets, and keep the rest.
	 *
	 * @dataProvider submissions
	 *
	 * @param string               $type    Log type.
	 * @param array<string, mixed> $details Details.
	 */
	public function test_new_entries( string $type, array $details ): void {
		DB::log( $type, $this->with_forms( $details ) );

		$this->assertCount( 1, $this->stored() );
		$this->assert_no_secret_stored();
		$this->assertStringContainsString( 'Jane', $this->stored()[0] );
		$this->assertStringContainsString( Log_Privacy::REMOVED, $this->stored()[0] );
	}

	/**
	 * Entries logged by earlier versions lose their secrets, and keep the rest.
	 *
	 * @dataProvider submissions
	 *
	 * @param string               $type    Log type.
	 * @param array<string, mixed> $details Details.
	 */
	public function test_old_entries( string $type, array $details ): void {
		$this->insert_log_rows(
			1,
			array(
				'log_type'        => $type,
				'submission_data' => wp_json_encode( \ZeroSpam\Core\Utilities::sanitize_array( $this->with_forms( $details ) ) ),
			)
		);
		$this->assertStringContainsString( 'S3cret', $this->stored()[0], 'The old entry must hold the secret first.' );

		$this->assertTrue( ( new Migrations() )->log_secrets() );

		$this->assert_no_secret_stored();
		$this->assertStringContainsString( 'Jane', $this->stored()[0] );
	}

	/**
	 * An entry without secrets keeps its stored text to the byte.
	 */
	public function test_other_entries_are_not_rewritten(): void {
		$data = '{"comment_content":"My password is on the {note}, a [b]","n":{},"failed":"honeypot"}';
		$this->insert_log_rows( 1, array( 'submission_data' => $data ) );

		( new Migrations() )->log_secrets();

		$this->assertSame( array( $data ), $this->stored() );
	}

	/**
	 * A long log is cleaned over several requests, and each entry once.
	 */
	public function test_long_log_is_cleaned_in_batches(): void {
		$this->insert_log_rows( 7, array( 'submission_data' => wp_json_encode( array( 'password' => self::SECRET ) ) ) );
		$migrations                         = new Migrations();
		$migrations->log_secrets_batch_size = 3;

		$this->assertFalse( $migrations->log_secrets() );
		$this->assertStringContainsString( 'S3cret', $this->stored()[6] );
		$this->assertFalse( $migrations->log_secrets() );
		$this->assertTrue( $migrations->log_secrets() );

		$this->assert_no_secret_stored();
		$this->assertFalse( get_option( 'zerospam_migration_cursor_log_secrets' ) );
		$this->assertFalse( get_option( 'zerospam_migration_lock_log_secrets' ) );
	}

	/**
	 * A slow request stops after its time and the next one carries on.
	 */
	public function test_time_budget(): void {
		$this->insert_log_rows( 3, array( 'submission_data' => wp_json_encode( array( 'password' => self::SECRET ) ) ) );
		$migrations                          = new Migrations();
		$migrations->log_secrets_time_budget = 0.0;

		$this->assertFalse( $migrations->log_secrets() );
		$this->assertFalse( $migrations->log_secrets() );
		$this->assertTrue( $migrations->log_secrets() );
		$this->assert_no_secret_stored();
	}

	/**
	 * Another request holding the lock leaves the work for later.
	 */
	public function test_waits_for_another_request(): void {
		add_option( 'zerospam_migration_lock_log_secrets', (string) time(), '', false );

		$this->assertFalse( ( new Migrations() )->log_secrets() );
	}

	/**
	 * Field names that say what they hold, and ones that only look alike.
	 *
	 * @return array<string, array{string, bool}>
	 */
	public static function names(): array {
		$names = array();
		foreach ( array( 'password', 'pwd', 'pass1', 'pass1-text', 'user_pass', 'userPass', 'account_password', 'your-password', 'Passwort', 'reg_password2', 'card_number', 'cardNumber', 'card_cvc', 'cvv', 'card_exp_month', 'stripe-card-number', 'ccv', 'card_code', 'pw', 'user_pw', 'newpass', 'kennwort', 'mot_de_passe', 'cc-exp' ) as $name ) {
			$names[ $name ] = array( $name, true );
		}
		foreach ( array( 'email', 'passenger_name', 'compass', 'passport', 'message', 'card_name', 'discard_number', 'acc_number', 'acc_expiry', 'card_experience', 'failed', 'type', 'input_5', '0' ) as $name ) {
			$names[ $name ] = array( $name, false );
		}

		return $names;
	}

	/**
	 * Names are matched by meaning, not by any "pass" inside them.
	 *
	 * @dataProvider names
	 *
	 * @param string $name   Field name.
	 * @param bool   $secret Whether it is secret.
	 */
	public function test_secret_names( string $name, bool $secret ): void {
		$this->assertSame( $secret, Log_Privacy::is_secret_name( $name ) );
	}

	/**
	 * JSON inside an entry that no longer parses is still cleaned, and an empty
	 * field still shows as empty.
	 */
	public function test_broken_json_and_empty_values(): void {
		$result = Log_Privacy::redact(
			'fluent_form',
			array(
				'response' => '{"who":"Jane","password":"S3cret\\"x","cut":"' . "\t",
				'pwd'      => '',
			)
		);

		$this->assertStringNotContainsString( 'S3cret', $result['response'] );
		$this->assertStringContainsString( '"who":"Jane"', $result['response'] );
		$this->assertSame( '', $result['pwd'] );
	}

	/**
	 * Card parts sent as an array, and JSON with WordPress's slashes.
	 */
	public function test_nested_card_and_slashed_json(): void {
		$result = Log_Privacy::redact(
			'givewp',
			array(
				'card' => array(
					'number' => '4242424242424242',
					'name'   => 'Jane',
				),
				'raw'  => wp_slash( '{"password":"S3cret","who":"Jane"}' ),
			)
		);

		$this->assertSame( Log_Privacy::REMOVED, $result['card']['number'] );
		$this->assertSame( 'Jane', $result['card']['name'] );
		$this->assertStringNotContainsString( 'S3cret', $result['raw'] );
		$this->assertStringContainsString( 'Jane', $result['raw'] );
	}

	/**
	 * A long value made to be slow to read costs no more than its length.
	 *
	 * Regression: escaped quotes took 12 seconds for 160 KB.
	 */
	public function test_crafted_value_is_fast(): void {
		$started = microtime( true );

		foreach ( array( '\\"', '"', '"a":', '"a":"', '\\\\"', '{"', '[' ) as $piece ) {
			Log_Privacy::redact( 'comment', array( 'text' => '{' . str_repeat( $piece, 100000 ) ) );
		}

		$this->assertLessThan( 3.0, microtime( true ) - $started );
	}

	/**
	 * A password in the page address is removed, in new and old entries.
	 */
	public function test_page_address(): void {
		$this->set_request( '/?a=1&password=S3cret&b=2' );
		DB::log( 'blocked', array() );
		$this->insert_log_rows( 1, array( 'page_url' => 'http://example.org/?user%5Bpass%5D=S3cret&b=2' ) );

		( new Migrations() )->log_secrets();

		$urls = $GLOBALS['wpdb']->get_col( 'SELECT page_url FROM `' . $this->log_table() . '` ORDER BY log_id' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed table name.
		$this->assertStringContainsString( 'password=removed', $urls[0] );
		$this->assertStringContainsString( 'b=2', $urls[0] );
		$this->assertSame( 'http://example.org/?user%5Bpass%5D=removed&b=2', $urls[1] );
	}

	/**
	 * An entry too large to decode safely is emptied, and the rest still cleaned.
	 */
	public function test_oversized_entry(): void {
		$this->insert_log_rows( 2, array( 'submission_data' => wp_json_encode( array( 'password' => self::SECRET ) ) ) );
		$migrations                        = new Migrations();
		$migrations->log_secrets_max_bytes = 10;

		$this->assertTrue( $migrations->log_secrets() );
		$this->assertSame( array_fill( 0, 2, '{"data":"[removed]"}' ), $this->stored() );
	}

	/**
	 * A database error leaves the migration pending.
	 */
	public function test_database_error_is_not_done(): void {
		$suppressed = $GLOBALS['wpdb']->suppress_errors();
		$break      = static fn( $query ) => str_starts_with( (string) $query, 'SHOW TABLES' ) ? 'SHOW NONSENSE' : $query;
		add_filter( 'query', $break );

		$done = ( new Migrations() )->log_secrets();

		remove_filter( 'query', $break );
		$GLOBALS['wpdb']->suppress_errors( $suppressed );
		$this->assertFalse( $done );
	}

	/**
	 * A global Elementor form keeps its fields in a template.
	 */
	public function test_elementor_global_form(): void {
		new Elementor();
		$template = self::factory()->post->create();
		$page     = self::factory()->post->create();
		update_post_meta( $template, '_elementor_data', '[{"id":"zzz","settings":{"form_fields":[{"custom_id":"field_1","field_type":"password"}]}}]' );
		update_post_meta( $page, '_elementor_data', '[{"id":"abc123","widgetType":"global","templateID":' . $template . '}]' );

		$result = Log_Privacy::redact(
			'elementor',
			array(
				'data' => array(
					'post' => array(
						'post_id'     => (string) $page,
						'form_id'     => 'abc123',
						'form_fields' => array( 'field_1' => self::SECRET ),
					),
				),
			)
		);

		$this->assertSame( Log_Privacy::REMOVED, $result['data']['post']['form_fields']['field_1'] );
	}

	/**
	 * Undoing a deletion made just before the update does not bring a password back.
	 */
	public function test_undo_restores_without_secrets(): void {
		$this->as_role( 'administrator' );
		$this->insert_log_rows( 1, array( 'submission_data' => wp_json_encode( array( 'password' => self::SECRET ) ) ) );
		$rows = $GLOBALS['wpdb']->get_results( 'SELECT * FROM `' . $this->log_table() . '`', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed table name.
		$GLOBALS['wpdb']->query( 'DELETE FROM `' . $this->log_table() . '`' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed table name.

		$result = \ZeroSpam\Includes\Undo_Store::restore( (string) \ZeroSpam\Includes\Undo_Store::put( 'activity', $rows ) );

		$this->assertSame( 1, $result['restored'] );
		$this->assert_no_secret_stored();
	}
}
