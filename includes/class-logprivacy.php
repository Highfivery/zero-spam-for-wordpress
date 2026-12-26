<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- includes/class-autoloader.php maps Log_Privacy to this file name.
/**
 * Keeps passwords and card details out of the activity log.
 *
 * @package ZeroSpam
 */

declare( strict_types=1 );

namespace ZeroSpam\Includes;

// Security Note: Blocks direct access to the plugin PHP files.
defined( 'ABSPATH' ) || die();

/**
 * Log privacy
 *
 * A blocked submission is logged with what was typed in the form. Passwords
 * and card details must never be part of that. They are recognized by:
 *
 * - the field's name (`password`, `user_pass`, `card_number`, …);
 * - the field's type, where the details carry it (`type` => `password`);
 * - the names a form plugin's module gives through the
 *   `zerospam_log_secret_fields` filter, for forms whose field names say
 *   nothing (`input_5`).
 *
 * @since 6.0.4
 */
class Log_Privacy {

	/**
	 * What a removed value reads in the log.
	 *
	 * @var string
	 */
	public const REMOVED = '[removed]';

	/**
	 * Field types whose values are never logged.
	 *
	 * @var string[]
	 */
	public const SECRET_TYPES = array( 'password', 'input_password', 'creditcard', 'credit-card', 'credit_card' );

	/**
	 * The keys that hold a field's value in details that describe the field.
	 *
	 * @var string[]
	 */
	private const VALUE_KEYS = array( 'value', 'value_raw', 'raw_value', 'default_value' );

	/**
	 * Removes passwords and card details from a detection's details.
	 *
	 * @param string $type    Log type (`woocommerce_registration`, `gravityforms`, …).
	 * @param array  $details Details of the detection.
	 * @return array The details, with REMOVED in place of each secret value.
	 */
	public static function redact( string $type, array $details ): array {
		/**
		 * Filters the names of the submitted fields whose values must not be logged.
		 *
		 * For forms whose field names do not say that they hold a password or
		 * card details. Matching values are removed at any depth.
		 *
		 * @since 6.0.4
		 *
		 * @param string[] $names   Field names.
		 * @param string   $type    Log type.
		 * @param array    $details Details of the detection.
		 */
		$names = apply_filters( 'zerospam_log_secret_fields', array(), $type, $details );
		$names = is_array( $names ) ? array_fill_keys( array_map( 'strval', array_filter( $names, 'is_scalar' ) ), true ) : array();

		return self::redact_array( $details, $names );
	}

	/**
	 * Removes passwords and card details from a stored log entry.
	 *
	 * @param string $type Log type.
	 * @param string $json The entry's `submission_data`.
	 * @return string The same string when it holds no secret.
	 */
	public static function redact_stored( string $type, string $json ): string {
		$details = json_decode( $json, true );

		if ( ! is_array( $details ) ) {
			return self::redact_string( $json, array() );
		}

		$redacted = self::redact( $type, $details );
		if ( $redacted === $details ) {
			return $json;
		}

		$encoded = wp_json_encode( $redacted );

		return false === $encoded ? '' : $encoded;
	}

	/**
	 * Whether a field's name says that it holds a password or card details.
	 *
	 * @param string $name Field name, in any style (`user_pass`, `userPass`, `card-number`).
	 */
	public static function is_secret_name( string $name ): bool {
		$words = strtolower( (string) preg_replace( '/(?<=[a-z0-9])(?=[A-Z])/', '_', $name ) );

		// Whole words: "pass" must not match "passenger" or "compass".
		if ( preg_match( '/(?:^|[^a-z0-9])(?:(?:new|old|user|login|account|confirm|my)?pass|pwd|pw|cvc|cvv|csc|ccv|kennwort|contrasena)\d*(?:[^a-z0-9]|$)/', $words ) ) {
			return true;
		}

		// "card" or "cc" at the start of a word, then the part of the card.
		if ( preg_match( '/(?:^|[^a-z0-9])(?:credit)?(?:card|cc)[^a-z0-9]*(?:number|num|nr|no|code|cvc|cvv|csc|ccv|security|exp|expiry|expiration|expires|expdate|expmonth|expyear)\d*(?:[^a-z0-9]|$)/', $words ) ) {
			return true;
		}

		$joined = (string) preg_replace( '/[^a-z0-9]+/', '', $words );

		return 1 === preg_match( '/passwor[dt]|passwd|passphrase|passcode|motdepasse|securitycode/', $joined );
	}

