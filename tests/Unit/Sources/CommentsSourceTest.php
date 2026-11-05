<?php
/**
 * Comments Source: what is sent and what is applied.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Unit\Sources;

use Brain\Monkey\Functions;
use SortCapy\Pipeline\Decision;
use SortCapy\Sources\Comments\CommentsSource;
use SortCapy\Sources\Comments\ReviewsSource;
use SortCapy\Sources\Hook;
use SortCapy\Sources\Item;
use SortCapy\Sources\Source;
use Yoast\WPTestUtils\BrainMonkey\TestCase;

/**
 * @covers \SortCapy\Sources\Comments\CommentsSource
 * @covers \SortCapy\Sources\Comments\ReviewsSource
 * @covers \SortCapy\Sources\Source
 * @covers \SortCapy\Sources\Applied
 * @covers \SortCapy\Sources\Item
 */
final class CommentsSourceTest extends TestCase {

	public function set_up(): void {
		parent::set_up();
		Functions\stubTranslationFunctions();
		Functions\stubs(
			array(
				'get_locale'                 => 'fr_FR',
				'taxonomy_exists'            => true,
				'wp_get_post_terms'          => array( 'Recettes', '<b>Desserts</b>' ),
				'wp_is_serving_rest_request' => false,
				'did_filter'                 => 0,
				'check_comment'              => true,
				'user_can'                   => false,
				'wp_strip_all_tags'          => static fn ( $text ) => strip_tags( (string) $text ),
				'wp_unslash'                 => static fn ( $value ) => stripslashes( (string) $value ),
				'wp_json_encode'             => static fn ( $data, $flags = 0 ) => json_encode( $data, $flags ),
				'get_post'                   => static fn ( $id ) => (object) array(
					'ID'          => $id,
					'post_type'   => 'post',
					'post_title'  => 'La vraie recette de la tarte &amp; Tatin',
					'post_author' => 7,
				),
			)
		);
	}

	private static function decision( string $status, ?string $action ): Decision {
		return new Decision( $status, 'x', 0.9, $action, null, null, 100, 'v', 'openrouter', 'm' );
	}

	private static function item( int $wp_verdict, bool $wp_allows ): Item {
		return new Item(
			array( 'text' => 't' ),
			'1:0:comment',
			0,
			false,
			array(
				'wp_verdict' => $wp_verdict,
				'wp_allows'  => $wp_allows,
			)
		);
	}

	/**
	 * Status, category action, WordPress verdict, WordPress checks without
	 * the history rule, expected target.
	 *
	 * @return array<string, array{0: string, 1: string|null, 2: int, 3: bool, 4: string}>
	 */
	public static function targets(): array {
		return array(
			'auto ham, first-time commenter' => array( Decision::AUTO, 'approve', 0, true, 'approve' ),
			'auto ham, too many links'       => array( Decision::AUTO, 'approve', 0, false, 'hold' ),
			'auto ham, already approved'     => array( Decision::AUTO, 'approve', 1, true, 'approve' ),
			'suggested ham keeps WP hold'    => array( Decision::SUGGESTED, 'approve', 0, true, 'hold' ),
			'suggested ham keeps WP approve' => array( Decision::SUGGESTED, 'approve', 1, true, 'approve' ),
			'auto spam'                      => array( Decision::AUTO, 'spam', 1, true, 'spam' ),
			'suggested spam is held'         => array( Decision::SUGGESTED, 'spam', 1, true, 'hold' ),
			'auto trash'                     => array( Decision::AUTO, 'trash', 1, true, 'trash' ),
			'suggested trash is held'        => array( Decision::SUGGESTED, 'trash', 1, true, 'hold' ),
			'auto toxic is held'             => array( Decision::AUTO, 'hold', 1, true, 'hold' ),
			'pending review'                 => array( Decision::PENDING_REVIEW, 'approve', 1, true, 'hold' ),
			'error never approves'           => array( Decision::ERROR, null, 1, true, 'hold' ),
		);
	}

	/**
	 * @dataProvider targets
	 */
	public function test_target( string $status, ?string $action, int $wp_verdict, bool $wp_allows, string $expected ): void {
		$source  = new CommentsSource();
		$applied = $source->apply( self::decision( $status, $action ), self::item( $wp_verdict, $wp_allows ), array() );

		$this->assertSame( $expected, $source->target( self::decision( $status, $action ), self::item( $wp_verdict, $wp_allows ) ) );
		$this->assertSame( $expected, $applied->action );
		$this->assertSame(
			array(
				'approve' => 1,
				'hold'    => 0,
				'spam'    => 'spam',
				'trash'   => 'trash',
			)[ $expected ],
			$applied->value
		);
	}

	/**
	 * @return array<string, array{0: mixed, 1: array<string, mixed>}>
	 */
	public static function ignored(): array {
		$data = array(
			'comment_post_ID' => 1,
			'comment_content' => 'Hello',
			'comment_type'    => 'comment',
		);
		return array(
			'already spam'  => array( 'spam', $data ),
			'already trash' => array( 'trash', $data ),
			'rejected'      => array( new \WP_Error( 'comment_duplicate' ), $data ),
			'note'          => array( 1, array( 'comment_type' => 'note' ) + $data ),
			'pingback'      => array( 0, array( 'comment_type' => 'pingback' ) + $data ),
			'review'        => array( 0, array( 'comment_type' => 'review' ) + $data ),
			'not an array'  => array( 0, array() ),
		);
	}

	/**
	 * @dataProvider ignored
	 * @param array<string, mixed> $data Comment data.
	 */
	public function test_items_the_source_leaves_alone( mixed $approved, array $data ): void {
		$this->assertNull( ( new CommentsSource() )->extract( Hook::PRE, array( $approved, array() === $data ? 'x' : $data ) ) );
	}

