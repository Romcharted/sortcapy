<?php
/**
 * Posts Source, lot 12: custom fields and parent then child terms.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Db\DecisionRepository;
use SortCapy\Db\MetaMirror;
use SortCapy\Jev\ChoiceAnswer;
use SortCapy\Jev\Result;
use SortCapy\Jev\Usage;
use SortCapy\Jobs\Pack;
use SortCapy\Pipeline\Decision;
use SortCapy\Sources\Forms\FormField;
use SortCapy\Sources\Forms\PersonalData;
use SortCapy\Sources\Posts\MetaFields;
use SortCapy\Sources\Posts\PostsSource;
use SortCapy\Sources\Registry;
use SortCapy\Sources\SourceSettingsStore;
use SortCapy\Tests\Integration\Support\FakeHttp;
use SortCapy\Tests\Integration\Support\SourceTestCase;

require_once __DIR__ . '/Support/SourceTestCase.php';

/**
 * @covers \SortCapy\Sources\Posts\PostsSource
 * @covers \SortCapy\Sources\Posts\MetaFields
 */
final class PostsLot12Test extends SourceTestCase {

	private int $author;

	private int $concert;

	private int $theatre;

	private int $jazz;

	public function set_up(): void {
		parent::set_up();
		register_post_type(
			'event',
			array(
				'public'  => true,
				'show_ui' => true,
				'label'   => 'Events',
			)
		);
		register_taxonomy(
			'event_type',
			'event',
			array(
				'show_ui'      => true,
				'hierarchical' => true,
				'label'        => 'Event types',
			)
		);
		register_post_meta(
			'event',
			'price',
			array(
				'type'         => 'number',
				'single'       => true,
				'show_in_rest' => true,
				'label'        => 'Ticket price',
			)
		);
		acf_add_local_field_group(
			array(
				'key'      => 'group_sortcapy_event',
				'title'    => 'Event details',
				'fields'   => array(
					array(
						'key'   => 'field_sortcapy_venue',
						'name'  => 'venue',
						'label' => 'Venue',
						'type'  => 'text',
					),
					array(
						'key'     => 'field_sortcapy_audience',
						'name'    => 'audience',
						'label'   => 'Audience',
						'type'    => 'select',
						'choices' => array(
							'kids'   => 'Children',
							'adults' => 'Adults',
						),
					),
					array(
						'key'   => 'field_sortcapy_contact',
						'name'  => 'organiser_email',
						'label' => 'Organiser',
						'type'  => 'email',
					),
					array(
						'key'   => 'field_sortcapy_note',
						'name'  => '_programme_note',
						'label' => 'Programme note',
						'type'  => 'textarea',
					),
					array(
						'key'   => 'field_sortcapy_poster',
						'name'  => 'poster',
						'label' => 'Poster',
						'type'  => 'image',
					),
				),
				'location' => array(
					array(
						array(
							'param'    => 'post_type',
							'operator' => '==',
							'value'    => 'event',
						),
					),
				),
			)
		);

		$this->author  = self::factory()->user->create(
			array(
				'role'         => 'author',
				'display_name' => 'Camille Martin',
			)
		);
		$this->concert = self::factory()->term->create(
			array(
				'taxonomy'    => 'event_type',
				'name'        => 'Concert',
				'description' => 'Live music.',
			)
		);
		$this->theatre = self::factory()->term->create(
			array(
				'taxonomy' => 'event_type',
				'name'     => 'Theatre',
			)
		);
		$this->jazz    = self::factory()->term->create(
			array(
				'taxonomy'    => 'event_type',
				'name'        => 'Jazz',
				'description' => '',
				'parent'      => $this->concert,
			)
		);
		$this->fields()->flush();
	}

	public function tear_down(): void {
		acf_remove_local_field_group( 'group_sortcapy_event' );
		unregister_post_meta( 'event', 'price' );
		unregister_taxonomy( 'event_type' );
		unregister_post_type( 'event' );
		remove_all_filters( 'sortcapy/forms/is_personal' );
		$this->fields()->flush();
		parent::tear_down();
	}

	/**
	 * The custom fields finder of the registered Source (the instance whose
	 * hooks run, which outlives the container's reset between tests).
	 */
	private function fields(): MetaFields {
		$fields = ( new \ReflectionProperty( PostsSource::class, 'fields' ) )->getValue( $this->source() );
		$this->assertInstanceOf( MetaFields::class, $fields );
		return $fields;
	}

	private function source(): PostsSource {
		$source = $this->container_get( Registry::class )->get( 'posts' );
		$this->assertInstanceOf( PostsSource::class, $source );
		return $source;
	}

