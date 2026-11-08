<?php
/**
 * Personal fields of a form entry.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources\Forms;

/**
 * Decides which fields of a form entry are sent to the model as they are,
 * which are replaced by "[provided]" and which are left out.
 *
 * - Personal: e-mail, phone, name, address, website, birth date, uploads,
 *   identifiers… recognised by the field type in its plugin, or by the field
 *   name or label (English and French words). The model learns that the
 *   visitor gave one, never its value.
 * - Left out: hidden fields, anti-spam tokens, captchas, consent boxes and
 *   layout elements: they say nothing about the message.
 *
 * Both lists are filterable:
 *
 * - `sortcapy/forms/personal_types`    (list<string>, Source ID)
 * - `sortcapy/forms/personal_patterns` (list<string> of regular expressions
 *   matched against the field name and label, Source ID)
 * - `sortcapy/forms/is_personal`       (bool, FormField, Source ID): the last word.
 */
final class PersonalData {

	/**
	 * What the model reads instead of a personal value.
	 */
	public const PROVIDED = '[provided]';

	/**
	 * Field types that hold personal data, across CF7, WPForms and Fluent Forms.
	 */
	public const TYPES = array(
		'email',
		'input_email',
		'tel',
		'phone',
		'url',
		'input_url',
		'name',
		'input_name',
		'first_name',
		'last_name',
		'address',
		'address_line_1',
		'address_line_2',
		'file',
		'input_file',
		'file-upload',
		'input_image',
		'password',
		'input_password',
		'signature',
		'ip',
		// Ninja Forms.
		'firstname',
		'lastname',
		'city',
		'zip',
		'liststate',
		'listcountry',
		// Forminator: its other personal types are listed above.
		'upload',
		// Formidable Forms (Pro types, in case the site has them).
		'credit_card',
	);

	/**
	 * Patterns of personal field names and labels (lowercase, with "-" and
	 * "_" read as spaces).
	 */
	public const PATTERNS = array(
		'/e ?mail|courriel/u',
		'/phone|t[ée]l[ée]phone|\btel\b|mobile|portable|\bfax\b|whatsapp/u',
		'/\bname\b|first ?name|last ?name|full ?name|surname|given ?name|family ?name|user ?name|\bnom\b|pr[ée]nom/u',
		'/address|adresse|street|\brue\b|\bcity\b|ville|\bzip\b|postal|post ?code/u',
		'/birth|naissance/u',
		'/website|\burl\b|linkedin/u',
		'/\bip\b|iban|siret|ssn|passport|passeport|social security|s[ée]curit[ée] sociale/u',
	);

	/**
	 * Field types left out of the state.
	 */
	public const DROPPED_TYPES = array(
		'hidden',
		'input_hidden',
		'captcha',
		'recaptcha',
		'hcaptcha',
		'turnstile',
		'cf_turnstile',
		'honeypot',
		'quiz',
		'acceptance',
		'gdpr-checkbox',
		'gdpr_agreement',
		'terms_and_condition',
		'submit',
		'html',
		'custom_html',
		'divider',
		'pagebreak',
		'section_break',
		'content',
		'payment',
		'payment-single',
		'payment-total',
		// Ninja Forms: the anti-spam question, layout, consent.
		'spam',
		'hr',
		'confirm',
		'recaptcha_v3',
		// Forminator.
		'gdprcheckbox',
		'consent',
		'section',
		'page-break',
		'stripe',
		'paypal',
		// Formidable Forms.
		'user_id',
		'break',
		'end_divider',
		'summary',
	);

	/**
	 * An e-mail address anywhere in a text.
	 */
	private const EMAIL_IN_TEXT = '/[^\s@<>()",;:]+@[^\s@<>()",;:]+\.[a-z]{2,}/iu';

	/**
	 * A run that may be a phone number: digits, spaces, dots, dashes and
	 * brackets, with at least PHONE_DIGITS digits (checked by scrub()).
	 */
	private const PHONE_IN_TEXT = '/\+?\(?\d[\d\s().\-\/]{5,}\d/u';

	/**
	 * Fewest digits of a run read as a phone number.
	 */
	public const PHONE_DIGITS = 8;