	/**
	 * Removes secrets from the query string of an address.
	 *
	 * @param string $url Address, as logged.
	 */
	public static function redact_url( string $url ): string {
		return (string) preg_replace_callback(
			'/([?&;])([^=&;?#]++)=([^&#]++)/',
			static function ( array $argument ): string {
				return self::is_secret_name( rawurldecode( $argument[2] ) ) ? $argument[1] . $argument[2] . '=removed' : $argument[0];
			},
			$url
		);
	}

	/**
	 * Removes the secrets of an array, at every depth.
	 *
	 * @param array               $data  Data.
	 * @param array<string, bool> $names  Names of secret fields, as keys.
	 * @param string              $parent_name Name of the field that holds the array (`card` in `card[number]`).
	 */
	private static function redact_array( array $data, array $names, string $parent_name = '' ): array {
		$is_secret_field = isset( $data['type'] ) && is_string( $data['type'] ) && in_array( strtolower( $data['type'] ), self::SECRET_TYPES, true );

		foreach ( $data as $key => $value ) {
			$name = (string) $key;

			if ( isset( $names[ $name ] ) || self::is_secret_name( $name ) || self::is_secret_name( $parent_name . '_' . $name ) || ( $is_secret_field && in_array( $name, self::VALUE_KEYS, true ) ) ) {
				$data[ $key ] = self::is_blank( $value ) ? $value : self::REMOVED;
			} elseif ( is_array( $value ) ) {
				$data[ $key ] = self::redact_array( $value, $names, $name );
			} elseif ( is_string( $value ) ) {
				$data[ $key ] = self::redact_string( $value, $names );
			}
		}

		return $data;
	}

	/**
	 * Removes the secrets of a string that holds JSON (Fluent Forms keeps the
	 * whole submission in one). Any other text is returned as it is.
	 *
	 * @param string              $value Text.
	 * @param array<string, bool> $names Names of secret fields, as keys.
	 */
	private static function redact_string( string $value, array $names ): string {
		if ( ! in_array( substr( ltrim( $value ), 0, 1 ), array( '{', '[' ), true ) ) {
			return $value;
		}

		$text = $value;
		$data = json_decode( $text, true );

		// WordPress adds slashes to submitted data.
		if ( ! is_array( $data ) && str_contains( $text, '\\"' ) ) {
			$text = wp_unslash( $value );
			$data = json_decode( $text, true );
		}

		if ( is_array( $data ) ) {
			$redacted = self::redact_array( $data, $names );

			return $redacted === $data ? $value : (string) wp_json_encode( $redacted );
		}

		// JSON that no longer parses (sanitizing can break it): go by the names.
		// Starts only at a quote that is not escaped, and never backtracks, so
		// the time stays in proportion to the length.
		$redacted = (string) preg_replace_callback(
			'/(?<!\\\\)"((?:[^"\\\\]|\\\\.)*+)"(\s*+:\s*+)"(?:[^"\\\\]|\\\\.)++(?:"|$)/s',
			static function ( array $pair ) use ( $names ): string {
				return isset( $names[ $pair[1] ] ) || self::is_secret_name( $pair[1] )
					? '"' . $pair[1] . '"' . $pair[2] . '"' . self::REMOVED . '"'
					: $pair[0];
			},
			$text
		);

		return $redacted === $text ? $value : $redacted;
	}

	/**
	 * Whether a value is empty, so the log can still show that a field was left empty.
	 *
	 * @param mixed $value Value.
	 */
	private static function is_blank( mixed $value ): bool {
		return null === $value || '' === $value || false === $value || array() === $value;
	}
}