	public function test_the_state_holds_the_text_and_its_context_only(): void {
		$item = ( new CommentsSource() )->extract(
			Hook::PRE,
			array(
				0,
				array(
					'comment_post_ID'      => 12,
					'comment_parent'       => 3,
					'comment_type'         => '',
					'comment_content'      => 'Testée avec des Reinettes, l\\\'idée <em>géniale</em> : http://a.example et www.b.example',
					'comment_author'       => 'Hélène Martin',
					'comment_author_email' => 'helene@example.org',
					'comment_author_url'   => 'https://helene.example',
					'comment_author_IP'    => '203.0.113.9',
					'comment_agent'        => 'Mozilla/5.0',
					'user_id'              => 0,
				),
			)
		);

		$this->assertNotNull( $item );
		$this->assertSame(
			array(
				'type'          => 'comment',
				'is_reply'      => true,
				'site_language' => 'fr-FR',
				'post_type'     => 'post',
				'post_title'    => 'La vraie recette de la tarte & Tatin',
				'categories'    => array( 'Recettes', 'Desserts' ),
				'link_count'    => 2,
				'text'          => "Testée avec des Reinettes, l'idée géniale : http://a.example et www.b.example",
			),
			$item->state
		);
		$encoded = (string) json_encode( $item->state );
		foreach ( array( 'Hélène Martin', 'helene@example.org', 'helene.example', '203.0.113.9', 'Mozilla' ) as $private ) {
			$this->assertStringNotContainsString( $private, $encoded );
		}
		$this->assertSame( '12:3:comment', $item->correlation );
		$this->assertFalse( $item->trusted );
		$this->assertSame( 0, $item->context['wp_verdict'] );
		$this->assertTrue( $item->context['wp_allows'] );
		$this->assertSame( 64, strlen( $item->hash() ) );
	}

	public function test_long_texts_are_truncated(): void {
		$item = ( new CommentsSource() )->extract(
			Hook::PRE,
			array(
				0,
				array(
					'comment_post_ID' => 1,
					'comment_content' => str_repeat( 'é', 5000 ),
				),
			)
		);

		$this->assertSame( CommentsSource::TEXT_MAX, mb_strlen( $item->state['text'] ) );
	}

	public function test_the_post_author_is_trusted(): void {
		$item = ( new CommentsSource() )->extract(
			Hook::PRE,
			array(
				1,
				array(
					'comment_post_ID' => 1,
					'comment_content' => 'Thanks!',
					'user_id'         => 7,
				),
			)
		);

		$this->assertTrue( $item->trusted );
	}

	public function test_moderators_are_trusted(): void {
		Functions\when( 'user_can' )->alias( static fn ( $user, $cap ) => 5 === $user && 'moderate_comments' === $cap );

		$this->assertTrue( CommentsSource::is_trusted( 5, 1 ) );
		$this->assertFalse( CommentsSource::is_trusted( 6, 1 ) );
		$this->assertFalse( CommentsSource::is_trusted( 0, 1 ) );
	}

	public function test_post_stage_identifies_the_new_comment(): void {
		$comment                  = new \WP_Comment( (object) array() );
		$comment->comment_ID      = '41';
		$comment->comment_post_ID = '12';
		$comment->comment_parent  = '0';
		$comment->comment_type    = 'comment';

		$item = ( new CommentsSource() )->extract( Hook::POST, array( 41, $comment ) );

		$this->assertSame( 41, $item->object_id );
		$this->assertSame( '12:0:comment', $item->correlation );
		$this->assertSame( array(), $item->state );
		$this->assertNull( ( new ReviewsSource() )->extract( Hook::POST, array( 41, $comment ) ) );
	}

	public function test_one_choice_question_built_from_the_categories(): void {
		$source = new CommentsSource();
		$wire   = $source->questions( $source->default_settings() )->to_wire();

		$this->assertSame( array( Source::QUESTION ), array_keys( (array) $wire ) );
		$question = $wire->{Source::QUESTION};
		$this->assertSame( 'choice', $question['type'] );
		$this->assertSame( array( 'ham', 'spam', 'toxic' ), array_keys( (array) $question['criteria'] ) );
		$this->assertFalse( $source->default_settings()->enabled );
	}

	public function test_reviews_only_take_reviews_and_send_the_rating(): void {
		$_POST['rating'] = '2';
		Functions\when( 'sanitize_text_field' )->returnArg();

		$item = ( new ReviewsSource() )->extract(
			Hook::PRE,
			array(
				0,
				array(
					'comment_post_ID' => 1,
					'comment_type'    => 'review',
					'comment_content' => 'Too small.',
				),
			)
		);
		unset( $_POST['rating'] );

		$this->assertSame( 'product review', $item->state['type'] );
		$this->assertSame( 2, $item->state['rating'] );
		$this->assertSame( '1:0:review', $item->correlation );
		$this->assertNull(
			( new ReviewsSource() )->extract(
				Hook::PRE,
				array(
					0,
					array(
						'comment_post_ID' => 1,
						'comment_type'    => 'comment',
						'comment_content' => 'x',
					),
				)
			)
		);
	}

	public function test_an_out_of_range_rating_is_not_sent(): void {
		$_POST['rating'] = '9';
		Functions\when( 'sanitize_text_field' )->returnArg();

		$item = ( new ReviewsSource() )->extract(
			Hook::PRE,
			array(
				0,
				array(
					'comment_post_ID' => 1,
					'comment_type'    => 'review',
					'comment_content' => 'x',
				),
			)
		);
		unset( $_POST['rating'] );

		$this->assertArrayNotHasKey( 'rating', $item->state );
	}
}
