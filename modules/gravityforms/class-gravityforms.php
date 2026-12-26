<?php
/**
 * Gravity Forms plugin integration module
 *
 * Malicious user detection techniques available:
 *
 * 1. Zero Spam honeypot field
 * 2. David Walsh technique
 *
 * @package ZeroSpam
 */

namespace ZeroSpam\Modules\GravityForms;

// Security Note: Blocks direct access to the plugin PHP files.
defined( 'ABSPATH' ) || die();

/**
 * Gravity Forms
 */
class GravityForms {
	/**
	 * Constructor
	 */
	public function __construct() {
		add_filter( 'zerospam_settings', array( $this, 'settings' ), 10, 2 );
		add_action( 'init', array( $this, 'init' ) );
		add_filter( 'zerospam_log_secret_fields', array( $this, 'secret_fields' ), 10, 3 );
	}

	/**
	 * Names the password and card fields of the logged form, which Gravity Forms submits as `input_{id}`.
	 *
	 * Runs for each blocked submission, and for entries logged before 6.0.4.
	 *
	 * @since 6.0.4
	 *
	 * @param string[] $names   Names of the fields that must not be logged.
	 * @param string   $type    Log type.
	 * @param array    $details Details of the detection.
	 * @return string[]
	 */
	public function secret_fields( $names, $type, $details ) {
		if ( 'gravityforms' !== $type || empty( $details['gform_submit'] ) || ! is_scalar( $details['gform_submit'] ) || ! class_exists( '\\GFAPI' ) ) {
			return $names;
		}

		$form = \GFAPI::get_form( absint( $details['gform_submit'] ) );

		foreach ( is_array( $form ) && ! empty( $form['fields'] ) ? $form['fields'] : array() as $field ) {
			if ( ! is_object( $field ) || empty( $field->id ) || ! in_array( $field->type ?? '', \ZeroSpam\Includes\Log_Privacy::SECRET_TYPES, true ) ) {
				continue;
			}

			// Also its parts: the confirmation, or the number, date and code of a card.
			$prefix = 'input_' . $field->id;
			foreach ( array_keys( $details ) as $name ) {
				if ( $prefix === $name || 0 === strpos( (string) $name, $prefix . '_' ) ) {
					$names[] = (string) $name;
				}
			}
		}

		return $names;
	}

	/**
	 * Fires after WordPress has finished loading but before any headers are sent.
	 */
	public function init() {
		add_filter( 'zerospam_setting_sections', array( $this, 'sections' ) );
		add_filter( 'zerospam_types', array( $this, 'types' ), 10, 1 );

		if (
			'enabled' === \ZeroSpam\Core\Settings::get_settings( 'verify_gravityforms' ) &&
			\ZeroSpam\Core\Access::process()
		) {
			// Adds Zero Spam's honeypot field.
			add_filter( 'gform_form_tag', array( $this, 'add_honeypot' ), 60, 2 );

			// Processes the form.
			add_action( 'gform_abort_submission_with_confirmation', array( $this, 'process_form' ), 10, 2 );
			add_filter( 'gform_confirmation', array( $this, 'confirmation_message' ), 10, 4 );

			// Load David Walsh scripts.
			if ( 'enabled' === \ZeroSpam\Core\Settings::get_settings( 'davidwalsh' ) ) {
				add_action( 'gform_enqueue_scripts', array( $this, 'add_scripts' ), 10 );
			}
		}
	}

	/**
	 * Add to the types array
	 *
	 * @param array $types Array of available detection types.
	 */
	public function types( $types ) {
		$types['gravityforms'] = array(
			'label' => __( 'Gravity Forms', 'zero-spam' ),
			'color' => '#f15a29',
		);

		return $types;
	}

	/**
	 * Admin section
	 *
	 * @param array $sections Array of available setting sections.
	 */
	public function sections( $sections ) {
		$sections['gravityforms'] = array(
			'title'    => __( 'Gravity Forms', 'zero-spam' ),
			'supports' => array( 'honeypot', 'davidwalsh', 'email', 'words' ),
		);

		return $sections;
	}

