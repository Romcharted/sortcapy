<?php
/**
 * Images per model and their request shapes.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Unit\Jev;

use Brain\Monkey\Functions;
use InvalidArgumentException;
use SortCapy\Jev\ErrorKind;
use SortCapy\Jev\ImageEncoding;
use SortCapy\Jev\ImageSupport;
use SortCapy\Jev\Model;
use SortCapy\Jev\ModelFamily;
use SortCapy\Jev\PreparedImage;
use SortCapy\Jev\Privacy;
use SortCapy\Jev\ProviderId;
use SortCapy\Jev\ProviderProfiles;
use SortCapy\Sources\Images\ImagePreparer;
use stdClass;
use Yoast\WPTestUtils\BrainMonkey\TestCase;

/**
 * @covers \SortCapy\Jev\ImageSupport
 * @covers \SortCapy\Jev\PreparedImage
 * @covers \SortCapy\Jev\ProviderProfile
 * @covers \SortCapy\Jev\ProviderProfiles
 * @covers \SortCapy\Jev\ErrorKind
 * @covers \SortCapy\Sources\Images\ImagePreparer::has_metadata
 */
final class ImagesTest extends TestCase {

	protected function set_up(): void {
		parent::set_up();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( '__' )->returnArg();
	}

	private static function image( string $mime = 'image/jpeg', string $bytes = 'JPEGBYTES' ): PreparedImage {
		return new PreparedImage( $mime, $bytes, 640, 480 );
	}

	private static function questions(): stdClass {
		$questions       = new stdClass();
		$questions->spam = array(
			'type'         => 'noul',
			'instructions' => 'Is it spam?',
		);
		return $questions;
	}

	/**
	 * @return array<string, array{0: ProviderId, 1: string, 2: bool, 3: string|null}>
	 */
	public static function catalogue(): array {
		return array(
			'Jev 1.16 on TypeSafe: beta'            => array( ProviderId::TypeSafe, 'jev-1.16.0', false, ImageSupport::REASON_BETA ),
			'Jev 1.16 on OpenRouter: beta'          => array( ProviderId::OpenRouter, 'typesafe/jev-1.16', false, ImageSupport::REASON_BETA ),
			'Jev 1.16 on Vercel: undocumented'      => array( ProviderId::Vercel, 'typesafe-ai/jev-1.16.0', false, ImageSupport::REASON_UNDOCUMENTED ),
			'Gemini 2 on Vercel: undocumented'      => array( ProviderId::Vercel, 'google/gemini-decision-2', false, ImageSupport::REASON_UNDOCUMENTED ),
			'Gemini 2 on OpenRouter: sent'          => array( ProviderId::OpenRouter, 'google/gemini-decision-2', true, null ),
			'Gemini 2 on Google AI Studio: sent'    => array( ProviderId::Google, 'gemini-decision-2', true, null ),
			'Jev on TypeSafe: beta'                 => array( ProviderId::TypeSafe, 'jev-1.14.0', false, ImageSupport::REASON_BETA ),
			'Jev on OpenRouter: beta'               => array( ProviderId::OpenRouter, 'typesafe/jev-1.14', false, ImageSupport::REASON_BETA ),
			'Jev 1.13 on OpenRouter: beta'          => array( ProviderId::OpenRouter, 'typesafe/jev-1.13', false, ImageSupport::REASON_BETA ),
			'Jev on Cloudflare: beta'               => array( ProviderId::Cloudflare, 'typesafe/jev-1.14.0', false, ImageSupport::REASON_BETA ),
			'Jev on Vercel: undocumented'           => array( ProviderId::Vercel, 'typesafe-ai/jev-1.14.0', false, ImageSupport::REASON_UNDOCUMENTED ),
			'Gemini on Vercel: undocumented'        => array( ProviderId::Vercel, 'google/gemini-decision-1', false, ImageSupport::REASON_UNDOCUMENTED ),
			'Gemini on OpenRouter: sent'            => array( ProviderId::OpenRouter, 'google/gemini-decision-1', true, null ),
			'Gemini on Google AI Studio: sent'      => array( ProviderId::Google, 'gemini-decision-1', true, null ),
			'Clef Flash: sent'                      => array( ProviderId::Cloudflare, '@cf/cloudflare/clef-flash', true, null ),
			'Clef: sent'                            => array( ProviderId::Cloudflare, '@cf/cloudflare/clef', true, null ),
			'Clef Omni: sent'                       => array( ProviderId::Cloudflare, '@cf/cloudflare/clef-omni', true, null ),
			'The WordPress AI connector: text only' => array( ProviderId::WpAiClient, ProviderProfiles::CONNECTOR_MODEL, false, ImageSupport::REASON_TEXT_ONLY ),
		);
	}

