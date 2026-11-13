<?php
/**
 * Images and attachments (lot 20.3): preparation, the background images
 * pass, the text-only fallback and the shadow model.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Db\ShadowRepository;
use SortCapy\Jev\ImageSupport;
use SortCapy\Jev\PreparedImage;
use SortCapy\Jev\ProviderId;
use SortCapy\Jev\ProviderProfiles;
use SortCapy\Pipeline\Decision;
use SortCapy\Pipeline\ImagePass;
use SortCapy\Pipeline\RealtimeGate;
use SortCapy\Pipeline\Shadow;
use SortCapy\Plugin;
use SortCapy\Rest\SourcesController;
use SortCapy\Settings\Settings;
use SortCapy\Sources\Comments\ReviewsSource;
use SortCapy\Sources\Images\ImagePreparer;
use SortCapy\Sources\Images\ImageRef;
use SortCapy\Sources\Images\SourceImages;
use SortCapy\Sources\Item;
use SortCapy\Sources\Registry;
use SortCapy\Stats\ShadowComparison;
use SortCapy\Tests\Integration\Support\FakeHttp;
use SortCapy\Tests\Integration\Support\SourceTestCase;

require_once __DIR__ . '/Support/SourceTestCase.php';

/**
 * @covers \SortCapy\Sources\Images\ImagePreparer
 * @covers \SortCapy\Sources\Images\ImageRef
 * @covers \SortCapy\Sources\Images\SourceImages
 * @covers \SortCapy\Pipeline\ImagePass
 * @covers \SortCapy\Pipeline\RealtimeGate
 * @covers \SortCapy\Jev\Client
 */
final class ImagesTest extends SourceTestCase {

	private const GEMINI = 'google/gemini-decision-1';

	private int $product_id = 0;

	/**
	 * Files to delete.
	 *
	 * @var list<string>
	 */
	private array $files = array();

	public function set_up(): void {
		parent::set_up();
		$this->product_id = self::factory()->post->create(
			array(
				'post_type'   => 'product',
				'post_title'  => 'Linen shirt',
				'post_status' => 'publish',
			)
		);
	}

	public function tear_down(): void {
		foreach ( $this->files as $file ) {
			if ( is_link( $file ) || is_file( $file ) ) {
				unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test files.
			}
		}
		unset( $_POST['comment_post_ID'], $_POST['rating'] );
		parent::tear_down();
	}

	/**
	 * Gemini Decision 1 on OpenRouter reads images; outside zero data
	 * retention, so that option is off.
	 */
	private function use_gemini(): void {
		$this->container_get( Settings::class )->update( ProviderId::OpenRouter, self::GEMINI, array( 'openrouter_zdr' => false ) );
	}

	/**
	 * A file below the uploads folder.
	 */
	private function upload_path( string $name ): string {
		$path          = trailingslashit( ImageRef::uploads_root() ) . 'sortcapy-test-' . wp_generate_password( 8, false ) . '-' . $name;
		$this->files[] = $path;
		return $path;
	}

