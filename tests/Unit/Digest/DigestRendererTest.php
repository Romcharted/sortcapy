<?php
/**
 * The weekly summary e-mail: HTML, plain text and subject.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Unit\Digest;

use Brain\Monkey\Functions;
use DateTimeImmutable;
use DateTimeZone;
use SortCapy\Digest\DigestRenderer;
use SortCapy\Digest\Palette;
use Yoast\WPTestUtils\BrainMonkey\TestCase;

/**
 * @covers \SortCapy\Digest\DigestRenderer
 */
final class DigestRendererTest extends TestCase {

	private const NOW = 1_794_643_200; // 2026-11-16 07:00:00 UTC.

	protected function set_up(): void {
		parent::set_up();
		$this->stubTranslationFunctions();
		$escape = static fn ( $text ): string => htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
		Functions\when( 'esc_html' )->alias( $escape );
		Functions\when( 'esc_attr' )->alias( $escape );
		Functions\when( 'esc_url' )->alias( $escape );
		Functions\when( 'esc_html__' )->alias( $escape );
		Functions\when( 'number_format_i18n' )->alias( static fn ( $number, $decimals = 0 ): string => number_format( (float) $number, (int) $decimals ) );
		Functions\when( 'wp_date' )->alias( static fn ( string $format, int $time, ?DateTimeZone $zone = null ): string => ( new DateTimeImmutable( '@' . $time ) )->setTimezone( $zone ?? new DateTimeZone( 'UTC' ) )->format( $format ) );
		Functions\when( 'get_option' )->alias(
			static function ( string $name, $fallback = false ) {
				return 'date_format' === $name ? 'F j, Y' : $fallback;
			}
		);
		Functions\when( 'human_time_diff' )->justReturn( '2 days' );
		Functions\when( 'get_locale' )->justReturn( 'fr_FR' );
		Functions\when( 'is_rtl' )->justReturn( false );
	}