	/**
	 * @dataProvider catalogue
	 */
	public function test_each_model_says_whether_it_gets_images_and_why_not( ProviderId $provider, string $model, bool $sent, ?string $reason ): void {
		$images = ( new ProviderProfiles() )->get( $provider )->model( $model )->images;

		$this->assertSame( $sent, $images->sends() );
		$this->assertSame( $sent ? null : $reason, $images->to_array()['reason'] );
	}

	public function test_jev_on_cloudflare_now_declares_images_and_vercel_no_longer_does(): void {
		$profiles = new ProviderProfiles();

		$this->assertSame( array( 'text', 'image' ), $profiles->get( ProviderId::Cloudflare )->model( 'typesafe/jev-1.14.0' )->to_array()['inputs'] );
		$this->assertSame( array( 'text' ), $profiles->get( ProviderId::Vercel )->model( 'typesafe-ai/jev-1.14.0' )->to_array()['inputs'] );
	}

	public function test_an_image_never_reaches_a_model_that_gets_none(): void {
		$profile = ( new ProviderProfiles() )->get( ProviderId::OpenRouter );

		$this->expectException( InvalidArgumentException::class );
		$profile->payload( $profile->model( 'typesafe/jev-1.14' ), array( 'text' => 'Hello' ), self::questions(), new Privacy(), array( self::image() ) );
	}

	public function test_no_more_images_than_the_model_takes(): void {
		$profile = ( new ProviderProfiles() )->get( ProviderId::Cloudflare );

		$this->expectException( InvalidArgumentException::class );
		$profile->payload( $profile->model( '@cf/cloudflare/clef' ), 'Hello', self::questions(), new Privacy(), array_fill( 0, 5, self::image() ) );
	}

	public function test_clef_takes_data_urls_in_a_top_level_images_array(): void {
		$profile = ( new ProviderProfiles() )->get( ProviderId::Cloudflare );
		$body    = $profile->payload( $profile->model( '@cf/cloudflare/clef-flash' ), array( 'text' => 'Hello' ), self::questions(), new Privacy(), array( self::image() ) );

		$this->assertSame( array( 'text' => 'Hello' ), $body['state'] );
		$this->assertSame( array( 'data:image/jpeg;base64,' . base64_encode( 'JPEGBYTES' ) ), $body['images'] );
	}

	public function test_gemini_on_openrouter_takes_image_url_parts_in_the_state_array(): void {
		$profile = ( new ProviderProfiles() )->get( ProviderId::OpenRouter );
		$body    = $profile->payload( $profile->model( 'google/gemini-decision-1' ), array( 'text' => 'Hello' ), self::questions(), new Privacy(), array( self::image() ) );

		$this->assertSame(
			array(
				'{"text":"Hello"}',
				array(
					'type'      => 'image_url',
					'image_url' => array(
						'url'    => 'data:image/jpeg;base64,' . base64_encode( 'JPEGBYTES' ),
						'detail' => 'low',
					),
				),
			),
			$body['state']
		);
		$this->assertArrayNotHasKey( 'assets', $body );
	}

	public function test_google_takes_text_and_image_blocks_at_low_resolution(): void {
		$profile = ( new ProviderProfiles() )->get( ProviderId::Google );
		$body    = $profile->payload( $profile->model( 'gemini-decision-1' ), 'Hello', self::questions(), new Privacy(), array( self::image( 'image/png', 'PNG' ) ) );

		$this->assertSame(
			array(
				array(
					'type' => 'text',
					'text' => 'Hello',
				),
				array(
					'type'       => 'image',
					'data'       => base64_encode( 'PNG' ),
					'mime_type'  => 'image/png',
					'resolution' => 'low',
				),
			),
			$body['input']
		);
	}

	public function test_typesafe_assets_are_referenced_from_the_state_and_turned_on_by_a_header(): void {
		// Jev gets no image (a TypeSafe beta); the shape is checked on a model
		// that would.
		$model   = new Model( 'jev-1.14.0', 'Jev 1.14', ModelFamily::Jev, 32000, 0.042, 30000, images: new ImageSupport( ImageEncoding::TypeSafeAssets, true, null, 4, 280, 1568, 4194304, array( 'image/jpeg', 'image/png' ) ) );
		$profile = ( new ProviderProfiles() )->get( ProviderId::TypeSafe );
		$body    = $profile->payload( $model, array( 'text' => 'Hello' ), self::questions(), new Privacy(), array( self::image() ) );

		$this->assertCount( 1, $body['assets'] );
		$reference = (string) array_key_first( $body['assets'] );
		$this->assertStringStartsWith( 'sortcapy-image-1-', $reference );
		$this->assertSame(
			array(
				'type'        => 'image',
				'format'      => 'jpg',
				'data_base64' => base64_encode( 'JPEGBYTES' ),
			),
			$body['assets'][ $reference ]
		);
		$this->assertSame(
			array(
				'text'   => 'Hello',
				'images' => array( $reference ),
			),
			$body['state']
		);
		$this->assertSame( array( 'TypeSafe-Danger-Zone-Images' => 'true' ), $profile->image_headers( 1 ) );
		$this->assertSame( array(), $profile->image_headers( 0 ) );
		$this->assertSame( array(), ( new ProviderProfiles() )->get( ProviderId::OpenRouter )->image_headers( 1 ) );
	}

