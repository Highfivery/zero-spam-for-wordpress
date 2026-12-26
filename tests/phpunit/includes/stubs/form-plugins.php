<?php
/**
 * Doubles of the form plugins' field lists, which are not installed in the suite.
 *
 * @package ZeroSpam\Tests
 */

declare( strict_types=1 );

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- Small doubles.
if ( ! class_exists( 'GFAPI' ) ) {
	/**
	 * Gravity Forms' API.
	 */
	class GFAPI {
 // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- Gravity Forms' name.
		/**
		 * Form 3: a text field, a password with confirmation and a card.
		 *
		 * @param int $form_id Form ID.
		 * @return array<string, mixed>|false
		 */
		public static function get_form( $form_id ) {
			return 3 !== $form_id ? false : array(
				'id'     => 3,
				'fields' => array(
					(object) array(
						'id'   => 1,
						'type' => 'text',
					),
					(object) array(
						'id'   => 5,
						'type' => 'password',
					),
					(object) array(
						'id'   => 6,
						'type' => 'creditcard',
					),
				),
			);
		}
	}
}

if ( ! class_exists( 'FrmField' ) ) {
	/**
	 * Formidable's fields.
	 */
	class FrmField {
 // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- Formidable's name.
		/**
		 * Form 4: a text field and a password.
		 *
		 * @param int    $form_id   Form ID.
		 * @param mixed  $limit     Limit.
		 * @param string $inc_embed Whether to include embedded forms.
		 * @return object[]
		 */
		public static function get_all_for_form( $form_id, $limit = '', $inc_embed = 'exclude' ) {
			unset( $limit, $inc_embed );

			return 4 !== $form_id ? array() : array(
				(object) array(
					'id'   => '71',
					'type' => 'text',
				),
				(object) array(
					'id'   => '72',
					'type' => 'password',
				),
			);
		}
	}
}
