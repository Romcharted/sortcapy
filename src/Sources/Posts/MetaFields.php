<?php
/**
 * Custom fields the Posts Source can send.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Sources\Posts;

use SortCapy\Sources\Comments\CommentsSource;
use SortCapy\Sources\Forms\FormField;
use SortCapy\Sources\Forms\PersonalData;
use WP_Post;
use WP_Term;

/**
 * Finds the custom fields of a post type that the site owner may send to the
 * model with the title and the text, and reads their values as plain text.
 *
 * Candidates, at most MAX_KEYS per post type:
 *
 * 1. Advanced Custom Fields fields of the groups shown on that type, when ACF
 *    is active: text, choices, numbers, dates, yes/no, and the names of the
 *    terms or titles of the posts a relation field points to. Media, files,
 *    links, e-mail, URL, password, user and map fields are never offered.
 *    Their names may start with "_" (ACF's own reference keys never do).
 * 2. Post meta registered with register_post_meta() (or register_meta() for
 *    every post type) whose type is a string, a number or a boolean.
 * 3. Keys found on the SAMPLE latest posts of that type (cached for
 *    CACHE_TTL seconds).
 *
 * Protected keys (starting with "_", the convention for internal data) are
 * left out, except ACF fields. A key whose name or label looks personal
 * (PersonalData::PATTERNS: e-mail, phone, name, address, website, birth date,
 * identifiers) is not offered, and every value is checked again when it is
 * sent: a key chosen before the patterns changed is sent as "[provided]".
 *
 * Filter: `sortcapy/posts/meta_fields` (list of candidates, post type).
 */
final class MetaFields {

	/**
	 * Most fields offered per post type.
	 */
	public const MAX_KEYS = 30;

	/**
	 * Latest posts whose keys are read.
	 */
	public const SAMPLE = 100;

	/**
	 * Seconds the keys found on the latest posts are kept.
	 */
	public const CACHE_TTL = 600;

	/**
	 * Keys WordPress itself registers for content already sent: the block
	 * editor's footnotes are part of the text.
	 */
	public const IGNORED = array( 'footnotes' );

	/**
	 * Most terms or posts a relation field lists.
	 */
	public const MAX_RELATED = 10;

	/**
	 * ACF field types sent as text.
	 */
	public const ACF_TEXT_TYPES = array( 'text', 'textarea', 'wysiwyg', 'number', 'range', 'select', 'checkbox', 'radio', 'button_group', 'true_false', 'date_picker', 'date_time_picker', 'time_picker' );

	/**
	 * ACF field types sent as the names of what they point to.
	 */
	public const ACF_RELATION_TYPES = array( 'taxonomy', 'post_object', 'relationship' );

	/**
	 * Transient of the keys found on the latest posts: post type => keys.
	 */
	public const TRANSIENT = 'sortcapy_meta_keys';

	/**
	 * Candidates computed during this request, per post type.
	 *
	 * @var array<string, list<array{key: string, label: string, origin: string, type: string, choices: array<string, string>}>>
	 */
	private array $memo = array();

	/**
	 * Builds the finder.
	 *
	 * @param PersonalData $personal Personal field rules of the form Sources.
	 */
	public function __construct( private PersonalData $personal ) {
	}

	/**
	 * The fields of a post type that may be sent, in this order: ACF,
	 * registered meta, keys found on the latest posts.
	 *
	 * @param string $type Post type.
	 * @return list<array{key: string, label: string, origin: string, type: string, choices: array<string, string>}>
	 */
	public function candidates( string $type ): array {
		if ( isset( $this->memo[ $type ] ) ) {
			return $this->memo[ $type ];
		}

		$found = array();
		foreach ( array_merge( $this->acf_fields( $type ), $this->registered( $type ), $this->observed( $type ) ) as $candidate ) {
			if ( isset( $found[ $candidate['key'] ] ) || ! $this->offered( $candidate ) ) {
				continue;
			}
			$found[ $candidate['key'] ] = $candidate;
		}

		/**
		 * Custom fields the Posts Source offers for a post type. Each one is
		 * `array( 'key' => meta key, 'label' => name shown and sent,
		 * 'origin' => 'acf'|'meta', 'type' => ACF type or 'meta', 'choices'
		 * => value => label )`. Values are still checked for personal data
		 * when they are sent.
		 *
		 * @param list<array> $candidates Candidates.
		 * @param string      $type       Post type.
		 */
		$filtered   = apply_filters( 'sortcapy/posts/meta_fields', array_values( $found ), $type );
		$candidates = array();
		foreach ( is_array( $filtered ) ? $filtered : array() as $candidate ) {
			$candidate = self::candidate( $candidate );
			if ( null !== $candidate && count( $candidates ) < self::MAX_KEYS ) {
				$candidates[] = $candidate;
			}
		}

		$this->memo[ $type ] = $candidates;
		return $candidates;
	}