	/**
	 * A JPEG of $width × $height, optionally with an EXIF block (orientation
	 * 6: rotate 90°, plus a camera make).
	 */
	private function jpeg( int $width, int $height, bool $exif = false ): string {
		$image = imagecreatetruecolor( $width, $height );
		imagefilledrectangle( $image, 0, 0, (int) ( $width / 2 ), $height, (int) imagecolorallocate( $image, 200, 30, 30 ) );
		ob_start();
		imagejpeg( $image, null, 90 );
		$bytes = (string) ob_get_clean();
		if ( $exif ) {
			$make  = "SortCapyCam\0";
			$ifd   = pack( 'v', 2 )
				. pack( 'vvVvv', 0x0112, 3, 1, 6, 0 )
				. pack( 'vvVV', 0x010F, 2, strlen( $make ), 8 + 2 + 2 * 12 + 4 )
				. pack( 'V', 0 );
			$tiff  = "II*\0" . pack( 'V', 8 ) . $ifd . $make;
			$data  = "Exif\0\0" . $tiff;
			$bytes = substr( $bytes, 0, 2 ) . "\xFF\xE1" . pack( 'n', strlen( $data ) + 2 ) . $data . substr( $bytes, 2 );
		}
		$path = $this->upload_path( 'photo.jpg' );
		file_put_contents( $path, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		return $path;
	}

	private function attachment( string $path ): int {
		$id = self::factory()->attachment->create_object(
			$path,
			$this->product_id,
			array(
				'post_mime_type' => (string) wp_get_image_mime( $path ),
				'post_title'     => 'Review photo',
			)
		);
		update_attached_file( $id, $path );
		return (int) $id;
	}

	private function support( string $model = self::GEMINI ): ImageSupport {
		return ( new ProviderProfiles() )->get( ProviderId::OpenRouter )->model( $model )->images;
	}

	public function test_a_photo_leaves_upright_resized_and_without_its_metadata(): void {
		$path = $this->jpeg( 1200, 900, true );
		$this->assertNotFalse( strpos( (string) file_get_contents( $path ), 'SortCapyCam' ), 'The fixture carries EXIF.' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		$ref = ImageRef::from_file( $path, ImageRef::uploads_root() );
		$this->assertNotNull( $ref );
		$image = ( new ImagePreparer() )->prepare( $ref, $this->support(), 768 );

		$this->assertInstanceOf( PreparedImage::class, $image, is_string( $image ) ? $image : '' );
		$this->assertSame( 'image/jpeg', $image->mime );
		// Orientation 6: the 1200 × 900 photo is a portrait once upright.
		$this->assertSame( array( 576, 768 ), array( $image->width, $image->height ) );
		$bytes = (string) base64_decode( $image->base64() ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$this->assertStringNotContainsString( 'SortCapyCam', $bytes );
		$this->assertStringNotContainsString( 'Exif', $bytes );
		$this->assertFalse( ImagePreparer::has_metadata( $bytes, 'image/jpeg' ) );
	}

	public function test_transparency_keeps_png_and_webp_becomes_jpeg(): void {
		$png = imagecreatetruecolor( 400, 300 );
		imagesavealpha( $png, true );
		imagefill( $png, 0, 0, (int) imagecolorallocatealpha( $png, 0, 0, 0, 127 ) );
		$png_path = $this->upload_path( 'logo.png' );
		imagepng( $png, $png_path );

		$webp      = imagecreatetruecolor( 400, 300 );
		$webp_path = $this->upload_path( 'photo.webp' );
		imagewebp( $webp, $webp_path );

		$preparer = new ImagePreparer();
		$jev_like = new ImageSupport( $this->support()->encoding, true, null, 4, 280, 1568, 4194304, array( 'image/jpeg', 'image/png' ) );

		$from_png = $preparer->prepare( ImageRef::from_file( $png_path, ImageRef::uploads_root() ), $jev_like, 768 );
		$this->assertInstanceOf( PreparedImage::class, $from_png );
		$this->assertSame( 'image/png', $from_png->mime );

		$from_webp = $preparer->prepare( ImageRef::from_file( $webp_path, ImageRef::uploads_root() ), $jev_like, 768 );
		$this->assertInstanceOf( PreparedImage::class, $from_webp );
		$this->assertSame( 'image/jpeg', $from_webp->mime, 'Jev reads PNG and JPEG only.' );
	}

	public function test_files_that_are_not_safe_images_are_never_read(): void {
		$root     = ImageRef::uploads_root();
		$preparer = new ImagePreparer();

		// Outside the uploads folder, or a link leaving it.
		$this->assertNull( ImageRef::from_file( ABSPATH . 'wp-includes/images/w-logo-blue.png', $root ) );
		$link = $this->upload_path( 'link.png' );
		symlink( ABSPATH . 'wp-includes/images/w-logo-blue.png', $link );
		$this->assertNull( ImageRef::from_file( $link, $root ) );
		$this->assertNull( ImageRef::from_file( 'https://example.org/photo.jpg', $root ), 'A URL is never a file.' );

		// An SVG and a script with an image header.
		$svg = $this->upload_path( 'drawing.svg' );
		file_put_contents( $svg, '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->assertSame( ImagePreparer::SKIP_TYPE, $preparer->prepare( ImageRef::from_file( $svg, $root ), $this->support(), 768 ) );
		$polyglot = $this->upload_path( 'shell.php' );
		file_put_contents( $polyglot, "GIF89a\x01\x00\x01\x00\x00\x00\x00;<?php echo 1;" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->assertSame( ImagePreparer::SKIP_TYPE, $preparer->prepare( ImageRef::from_file( $polyglot, $root ), $this->support(), 768 ) );

		// A PNG header that claims 100 megapixels: refused before decoding.
		$bomb = $this->upload_path( 'bomb.png' );
		file_put_contents( $bomb, "\x89PNG\r\n\x1A\n" . pack( 'N', 13 ) . 'IHDR' . pack( 'NN', 10000, 10000 ) . "\x08\x02\x00\x00\x00" . 'CRC!' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->assertSame( ImagePreparer::SKIP_TOO_LARGE, $preparer->prepare( ImageRef::from_file( $bomb, $root ), $this->support(), 768 ) );

		// Smaller than the model takes (Jev: 280 pixels a side).
		$small    = ImageRef::from_file( $this->jpeg( 200, 150 ), $root );
		$jev_like = new ImageSupport( $this->support()->encoding, true, null, 4, 280, 1568, 4194304, array( 'image/jpeg' ) );
		$this->assertSame( ImagePreparer::SKIP_TOO_SMALL, $preparer->prepare( $small, $jev_like, 768 ) );
	}

	public function test_the_rest_api_saves_one_image_and_a_numeric_size(): void {
		$user = self::factory()->user->create_and_get( array( 'role' => 'administrator' ) );
		// Another test may have removed SortCapy's capabilities from the roles.
		$user->add_cap( \SortCapy\Capabilities::MANAGE );
		wp_set_current_user( $user->ID );
		$request = new \WP_REST_Request( 'POST', '/sortcapy/v1/sources/woocommerce_reviews' );
		$request->set_header( 'Content-Type', 'application/json' );
		// 1 used to fit "boolean" first in the schema and became true, and
		// "1024" became an integer a choice field refused.
		$options = array(
			SourceImages::FIELD      => true,
			SourceImages::FIELD_MAX  => 1,
			SourceImages::FIELD_SIDE => '1024',
		);
		$request->set_body( (string) wp_json_encode( array( 'options' => $options ) ) );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$settings = $this->container_get( \SortCapy\Sources\SourceSettingsStore::class )->get( $this->container_get( Registry::class )->get( 'woocommerce_reviews' ) );
		$this->assertSame( 1, SourceImages::max( $settings ) );
		$this->assertSame( 1024, SourceImages::side( $settings ) );
		$this->assertTrue( $settings->option_bool( SourceImages::FIELD ) );
	}

	public function test_a_model_that_reads_no_image_gets_the_text_alone(): void {
		// Jev on OpenRouter, the default model: images are a TypeSafe beta.
		$this->enable( 'woocommerce_reviews', array( 'options' => array( SourceImages::FIELD => true ) ) );
		$source = $this->container_get( Registry::class )->get( 'woocommerce_reviews' );
		$item   = new Item( array( 'text' => 'Nice shirt' ), 'x', 0, false, array(), array( ImageRef::from_file( $this->jpeg( 800, 600 ), ImageRef::uploads_root() ) ) );

		$this->http->respond( 200, FakeHttp::choice_body( 'ham', 0.97 ) );
		$decision = $this->container_get( RealtimeGate::class )->decide( $source, $item, Decision::CONTEXT_RECHECK );

		$this->assertSame( 0, $decision->images_sent );
		$this->assertSame( ImagePreparer::SKIP_TEXT_ONLY, $decision->image_note );
		$this->assertStringNotContainsString( 'image', (string) wp_json_encode( $this->http->sent_body( 0 ) ) );

		$fields = $this->container_get( SourcesController::class )->describe( $source )['fields'];
		$images = array_values( array_filter( $fields, static fn ( array $field ): bool => SourceImages::FIELD === $field['id'] ) )[0];
		$this->assertStringContainsString( 'beta', (string) $images['disabled_reason'], 'The option is greyed with the reason.' );
	}

	public function test_a_refused_image_falls_back_to_the_text_alone(): void {
		$this->use_gemini();
		$this->enable( 'woocommerce_reviews', array( 'options' => array( SourceImages::FIELD => true ) ) );
		$source = $this->container_get( Registry::class )->get( 'woocommerce_reviews' );
		$item   = new Item( array( 'text' => 'Nice shirt' ), 'x', 0, false, array(), array( ImageRef::from_file( $this->jpeg( 800, 600 ), ImageRef::uploads_root() ) ) );

		$this->http->respond( 413, '{"error":{"message":"Request too large"}}' );
		$this->http->respond( 200, FakeHttp::choice_body( 'ham', 0.97, array(), self::GEMINI ) );
		$decision = $this->container_get( RealtimeGate::class )->decide( $source, $item, Decision::CONTEXT_RECHECK );

		$this->assertCount( 2, $this->http->requests );
		$this->assertSame( 'ham', $decision->label );
		$this->assertSame( 0, $decision->images_sent );
		$this->assertSame( ImagePreparer::SKIP_REJECTED, $decision->image_note );
		$this->assertIsArray( $this->http->sent_body( 0 )['state'], 'The first request carried the image.' );
		$this->assertIsArray( $this->http->sent_body( 1 )['state'] );
		$this->assertArrayHasKey( 'text', $this->http->sent_body( 1 )['state'], 'The second one carried the text alone.' );
	}

	public function test_a_review_photo_is_read_in_the_background_and_can_turn_it_to_spam(): void {
		$this->use_gemini();
		$this->enable( 'woocommerce_reviews', array( 'options' => array( SourceImages::FIELD => true ) ) );

		$_POST['comment_post_ID'] = (string) $this->product_id;
		$_POST['rating']          = '5';
		$this->http->respond( 200, FakeHttp::choice_body( 'ham', 0.97, array(), self::GEMINI ) );
		$id = $this->post_comment( 'Great shirt, see my photo.', array( 'comment_post_ID' => $this->product_id ) );
		$this->assertIsInt( $id );
		$this->assertSame( '1', $this->status_of( $id ), 'Approved on its text, while the visitor waited.' );
		$this->assertCount( 1, $this->http->requests );
		$text_decision = (int) $this->decisions( $id )[0]['id'];
		$this->assertTrue( as_has_scheduled_action( ImagePass::HOOK, array( $text_decision ), Plugin::ACTION_GROUP ), 'The images pass waits in the queue, by decision ID only.' );
		$this->assertFalse( as_has_scheduled_action( Shadow::HOOK, null, Plugin::ACTION_GROUP ) );

		// Customer Reviews for WooCommerce stores the photo after the comment.
		add_comment_meta( $id, ReviewsSource::CUSREV_PHOTO_META, $this->attachment( $this->jpeg( 1600, 1200 ) ) );
		// A photo hosted elsewhere (CusRev's other meta) is never fetched.
		add_comment_meta( $id, 'ivole_review_image', array( 'url' => 'https://cdn.example.org/photo.jpg' ) );

		$this->http->respond( 200, FakeHttp::choice_body( 'spam', 0.97, array(), self::GEMINI ) );
		do_action( ImagePass::HOOK, $text_decision );

		$this->assertCount( 2, $this->http->requests );
		$state = $this->http->sent_body( 1 )['state'];
		$this->assertCount( 2, $state, 'The text, then one image.' );
		$this->assertSame( 'image_url', $state[1]['type'] );
		$this->assertStringStartsWith( 'data:image/jpeg;base64,', $state[1]['image_url']['url'] );
		$this->assertStringNotContainsString( 'cdn.example.org', (string) wp_json_encode( $this->http->sent_body( 1 ) ) );

		$rows = $this->decisions( $id );
		$this->assertCount( 2, $rows );
		$this->assertSame( Decision::CONTEXT_IMAGES, $rows[1]['context'] );
		$this->assertSame( '1', (string) $rows[1]['images_sent'] );
		$this->assertSame( 'spam', $rows[1]['label'] );
		$this->assertSame( 'spam', $this->status_of( $id ), 'The photo was spam.' );
		$this->assertSame( (int) $rows[1]['id'], $this->mirror( $id )['decision_id'] );
	}

	public function test_without_a_photo_or_after_a_person_the_pass_does_nothing(): void {
		$this->use_gemini();
		$this->enable( 'woocommerce_reviews', array( 'options' => array( SourceImages::FIELD => true ) ) );
		$_POST['comment_post_ID'] = (string) $this->product_id;
		$this->http->respond( 200, FakeHttp::choice_body( 'ham', 0.97, array(), self::GEMINI ) );
		$id       = $this->post_comment( 'No photo here.', array( 'comment_post_ID' => $this->product_id ) );
		$decision = (int) $this->decisions( $id )[0]['id'];

		do_action( ImagePass::HOOK, $decision );
		$this->assertCount( 1, $this->http->requests, 'No image: no second call.' );

		// A later decision (a person, a recheck) wins over the queued pass.
		add_comment_meta( $id, ReviewsSource::CUSREV_PHOTO_META, $this->attachment( $this->jpeg( 800, 600 ) ) );
		$this->container_get( \SortCapy\Db\DecisionRepository::class )->mark_reviewed( $decision, 1 );
		do_action( ImagePass::HOOK, $decision );
		$this->assertCount( 1, $this->http->requests );
	}

	public function test_the_shadow_model_gets_the_text_alone_when_it_reads_no_image(): void {
		$this->use_gemini();
		$this->enable( 'woocommerce_reviews', array( 'options' => array( SourceImages::FIELD => true ) ) );
		// Jev 1.14 on OpenRouter as the shadow model: no image (a beta).
		$this->container_get( Settings::class )->update_shadow(
			array(
				'enabled'     => true,
				'provider'    => 'openrouter',
				'model'       => 'typesafe/jev-1.14',
				'sample_rate' => 100,
				'monthly_cap' => 1,
			)
		);

		$_POST['comment_post_ID'] = (string) $this->product_id;
		$this->http->respond( 200, FakeHttp::choice_body( 'ham', 0.97, array(), self::GEMINI ) );
		$id = $this->post_comment( 'Look at this.', array( 'comment_post_ID' => $this->product_id ) );
		add_comment_meta( $id, ReviewsSource::CUSREV_PHOTO_META, $this->attachment( $this->jpeg( 800, 600 ) ) );
		$this->http->respond( 200, FakeHttp::choice_body( 'ham', 0.97, array(), self::GEMINI ) );
		do_action( ImagePass::HOOK, (int) $this->decisions( $id )[0]['id'] );
		$with_images = (int) $this->decisions( $id )[1]['id'];
		$this->assertTrue( as_has_scheduled_action( Shadow::HOOK, array( $with_images ), Plugin::ACTION_GROUP ), 'The shadow model compares with the decision made with the images.' );

		$this->http->respond( 200, FakeHttp::choice_body( 'ham', 0.9, array(), 'typesafe/jev-1.14-20261014' ) );
		do_action( Shadow::HOOK, $with_images );
		$sent = $this->http->sent_body( count( $this->http->requests ) - 1 );
		$this->assertSame( 'typesafe/jev-1.14', $sent['model'] );
		$this->assertArrayNotHasKey( 'assets', $sent );
		$this->assertStringNotContainsString( 'image', (string) wp_json_encode( $sent['state'] ) );

		$rows = $this->container_get( ShadowRepository::class )->for_decisions( array( $with_images ) );
		$this->assertSame( '0', (string) $rows[0]['images_sent'] );

		$report = $this->container_get( ShadowComparison::class )->report( 'woocommerce_reviews', 30, time() );
		$this->assertSame( 1, $report['comparisons'][0]['mixed_inputs'] ?? null, 'The comparison says one model read images the other did not.' );
	}
}