	/**
	 * Load the David Walsh scripts for Gravity Forms.
	 *
	 * @see https://docs.gravityforms.com/gform_enqueue_scripts/
	 */
	public function add_scripts() {
		// Trigger the custom action to enqueue the David Walsh script.
		do_action( 'zerospam_gravityforms_scripts' );
	}


	/**
	 * Adds Zero Spam's honeypot field.
	 *
	 * @see https://docs.gravityforms.com/gform_form_tag/#h-add-hidden-input
	 *
	 * @param string $form_tag The string containing the <form> tag.
	 * @param array  $form     The current form object to be filtered.
	 */
	public function add_honeypot( $form_tag, $form ) {
		unset( $form ); // Passed by Gravity Forms; not needed here.

		$form_tag .= \ZeroSpam\Core\Utilities::honeypot_field();

		return $form_tag;
	}

	/**
	 * Replaces the confirmation of an entry that was not saved or is spam
	 * with the detection message.
	 *
	 * @param string|array $confirmation The confirmation message or redirect.
	 * @param array        $form         The form.
	 * @param array        $entry        The entry.
	 * @param bool         $ajax         Whether the form is submitted with AJAX.
	 * @return string|array
	 */
	public function confirmation_message( $confirmation, $form, $entry, $ajax ) {
		unset( $form, $ajax ); // Passed by Gravity Forms; not needed here.

		if ( empty( $entry ) || rgar( $entry, 'status' ) === 'spam' ) {
			$error_message = \ZeroSpam\Core\Utilities::detection_message( 'gravityforms_spam_message' );

			return $error_message;
		}

		return $confirmation;
	}

	/**
	 * Processes a Gravity Forms submission.
	 *
	 * @param boolean    $do_abort Indicates if the submission should abort without saving the entry.
	 * @param FormObject $form     The form currently being processed.
	 */
	public function process_form( $do_abort, $form ) {
		unset( $form ); // Passed by Gravity Forms; the submission is read from $_POST.

		// If submission is already marked to be aborted early, don't change it.
		if ( $do_abort ) {
			return true;
		}

		// @codingStandardsIgnoreLine
		$post = \ZeroSpam\Core\Utilities::sanitize_array( $_POST );

		// Check Zero Spam's honeypot field.
		$honeypot_field_name = \ZeroSpam\Core\Utilities::get_honeypot();

		// Create the details array for logging & sharing data.
		$details = $post;

		$details['type'] = 'gravityforms';

		// Begin validation checks.
		$validation_errors = array();

		// @codingStandardsIgnoreLine
		if ( isset( $post[ $honeypot_field_name ] ) && ! empty( $post[ $honeypot_field_name ] ) ) {
			// Failed the honeypot check.
			$validation_errors[] = 'honeypot';
		}

		// Check submitted fields for blocked email domains and disallowed words.
		$check_blocked_emails = 'enabled' === \ZeroSpam\Core\Settings::get_settings( 'verify_gravityforms_blocked_email_domains' );
		$check_disallowed     = 'enabled' === \ZeroSpam\Core\Settings::get_settings( 'verify_gravityforms_disallowed_words' );

		if ( $check_blocked_emails || $check_disallowed ) {
			// Extract only user-input fields (input_X or input_X_Y naming).
			$user_fields = array();
			foreach ( $post as $key => $value ) {
				if ( is_string( $value ) && 0 === strpos( $key, 'input_' ) ) {
					$user_fields[ $key ] = $value;
				}
			}

			$field_errors      = \ZeroSpam\Core\Utilities::check_fields_for_spam( $user_fields, $check_blocked_emails, $check_disallowed );
			$validation_errors = array_merge( $validation_errors, $field_errors );
		}

		// Fire hook for additional validation (ex. David Walsh).
		if ( 'enabled' === \ZeroSpam\Core\Settings::get_settings( 'davidwalsh' ) ) {
			$filtered_errors = apply_filters( 'zerospam_preprocess_gravityforms_submission', array(), $post, 'gravityforms_spam_message' );

			if ( ! empty( $filtered_errors ) ) {
				foreach ( $filtered_errors as $key => $message ) {
					$validation_errors[] = str_replace( 'zerospam_', '', $key );
				}
			}
		}

		if ( ! empty( $validation_errors ) ) {
			do_action( 'zero_spam_detection', $details, $validation_errors );
			$do_abort = true;

			// Failed validations, log & send details if enabled.
			foreach ( $validation_errors as $key => $fail ) {
				$details['failed'] = $fail;

				// Log the detection if enabled.
				if ( 'enabled' === \ZeroSpam\Core\Settings::get_settings( 'log_blocked_gravityforms' ) ) {
					\ZeroSpam\Includes\DB::log( 'gravityforms', $details );
				}

				// Share the detection if enabled.
				if ( 'enabled' === \ZeroSpam\Core\Settings::get_settings( 'share_data' ) ) {
					do_action( 'zerospam_share_detection', $details );
				}
			}
		}

		return $do_abort;
	}