	/**
	 * Forgets what was computed (tests, after a field was added).
	 */
	public function flush(): void {
		$this->memo = array();
		delete_transient( self::TRANSIENT );
	}

	/**
	 * The chosen fields of a post, label => plain text value, empty values
	 * left out. Values are not cut: the Source shares its text length between
	 * them and the text.
	 *
	 * @param int      $post_id Post identifier.
	 * @param string   $type    Post type.
	 * @param string[] $keys    Chosen meta keys.
	 * @return array<string, string>
	 */
	public function values( int $post_id, string $type, array $keys ): array {
		if ( array() === $keys || $post_id <= 0 ) {
			return array();
		}
		$by_key = array();
		foreach ( $this->candidates( $type ) as $candidate ) {
			$by_key[ $candidate['key'] ] = $candidate;
		}

		$values = array();
		foreach ( $keys as $key ) {
			$candidate = $by_key[ $key ] ?? null;
			if ( null === $candidate ) {
				// No longer offered (removed, or now looks personal).
				continue;
			}
			$value = $this->value_of( $post_id, $candidate );
			if ( '' === $value ) {
				continue;
			}
			if ( $this->personal->is_personal( new FormField( $candidate['key'], $candidate['label'], $candidate['type'], $value ), 'posts' ) ) {
				$value = PersonalData::PROVIDED;
			}

			$label = mb_substr( '' !== $candidate['label'] ? $candidate['label'] : $candidate['key'], 0, 80 );
			while ( isset( $values[ $label ] ) ) {
				$label .= '+';
			}
			$values[ $label ] = $value;
		}
		return $values;
	}

	/**
	 * Settings choices: one per key, with the post types it applies to.
	 *
	 * @param string[] $types Post types.
	 * @return list<array{value: string, label: string, parents: list<string>}>
	 */
	public function choices( array $types ): array {
		$choices = array();
		foreach ( $types as $type ) {
			foreach ( $this->candidates( $type ) as $candidate ) {
				$key = $candidate['key'];
				if ( isset( $choices[ $key ] ) ) {
					$choices[ $key ]['parents'][] = $type;
					continue;
				}
				$origin          = 'acf' === $candidate['origin'] ? 'ACF: ' . $key : $key;
				$choices[ $key ] = array(
					'value'   => $key,
					'label'   => $candidate['label'] === $key ? $key : $candidate['label'] . ' (' . $origin . ')',
					'parents' => array( $type ),
				);
			}
		}
		return array_values( $choices );
	}

	/**
	 * Whether a candidate may be offered: not protected (ACF excepted), not
	 * personal, not SortCapy's own.
	 *
	 * @param array{key: string, label: string, origin: string, type: string, choices: array<string, string>} $candidate Candidate.
	 */
	private function offered( array $candidate ): bool {
		if ( '' === $candidate['key'] || str_starts_with( $candidate['key'], '_sortcapy' ) || in_array( $candidate['key'], self::IGNORED, true ) ) {
			return false;
		}
		if ( 'acf' !== $candidate['origin'] && str_starts_with( $candidate['key'], '_' ) ) {
			return false;
		}
		return ! $this->personal->is_personal( new FormField( $candidate['key'], $candidate['label'], $candidate['type'], '' ), 'posts' );
	}