	public function test_no_url_is_ever_sent(): void {
		$profiles = new ProviderProfiles();
		foreach ( array( array( ProviderId::Cloudflare, '@cf/cloudflare/clef' ), array( ProviderId::OpenRouter, 'google/gemini-decision-1' ), array( ProviderId::Google, 'gemini-decision-1' ) ) as list( $provider, $id ) ) {
			$profile = $profiles->get( $provider );
			$body    = (string) json_encode( $profile->payload( $profile->model( $id ), 'Hello', self::questions(), new Privacy(), array( self::image() ) ) );
			$this->assertStringNotContainsString( 'http', $body, $id );
		}
	}

	public function test_without_images_the_body_is_unchanged(): void {
		$profile = ( new ProviderProfiles() )->get( ProviderId::Cloudflare );
		$model   = $profile->model( '@cf/cloudflare/clef' );

		$questions = self::questions();
		$this->assertSame( $profile->payload( $model, 'Hello', $questions, new Privacy() ), $profile->payload( $model, 'Hello', $questions, new Privacy(), array() ) );
	}

	public function test_tokens_per_image_follow_each_provider(): void {
		$profiles = new ProviderProfiles();
		$clef     = $profiles->get( ProviderId::Cloudflare )->model( '@cf/cloudflare/clef' )->images;

		// 768 / 32 = 24 blocks a side, plus 3 markers.
		$this->assertSame( 579, $clef->tokens_for( 768 ) );
		// Capped at 1,024 tokens, plus 3.
		$this->assertSame( 1027, $clef->tokens_for( 4000 ) );
		$this->assertSame( 280, $profiles->get( ProviderId::Google )->model( 'gemini-decision-1' )->images->tokens_for( 768 ) );
		$this->assertNull( $profiles->get( ProviderId::OpenRouter )->model( 'typesafe/jev-1.14' )->images->tokens_for( 768 ) );
	}

	public function test_a_refused_request_with_images_is_about_the_images(): void {
		$this->assertSame( ErrorKind::ImageRejected, ErrorKind::with_images( 413, ErrorKind::BadRequest ) );
		$this->assertSame( ErrorKind::ImageRejected, ErrorKind::with_images( 400, ErrorKind::BadRequest ) );
		$this->assertSame( ErrorKind::ImageRejected, ErrorKind::with_images( 422, ErrorKind::Validation ) );
		// Content a provider declines and a refused key stay what they are.
		$this->assertSame( ErrorKind::Blocked, ErrorKind::with_images( 400, ErrorKind::Blocked ) );
		$this->assertSame( ErrorKind::Authentication, ErrorKind::with_images( 401, ErrorKind::Authentication ) );
		$this->assertFalse( ErrorKind::is_transient( ErrorKind::ImageRejected ) );
		$this->assertFalse( ErrorKind::is_key_refused( ErrorKind::ImageRejected ) );
	}

	public function test_a_prepared_image_keeps_its_bytes_out_of_dumps(): void {
		$image = self::image( 'image/png', 'SECRET-PIXELS' );

		$this->assertSame( 'png', $image->format() );
		$this->assertSame( 'jpg', self::image()->format() );
		$this->assertStringNotContainsString( 'SECRET-PIXELS', print_r( $image, true ) );
	}

	public function test_metadata_is_found_in_jpeg_and_png_bytes(): void {
		$jfif = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00";
		$sos  = "\xFF\xDA\x00\x08\x01\x01\x00\x00\x3F\x00";
		$exif = "\xFF\xE1\x00\x0AExif\x00\x00\x00\x00";

		$this->assertFalse( ImagePreparer::has_metadata( $jfif . $sos, 'image/jpeg' ) );
		$this->assertTrue( ImagePreparer::has_metadata( $jfif . $exif . $sos, 'image/jpeg' ) );

		$png  = "\x89PNG\r\n\x1A\n";
		$ihdr = pack( 'N', 13 ) . 'IHDR' . str_repeat( "\x00", 13 ) . 'CRC!';
		$text = pack( 'N', 7 ) . 'tEXt' . "Author\x00" . 'CRC!';
		$iend = pack( 'N', 0 ) . 'IENDCRC!';

		$this->assertFalse( ImagePreparer::has_metadata( $png . $ihdr . $iend, 'image/png' ) );
		$this->assertTrue( ImagePreparer::has_metadata( $png . $ihdr . $text . $iend, 'image/png' ) );
	}
}