	/**
	 * Replaces the e-mail addresses in a text by "[provided]".
	 *
	 * @param string $text Text.
	 */
	public static function scrub_emails( string $text ): string {
		return (string) preg_replace( self::EMAIL_IN_TEXT, self::PROVIDED, $text );
	}

	/**
	 * Replaces the e-mail addresses and what may be phone numbers in a text
	 * by "[provided]": for short texts that should hold none (a product or
	 * shipping method name sent with an order).
	 *
	 * @param string $text Text.
	 */
	public static function scrub( string $text ): string {
		return (string) preg_replace_callback(
			self::PHONE_IN_TEXT,
			static fn ( array $found ): string => (int) preg_match_all( '/\d/', $found[0] ) >= self::PHONE_DIGITS ? self::PROVIDED : $found[0],
			self::scrub_emails( $text )
		);
	}

	/**
	 * Whether the field's value is personal.
	 *
	 * @param FormField $field     Field.
	 * @param string    $source_id Source identifier.
	 */
	public function is_personal( FormField $field, string $source_id ): bool {
		/**
		 * Field types whose values are replaced by "[provided]".
		 *
		 * @param list<string> $types     Types, in the form plugin's own names.
		 * @param string       $source_id cf7, wpforms or fluentforms.
		 */
		$types    = (array) apply_filters( 'sortcapy/forms/personal_types', self::TYPES, $source_id );
		$personal = in_array( strtolower( $field->type ), array_map( 'strtolower', array_filter( $types, 'is_string' ) ), true );

		if ( ! $personal ) {
			/**
			 * Regular expressions of personal field names and labels. They
			 * are matched against the lowercase name and label, with "-" and
			 * "_" replaced by spaces.
			 *
			 * @param list<string> $patterns  Patterns.
			 * @param string       $source_id cf7, wpforms or fluentforms.
			 */
			$patterns = (array) apply_filters( 'sortcapy/forms/personal_patterns', self::PATTERNS, $source_id );
			$haystack = mb_strtolower( str_replace( array( '-', '_' ), ' ', $field->name . ' | ' . $field->label ) );
			foreach ( $patterns as $pattern ) {
				if ( is_string( $pattern ) && '' !== $pattern && 1 === @preg_match( $pattern, $haystack ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A filtered pattern may be invalid: it then matches nothing.
					$personal = true;
					break;
				}
			}
		}

		/**
		 * Whether a field's value is replaced by "[provided]".
		 *
		 * @param bool      $personal  The decision of the lists above.
		 * @param FormField $field     Field: name, label, type, value.
		 * @param string    $source_id cf7, wpforms or fluentforms.
		 */
		return (bool) apply_filters( 'sortcapy/forms/is_personal', $personal, $field, $source_id );
	}

	/**
	 * Whether the field is left out of the state: layout, tokens, consent,
	 * hidden fields (and the plugins' internal fields, whose names start with
	 * an underscore).
	 *
	 * @param FormField $field Field.
	 */
	public function is_dropped( FormField $field ): bool {
		return str_starts_with( $field->name, '_' ) || in_array( strtolower( $field->type ), self::DROPPED_TYPES, true );
	}

	/**
	 * The fields sent to the model: name (or label) => value, personal values
	 * replaced, the rest cut so that the whole stays within $max characters.
	 *
	 * @param FormField[] $fields    Fields, in form order.
	 * @param string      $source_id Source identifier.
	 * @param int         $max       Most characters of all values together.
	 * @return array<string, string>
	 *
	 * @phpstan-param list<FormField> $fields
	 */
	public function state_fields( array $fields, string $source_id, int $max ): array {
		$state = array();
		$left  = max( 0, $max );
		foreach ( $fields as $field ) {
			if ( $this->is_dropped( $field ) || '' === $field->value ) {
				continue;
			}
			$key = '' !== trim( $field->label ) ? FormField::text( $field->label ) : $field->name;
			$key = mb_substr( '' === $key ? $field->name : $key, 0, 80 );
			while ( isset( $state[ $key ] ) ) {
				$key .= '+';
			}

			if ( $this->is_personal( $field, $source_id ) ) {
				$state[ $key ] = self::PROVIDED;
				continue;
			}
			if ( 0 === $left ) {
				continue;
			}
			$value         = mb_substr( $field->value, 0, $left );
			$left         -= mb_strlen( $value );
			$state[ $key ] = $value;
		}//end foreach
		return $state;
	}
}