	/**
	 * ACF fields of the groups shown on a post type.
	 *
	 * @param string $type Post type.
	 * @return list<array{key: string, label: string, origin: string, type: string, choices: array<string, string>}>
	 */
	private function acf_fields( string $type ): array {
		if ( ! function_exists( 'acf_get_field_groups' ) || ! function_exists( 'acf_get_fields' ) ) {
			return array();
		}
		$fields = array();
		foreach ( (array) acf_get_field_groups( array( 'post_type' => $type ) ) as $group ) {
			if ( ! is_array( $group ) ) {
				continue;
			}
			foreach ( (array) acf_get_fields( $group ) as $field ) {
				$name      = is_array( $field ) && is_string( $field['name'] ?? null ) ? $field['name'] : '';
				$acf_type  = is_array( $field ) && is_string( $field['type'] ?? null ) ? $field['type'] : '';
				$supported = in_array( $acf_type, self::ACF_TEXT_TYPES, true ) || in_array( $acf_type, self::ACF_RELATION_TYPES, true );
				if ( '' === $name || ! $supported ) {
					continue;
				}
				$choices = array();
				foreach ( (array) ( $field['choices'] ?? array() ) as $value => $label ) {
					if ( is_scalar( $label ) ) {
						$choices[ (string) $value ] = self::text( (string) $label );
					}
				}
				$label    = is_string( $field['label'] ?? null ) ? self::text( $field['label'] ) : '';
				$fields[] = array(
					'key'     => $name,
					'label'   => '' === $label ? $name : $label,
					'origin'  => 'acf',
					'type'    => $acf_type,
					'choices' => $choices,
				);
			}//end foreach
		}//end foreach
		return $fields;
	}

	/**
	 * Registered meta of a post type (and of every post type) with a scalar
	 * type.
	 *
	 * @param string $type Post type.
	 * @return list<array{key: string, label: string, origin: string, type: string, choices: array<string, string>}>
	 */
	private function registered( string $type ): array {
		$fields = array();
		$keys   = array_merge( get_registered_meta_keys( 'post', $type ), get_registered_meta_keys( 'post' ) );
		foreach ( $keys as $key => $args ) {
			$kind = is_array( $args ) && is_string( $args['type'] ?? null ) ? $args['type'] : 'string';
			if ( ! is_string( $key ) || ! in_array( $kind, array( 'string', 'number', 'integer', 'boolean' ), true ) ) {
				continue;
			}
			$label    = is_array( $args ) && is_string( $args['label'] ?? null ) && '' !== $args['label'] ? self::text( $args['label'] ) : $key;
			$fields[] = array(
				'key'     => $key,
				'label'   => $label,
				'origin'  => 'meta',
				'type'    => 'boolean' === $kind ? 'true_false' : 'meta',
				'choices' => array(),
			);
		}
		return $fields;
	}