	/**
	 * A busy week.
	 *
	 * @param array<string, mixed> $changes Fields to replace.
	 * @return array<string, mixed>
	 */
	private static function figures( array $changes = array() ): array {
		return $changes + array(
			'period'             => array(
				'first' => '2026-11-09',
				'last'  => '2026-11-15',
			),
			'generated_at'       => self::NOW,
			'sample'             => false,
			'decisions'          => 1200,
			'previous_decisions' => 1000,
			'errors'             => 3,
			'spam'               => array(
				'stopped' => 412,
				'held'    => 9,
			),
			'previous_spam'      => array(
				'stopped' => 400,
				'held'    => 2,
			),
			'queue'              => array(
				'size'   => 7,
				'oldest' => '2026-11-14T07:00:00+00:00',
			),
			'accuracy'           => array(
				'checked' => 50,
				'correct' => 48,
				'rate'    => 0.96,
			),
			'previous_accuracy'  => 0.93,
			'cost'               => array(
				'week'         => 27_000_000,
				'previous'     => 25_000_000,
				'month'        => 61_000_000,
				'month_first'  => '2026-11-01',
				'per_1000'     => 22_500_000,
				'shadow_month' => null,
			),
			'sources'            => array(
				array(
					'id'        => 'comments',
					'label'     => 'Comments <script>alert(1)</script>',
					'decisions' => 1000,
					'auto'      => 980,
					'waiting'   => 5,
				),
			),
			'more_sources'       => 2,
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function links(): array {
		return array(
			'site_name'       => 'Ada & Co "Shop"',
			'site_url'        => 'https://example.org/',
			'review_url'      => 'https://example.org/wp-admin/admin.php?page=sortcapy-review',
			'dashboard_url'   => 'https://example.org/wp-admin/admin.php?page=sortcapy',
			'settings_url'    => 'https://example.org/wp-admin/admin.php?page=sortcapy-settings',
			'manage_url'      => 'https://example.org/wp-admin/admin.php?page=sortcapy-settings&section=email',
			'unsubscribe_url' => 'https://example.org/wp-admin/admin-post.php?action=sortcapy_digest_unsubscribe&user=3&token=abc',
			'logo_src'        => 'cid:sortcapy-logo',
		);
	}

	public function test_subject_and_preheader(): void {
		$mail = ( new DigestRenderer() )->render( self::figures(), array(), self::links() );

		$this->assertSame( '[Ada & Co "Shop"] SortCapy, your week: 412 spam stopped, 7 to review', $mail['subject'] );
		$this->assertSame( '1,200 decisions from November 9 – November 15, 2026.', $mail['preheader'] );

		$test = ( new DigestRenderer() )->render( self::figures(), array(), self::links(), true );
		$this->assertStringStartsWith( '[Test] [Ada & Co', $test['subject'] );
		$this->assertStringContainsString( 'This is a test sent from SortCapy', $test['html'] );
	}

	public function test_the_html_is_escaped_and_mail_safe(): void {
		$html = ( new DigestRenderer() )->render( self::figures(), array(), self::links() )['html'];

		// Values from the site are escaped, never markup.
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringContainsString( 'Comments &lt;script&gt;alert(1)&lt;/script&gt;', $html );
		$this->assertStringContainsString( 'Ada &amp; Co &quot;Shop&quot;', $html );
		// The document says its language; the logo is the embedded image.
		$this->assertStringContainsString( '<html lang="fr-FR" dir="ltr">', $html );
		$this->assertStringContainsString( 'src="cid:sortcapy-logo"', $html );
		$this->assertStringContainsString( 'alt="SortCapy"', $html );
		// No script, no remote image or stylesheet, nothing that tracks an opening.
		$this->assertDoesNotMatchRegularExpression( '/<script|<link|src="https?:|url\(/i', $html ); // phpcs:ignore WordPress.WP.EnqueuedResources -- A pattern, not a script.
		// Brand colours, inline.
		$this->assertStringContainsString( 'background-color:' . Palette::color( 'primary' ), $html );
		$this->assertStringContainsString( 'background-color:' . Palette::color( 'background' ), $html );
		// Layout tables are presentation for screen readers; the integration table has headers.
		$this->assertStringContainsString( '<table role="presentation"', $html );
		$this->assertStringContainsString( '<th scope="col"', $html );
		// Something waits: the button opens the review queue.
		$this->assertStringContainsString( 'page=sortcapy-review', $html );
		$this->assertStringContainsString( 'See the items to review', $html );
		$this->assertStringContainsString( 'action=sortcapy_digest_unsubscribe&amp;user=3&amp;token=abc', $html );
		// The setting has its own section on the settings page.
		$this->assertStringContainsString( 'page=sortcapy-settings&amp;section=email', $html );
	}

	public function test_the_plain_text_part_says_the_same(): void {
		$text = ( new DigestRenderer() )->render(
			self::figures(),
			array(
				array(
					'severity' => 'critical',
					'text'     => 'OpenRouter refused the SortCapy API key',
				),
			),
			self::links()
		)['text'];

		$this->assertStringContainsString( "Spam stopped: 412\n  + 9 held for a person\n  ▲ 12 more than last week", $text );
		$this->assertStringContainsString( "To review: 7\n  The oldest has waited 2 days", $text );
		$this->assertStringContainsString( "Accuracy: 96%\n  On 50 items a person checked\n  ▲ 3 points up from last week", $text );
		$this->assertStringContainsString( "Cost: \$0.0270\n  This month so far: \$0.0610\n  Last week: \$0.0250\n  \$0.0225 per 1,000 decisions", $text );
		$this->assertStringContainsString( 'This month so far: $0.0610', $text );
		$this->assertStringContainsString( '- Comments <script>alert(1)</script>: 1,000 decisions, 980 automatic, 5 for a person', $text );
		$this->assertStringContainsString( 'And 2 more integrations, on the Overview.', $text );
		$this->assertStringContainsString( "Needs your attention\n- OpenRouter refused the SortCapy API key", $text );
		$this->assertStringContainsString( 'Manage the weekly summary: https://example.org/wp-admin/admin.php?page=sortcapy-settings&section=email', $text );
		$this->assertStringContainsString( 'Unsubscribe: https://example.org/wp-admin/admin-post.php?action=sortcapy_digest_unsubscribe&user=3&token=abc', $text );
		$this->assertStringNotContainsString( '<', str_replace( '<script>alert(1)</script>', '', $text ) );
	}

	public function test_too_few_checks_show_no_accuracy(): void {
		$figures = self::figures(
			array(
				'accuracy' => array(
					'checked' => 4,
					'correct' => 4,
					'rate'    => null,
				),
			)
		);
		$text    = ( new DigestRenderer() )->render( $figures, array(), self::links() )['text'];

		$this->assertStringContainsString( "Accuracy: —\n  Only 4 items checked this week (10 needed)", $text );
	}

	public function test_a_quiet_week(): void {
		$figures = self::figures(
			array(
				'decisions' => 0,
				'spam'      => array(
					'stopped' => 0,
					'held'    => 0,
				),
				'queue'     => array(
					'size'   => 0,
					'oldest' => null,
				),
				'sources'   => array(),
			)
		);
		$mail    = ( new DigestRenderer() )->render( $figures, array(), self::links() );

		$this->assertSame( 'A quiet week: SortCapy had nothing to sort.', $mail['preheader'] );
		$this->assertStringContainsString( 'A quiet week: SortCapy had nothing to sort and nothing waits for a person.', $mail['html'] );
		$this->assertStringNotContainsString( 'By integration', $mail['html'] );
		$this->assertStringNotContainsString( 'Spam stopped', $mail['text'] );
	}

	public function test_no_unsubscribe_link_for_someone_off_the_list(): void {
		$links                    = self::links();
		$links['unsubscribe_url'] = null;
		$mail                     = ( new DigestRenderer() )->render( self::figures(), array(), $links );

		$this->assertStringNotContainsString( 'Unsubscribe', $mail['html'] );
		$this->assertStringNotContainsString( 'Unsubscribe', $mail['text'] );
	}

	public function test_amounts_keep_readable_decimals(): void {
		$this->assertSame( '$0.00', DigestRenderer::money( 0 ) );
		$this->assertSame( '$0.00002', DigestRenderer::money( 20_000 ) );
		$this->assertSame( '$0.0450', DigestRenderer::money( 45_000_000 ) );
		$this->assertSame( '$12.35', DigestRenderer::money( 12_345_000_000 ) );
	}
}