	/**
	 * Turns the Source on for events.
	 *
	 * @param array<string, mixed> $options Other options.
	 */
	private function events( array $options = array() ): void {
		$this->enable(
			'posts',
			array(
				'options' => $options + array(
					'post_type'  => 'event',
					'taxonomies' => array( 'event_type' ),
					'mode'       => 'assign',
				),
			)
		);
	}

	/**
	 * Publishes an event as the author, with its meta.
	 *
	 * @param array<string, mixed> $meta Meta.
	 * @param array<string, mixed> $data Overrides.
	 */
	private function publish( array $meta = array(), array $data = array() ): int {
		wp_set_current_user( $this->author );
		$id = wp_insert_post(
			wp_slash(
				$data + array(
					'post_type'    => 'event',
					'post_title'   => 'Friday night at the club',
					'post_content' => '<p>Doors open at 8 pm.</p>',
					'post_status'  => 'publish',
					'post_author'  => $this->author,
					'meta_input'   => $meta,
				)
			),
			true
		);
		$this->assertIsInt( $id );
		return $id;
	}

	/**
	 * Answers to the parent and the child questions.
	 */
	private static function nested_body( string $parent_choice, float $parent_confidence, string $child_choice, float $child_confidence ): string {
		return (string) wp_json_encode(
			array(
				'id'      => 'gen-dec-test',
				'model'   => 'typesafe/jev-1.14-20261014',
				'answers' => array(
					'category'    => array(
						'type'          => 'choice',
						'choice'        => $parent_choice,
						'confidence'    => $parent_confidence,
						'probabilities' => array( $parent_choice => $parent_confidence ),
					),
					'subcategory' => array(
						'type'          => 'choice',
						'choice'        => $child_choice,
						'confidence'    => $child_confidence,
						'probabilities' => array( $child_choice => $child_confidence ),
					),
				),
				'usage'   => array(
					'input_tokens'  => 420,
					'output_tokens' => 40,
				),
			)
		);
	}

	/**
	 * @return list<string>
	 */
	private function terms( int $post_id ): array {
		clean_object_term_cache( $post_id, 'event' );
		$names = wp_get_object_terms( $post_id, 'event_type', array( 'fields' => 'names' ) );
		sort( $names );
		return $names;
	}