	/**
	 * Keys found on the latest posts of a type, without the protected ones.
	 *
	 * @param string $type Post type.
	 * @return list<array{key: string, label: string, origin: string, type: string, choices: array<string, string>}>
	 */
	private function observed( string $type ): array {
		$cache = get_transient( self::TRANSIENT );
		$cache = is_array( $cache ) ? $cache : array();
		$keys  = $cache[ $type ] ?? null;
		if ( ! is_array( $keys ) ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded sample, cached in a transient.
			$keys           = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT pm.meta_key FROM {$wpdb->postmeta} pm INNER JOIN ( SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status NOT IN ( 'trash', 'auto-draft', 'inherit' ) ORDER BY ID DESC LIMIT %d ) p ON p.ID = pm.post_id WHERE pm.meta_key NOT LIKE %s ORDER BY pm.meta_key ASC LIMIT %d",
					$type,
					self::SAMPLE,
					$wpdb->esc_like( '_' ) . '%',
					self::MAX_KEYS * 2
				)
			);
			$keys           = array_values( array_filter( (array) $keys, 'is_string' ) );
			$cache[ $type ] = $keys;
			set_transient( self::TRANSIENT, $cache, self::CACHE_TTL );
		}

		$fields = array();
		foreach ( $keys as $key ) {
			if ( ! is_string( $key ) ) {
				continue;
			}
			$fields[] = array(
				'key'     => $key,
				'label'   => $key,
				'origin'  => 'meta',
				'type'    => 'meta',
				'choices' => array(),
			);
		}
		return $fields;
	}

	/**
	 * The value of one field as plain text.
	 *
	 * @param int                                                                                             $post_id   Post identifier.
	 * @param array{key: string, label: string, origin: string, type: string, choices: array<string, string>} $candidate Field.
	 */
	private function value_of( int $post_id, array $candidate ): string {
		$leaves = array();
		foreach ( (array) get_post_meta( $post_id, $candidate['key'], false ) as $stored ) {
			array_push( $leaves, ...self::leaves( $stored ) );
		}
		if ( array() === $leaves ) {
			return '';
		}

		$parts = array();
		switch ( $candidate['type'] ) {
			case 'true_false':
				$parts[] = in_array( strtolower( $leaves[0] ), array( '', '0', 'false', 'no' ), true ) ? 'no' : 'yes';
				break;
			case 'taxonomy':
				foreach ( array_slice( $leaves, 0, self::MAX_RELATED ) as $id ) {
					$term = is_numeric( $id ) ? get_term( (int) $id ) : null;
					if ( $term instanceof WP_Term ) {
						$parts[] = $term->name;
					}
				}
				break;
			case 'post_object':
			case 'relationship':
				foreach ( array_slice( $leaves, 0, self::MAX_RELATED ) as $id ) {
					$post = is_numeric( $id ) ? get_post( (int) $id ) : null;
					// Only what anyone can read already.
					if ( $post instanceof WP_Post && 'publish' === $post->post_status && '' === $post->post_password ) {
						$parts[] = $post->post_title;
					}
				}
				break;
			default:
				foreach ( $leaves as $leaf ) {
					$parts[] = $candidate['choices'][ $leaf ] ?? $leaf;
				}
		}//end switch

		$text = self::text( implode( ', ', array_filter( array_map( 'strval', $parts ), static fn ( string $part ): bool => '' !== trim( $part ) ) ) );
		// An address typed in a free text field is not sent either.
		return (string) preg_replace( '/[^\s@<>()",;:]+@[^\s@<>()",;:]+\.[a-z]{2,}/iu', PersonalData::PROVIDED, $text );
	}

	/**
	 * Scalar values inside a stored value (arrays are walked, objects
	 * ignored).
	 *
	 * @param mixed $value Stored value, unserialized.
	 * @return list<string>
	 */
	private static function leaves( mixed $value ): array {
		if ( is_bool( $value ) ) {
			return array( $value ? '1' : '0' );
		}
		if ( is_scalar( $value ) ) {
			return '' === trim( (string) $value ) ? array() : array( (string) $value );
		}
		if ( ! is_array( $value ) ) {
			return array();
		}
		$leaves = array();
		array_walk_recursive(
			$value,
			static function ( $leaf ) use ( &$leaves ): void {
				if ( is_scalar( $leaf ) && '' !== trim( (string) $leaf ) ) {
					$leaves[] = is_bool( $leaf ) ? ( $leaf ? '1' : '0' ) : (string) $leaf;
				}
			}
		);
		return $leaves;
	}

	/**
	 * A candidate from the filter, or null when it is malformed.
	 *
	 * @param mixed $candidate Value.
	 * @return array{key: string, label: string, origin: string, type: string, choices: array<string, string>}|null
	 */
	private static function candidate( mixed $candidate ): ?array {
		if ( ! is_array( $candidate ) || ! is_string( $candidate['key'] ?? null ) || '' === $candidate['key'] ) {
			return null;
		}
		$choices = array();
		foreach ( is_array( $candidate['choices'] ?? null ) ? $candidate['choices'] : array() as $value => $label ) {
			if ( is_scalar( $label ) ) {
				$choices[ (string) $value ] = (string) $label;
			}
		}
		return array(
			'key'     => $candidate['key'],
			'label'   => is_string( $candidate['label'] ?? null ) && '' !== $candidate['label'] ? $candidate['label'] : $candidate['key'],
			'origin'  => 'acf' === ( $candidate['origin'] ?? null ) ? 'acf' : 'meta',
			'type'    => is_string( $candidate['type'] ?? null ) ? $candidate['type'] : 'meta',
			'choices' => $choices,
		);
	}

	/**
	 * Plain text.
	 *
	 * @param string $text Text.
	 */
	private static function text( string $text ): string {
		return CommentsSource::normalize( $text );
	}
}