	/**
	 * Admin settings
	 *
	 * @param array $settings Array of available settings.
	 */
	public function settings( $settings ) {
		$options = get_option( 'zero-spam-gravityforms' );

		$settings['verify_gravityforms'] = array(
			'title'       => __( 'Protect Gravity Forms submissions', 'zero-spam' ),
			'desc'        => __( 'Stop spam from Gravity Forms (requires version 2.7 or newer).', 'zero-spam' ),
			'section'     => 'gravityforms',
			'module'      => 'gravityforms',
			'type'        => 'checkbox',
			'options'     => array(
				'enabled' => false,
			),
			'value'       => ! empty( $options['verify_gravityforms'] ) ? $options['verify_gravityforms'] : false,
			'recommended' => 'enabled',
		);

		$message                               = __( 'We were unable to process your submission due to possible malicious activity.', 'zero-spam' );
		$settings['gravityforms_spam_message'] = array(
			'title'       => __( 'Flagged message', 'zero-spam' ),
			'desc'        => __( 'The message shown when Gravity Forms detects spam.', 'zero-spam' ),
			'section'     => 'gravityforms',
			'module'      => 'gravityforms',
			'type'        => 'text',
			'field_class' => 'large-text',
			'placeholder' => $message,
			'value'       => ! empty( $options['gravityforms_spam_message'] ) ? $options['gravityforms_spam_message'] : $message,
			'recommended' => $message,
		);

		$settings['verify_gravityforms_blocked_email_domains'] = array(
			'title'       => __( 'Check blocked email domains', 'zero-spam' ),
			'desc'        => __( 'Block Gravity Forms submissions containing email addresses from blocked domains.', 'zero-spam' ),
			'section'     => 'gravityforms',
			'module'      => 'gravityforms',
			'type'        => 'checkbox',
			'options'     => array(
				'enabled' => false,
			),
			'value'       => ! empty( $options['verify_gravityforms_blocked_email_domains'] ) ? $options['verify_gravityforms_blocked_email_domains'] : false,
			'recommended' => 'enabled',
		);

		$settings['verify_gravityforms_disallowed_words'] = array(
			'title'       => __( 'Check disallowed words', 'zero-spam' ),
			'desc'        => __( 'Block Gravity Forms submissions containing words from the WordPress disallowed words list.', 'zero-spam' ),
			'section'     => 'gravityforms',
			'module'      => 'gravityforms',
			'type'        => 'checkbox',
			'options'     => array(
				'enabled' => false,
			),
			'value'       => ! empty( $options['verify_gravityforms_disallowed_words'] ) ? $options['verify_gravityforms_disallowed_words'] : false,
			'recommended' => 'enabled',
		);

		$settings['log_blocked_gravityforms'] = array(
			'title'       => __( 'Log blocked Gravity Form submissions', 'zero-spam' ),
			'section'     => 'gravityforms',
			'module'      => 'gravityforms',
			'type'        => 'checkbox',
			'desc'        => __( 'Keep a record of blocked Gravity Forms submissions.', 'zero-spam' ),
			'options'     => array(
				'enabled' => false,
			),
			'value'       => ! empty( $options['log_blocked_gravityforms'] ) ? $options['log_blocked_gravityforms'] : false,
			'recommended' => 'enabled',
		);

		return $settings;
	}
}