	/**
	 * @return array{status: string, label: string, confidence: float|null, decision_id: int, action: string, pending: int}
	 */
	private function mirror_of( int $post_id ): array {
		return $this->container_get( MetaMirror::class )->read( 'post', $post_id );
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function rows( int $post_id ): array {
		return $this->container_get( DecisionRepository::class )->for_object( 'post', $post_id );
	}

	public function test_existing_settings_keep_one_list_and_send_no_field(): void {
		$this->enable( 'posts' );
		$settings = $this->container_get( SourceSettingsStore::class )->get( $this->source() );

		$this->assertSame( PostsSource::FLAT, $settings->option_string( 'term_choice' ) );
		$this->assertSame( array(), $settings->option_list( 'meta_fields' ) );
		$this->assertSame( array( 'category' ), array_keys( $this->source()->questions( $settings )->all() ) );
	}

	public function test_the_fields_offered_leave_out_protected_personal_and_non_text_fields(): void {
		$observed = $this->publish(
			array(
				'door_code'      => 'B12',
				'_edit_note'     => 'internal',
				'contact_phone'  => '+33 6 12 34 56 78',
				'_sortcapy_test' => 'x',
			),
			array( 'post_status' => 'draft' )
		);
		$this->assertGreaterThan( 0, $observed );
		$this->fields()->flush();

		$fields  = array();
		$choices = array();
		foreach ( $this->source()->settings_fields() as $field ) {
			$fields[ $field->id ] = $field;
		}
		foreach ( $fields['meta_fields']->choices as $choice ) {
			if ( in_array( 'event', $choice['parents'], true ) ) {
				$choices[ $choice['value'] ] = $choice['label'];
			}
		}

		$this->assertSame( 0, $fields['meta_fields']->min, 'Nothing has to be checked.' );
		$this->assertSame( 'post_type', $fields['meta_fields']->depends_on );
		$this->assertSame( 'Venue (ACF: venue)', $choices['venue'] ?? null );
		$this->assertSame( 'Audience (ACF: audience)', $choices['audience'] ?? null );
		$this->assertSame( 'Programme note (ACF: _programme_note)', $choices['_programme_note'] ?? null, 'ACF fields may start with "_".' );
		$this->assertSame( 'Ticket price (price)', $choices['price'] ?? null, 'Registered meta.' );
		$this->assertSame( 'door_code', $choices['door_code'] ?? null, 'Keys found on the latest events.' );
		foreach ( array( 'organiser_email', 'poster', '_edit_note', 'contact_phone', '_sortcapy_test', 'footnotes' ) as $left_out ) {
			$this->assertArrayNotHasKey( $left_out, $choices );
		}
		$this->assertLessThanOrEqual( MetaFields::MAX_KEYS, count( $choices ) );
	}

	public function test_with_custom_fields_the_first_publication_is_classified_30_seconds_later(): void {
		$this->events( array( 'meta_fields' => array( 'venue', 'audience', 'price' ) ) );

		$id = $this->publish(
			array(
				'venue'    => '<b>Le Sunset</b>, rue des Lombards',
				'audience' => 'adults',
				'price'    => '18',
			)
		);

		$this->assertCount( 0, $this->http->requests, 'Nothing is sent before the fields are saved.' );
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertTrue( $this->is_queued( 'posts', $id ) );
		$this->assertGreaterThan( 0, $this->mirror_of( $id )['pending'] );
		$next = as_next_scheduled_action( 'sortcapy_classify', array( 'posts', $id ), 'sortcapy' );
		$this->assertIsInt( $next );
		$this->assertGreaterThanOrEqual( time() + PostsSource::DEFER_DELAY - 2, $next );

		$this->http->respond( 200, FakeHttp::choice_body( 't' . $this->concert, 0.95 ) );
		$this->run_queue( 'posts', $id );

		$state = $this->sent_state();
		$this->assertSame(
			array(
				'Venue'        => 'Le Sunset, rue des Lombards',
				'Audience'     => 'Adults',
				'Ticket price' => '18',
			),
			$state['fields']
		);
		$this->assertSame( array( 'Concert' ), $this->terms( $id ) );
		$this->assertSame( 0, $this->mirror_of( $id )['pending'] );
		$this->assertSame( Decision::CONTEXT_RECHECK, $this->rows( $id )[0]['context'] );
		$this->assertSame( '', get_post_meta( $id, PostsSource::DEFERRED, true ) );

		// Published once: an update is not classified again.
		wp_update_post(
			array(
				'ID'           => $id,
				'post_content' => 'Doors open at 9 pm.',
			)
		);
		$this->assertFalse( $this->is_queued( 'posts', $id ) );
	}

	public function test_a_term_the_author_added_in_the_meantime_turns_the_decision_into_a_suggestion(): void {
		$this->events( array( 'meta_fields' => array( 'venue' ) ) );
		$id = $this->publish( array( 'venue' => 'Le Sunset' ) );

		wp_set_object_terms( $id, array( $this->theatre ), 'event_type', true );
		$this->http->respond( 200, FakeHttp::choice_body( 't' . $this->concert, 0.95 ) );
		$this->run_queue( 'posts', $id );

		$this->assertSame( array( 'Theatre' ), $this->terms( $id ), 'The author\'s term is kept and nothing is added.' );
		$this->assertSame( 'suggest', $this->rows( $id )[0]['applied_action'] );
		$this->assertSame( 't' . $this->concert, $this->mirror_of( $id )['label'] );
	}

	public function test_content_unpublished_or_deleted_before_its_turn_is_given_up(): void {
		$this->events( array( 'meta_fields' => array( 'venue' ) ) );
		$this->http->respond( 200, FakeHttp::choice_body( 't' . $this->concert, 0.95 ) );

		$draft = $this->publish( array( 'venue' => 'Le Sunset' ) );
		wp_update_post(
			array(
				'ID'          => $draft,
				'post_status' => 'draft',
			)
		);
		$this->run_queue( 'posts', $draft );

		$trashed = $this->publish( array( 'venue' => 'Le Sunset' ), array( 'post_title' => 'Another night' ) );
		wp_trash_post( $trashed );
		$this->run_queue( 'posts', $trashed );

		$deleted = $this->publish( array( 'venue' => 'Le Sunset' ), array( 'post_title' => 'A third night' ) );
		wp_delete_post( $deleted, true );
		$this->run_queue( 'posts', $deleted );

		$this->assertCount( 0, $this->http->requests );
		foreach ( array( $draft, $trashed ) as $id ) {
			$this->assertSame( 0, $this->mirror_of( $id )['pending'] );
			$this->assertSame( array(), $this->rows( $id ) );
			$this->assertSame( '', get_post_meta( $id, PostsSource::DEFERRED, true ) );
		}
	}

	public function test_hold_for_review_keeps_the_author_content_pending_until_the_decision(): void {
		$this->events(
			array(
				'meta_fields' => array( 'venue' ),
				'hold'        => true,
			)
		);
		$sure   = $this->publish( array( 'venue' => 'Le Sunset' ) );
		$unsure = $this->publish( array( 'venue' => 'Somewhere' ), array( 'post_title' => 'A strange evening' ) );
		$this->assertSame( 'pending', get_post_status( $sure ) );
		$this->assertSame( 'pending', get_post_status( $unsure ) );

		$this->http->respond( 200, FakeHttp::choice_body( 't' . $this->concert, 0.95 ) );
		$this->run_queue( 'posts', $sure );
		$this->http->respond( 200, FakeHttp::choice_body( 't' . $this->theatre, 0.5 ) );
		$this->run_queue( 'posts', $unsure );

		$this->assertSame( 'publish', get_post_status( $sure ) );
		$this->assertSame( 'pending', get_post_status( $unsure ), 'Unsure: an editor decides.' );
	}

	public function test_values_are_masked_again_when_they_are_sent(): void {
		$this->events( array( 'meta_fields' => array( 'venue' ) ) );
		$id = $this->publish( array( 'venue' => 'Write to booking@lesunset.example for the guest list' ) );

		// A rule added after the field was chosen: it now looks personal.
		add_filter( 'sortcapy/forms/is_personal', static fn ( bool $personal, FormField $field ): bool => $personal || ( 'venue' === $field->name && '' !== $field->value ), 10, 2 );
		$this->assertSame( array( 'Venue' => PersonalData::PROVIDED ), $this->fields()->values( $id, 'event', array( 'venue' ) ) );

		remove_all_filters( 'sortcapy/forms/is_personal' );
		$this->assertSame( array( 'Venue' => 'Write to [provided] for the guest list' ), $this->fields()->values( $id, 'event', array( 'venue' ) ), 'An e-mail address in a free text is never sent.' );
	}

	public function test_parent_then_child_asks_two_questions_and_adds_only_the_child(): void {
		$this->events( array( 'term_choice' => PostsSource::HIERARCHICAL ) );
		$this->http->respond( 200, self::nested_body( 't' . $this->concert, 0.97, 't' . $this->jazz, 0.9 ) );

		$id = $this->publish();

		$questions = $this->http->sent_body()['questions'];
		$this->assertSame( array( 'category', 'subcategory' ), array_keys( $questions ) );
		$this->assertEqualsCanonicalizing( array( 't' . $this->concert, 't' . $this->theatre, 'none' ), array_keys( $questions['category']['criteria'] ) );
		$this->assertSame( array( 't' . $this->jazz, 'none' ), array_keys( $questions['subcategory']['criteria'] ) );
		$this->assertSame( 'Concert › Jazz: content about Jazz.', $questions['subcategory']['criteria'][ 't' . $this->jazz ] );

		$row = $this->rows( $id )[0];
		$this->assertSame( 't' . $this->jazz, $row['label'] );
		$this->assertSame( Decision::AUTO, $row['status'] );
		$this->assertEqualsWithDelta( 0.9, (float) $row['confidence'], 0.0001 );
		$this->assertSame( array( 'Jazz' ), $this->terms( $id ), 'Only the child is added, not its parent.' );
	}

	public function test_an_unsure_or_unrelated_child_leaves_the_parent(): void {
		$this->events( array( 'term_choice' => PostsSource::HIERARCHICAL ) );

		$this->http->respond( 200, self::nested_body( 't' . $this->concert, 0.95, 't' . $this->jazz, 0.7 ) );
		$unsure = $this->publish();
		$this->http->respond( 200, self::nested_body( 't' . $this->theatre, 0.95, 't' . $this->jazz, 0.99 ) );
		$unrelated = $this->publish( array(), array( 'post_title' => 'A play' ) );

		$this->assertSame( array( 'Concert' ), $this->terms( $unsure ) );
		$this->assertSame( array( 'Theatre' ), $this->terms( $unrelated ) );
	}

	public function test_both_questions_are_asked_about_each_packed_item(): void {
		$this->events( array( 'term_choice' => PostsSource::HIERARCHICAL ) );
		$settings  = $this->container_get( SourceSettingsStore::class )->get( $this->source() );
		$questions = $this->source()->questions( $settings );

		$packed = Pack::questions( $questions, 2 );
		$this->assertSame( array( 'i1_0', 'i1_1', 'i2_0', 'i2_1' ), array_keys( $packed->all() ) );

		$answers = array();
		$choices = array(
			'i1_0' => 't' . $this->concert,
			'i1_1' => 't' . $this->jazz,
			'i2_0' => 't' . $this->theatre,
			'i2_1' => 'none',
		);
		foreach ( $choices as $key => $choice ) {
			$answers[ $key ] = new ChoiceAnswer( $choice, 0.95, array( $choice => 0.95 ) );
		}
		$split = Pack::split( new Result( 'typesafe/jev-1.14-20261014', $answers, new Usage( 600, 40, null ) ), $questions, 2 );

		$this->assertNotNull( $split[0] );
		$this->assertNotNull( $split[1] );
		$this->assertSame( 't' . $this->jazz, $this->source()->choice( $split[0], $settings )?->choice );
		$this->assertSame( 't' . $this->theatre, $this->source()->choice( $split[1], $settings )?->choice );
	}
}
