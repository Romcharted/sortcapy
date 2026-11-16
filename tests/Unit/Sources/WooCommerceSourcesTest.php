<?php
/**
 * Order signals, risk score, masking and the shared terms Source.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Unit\Sources;

use Brain\Monkey\Functions;
use ReflectionClass;
use SortCapy\Db\MetaMirror;
use SortCapy\Jev\ChoiceAnswer;
use SortCapy\Jev\Result;
use SortCapy\Jev\Usage;
use SortCapy\Pipeline\Decision;
use SortCapy\Pipeline\RealtimeGate;
use SortCapy\Pipeline\Scheduler;
use SortCapy\Sources\Category;
use SortCapy\Sources\Forms\PersonalData;
use SortCapy\Sources\Posts\PostsSource;
use SortCapy\Sources\Posts\TermsSource;
use SortCapy\Sources\Source;
use SortCapy\Sources\SourceSettings;
use SortCapy\Sources\SourceSettingsStore;
use SortCapy\Sources\WooCommerce\OrderSignals;
use SortCapy\Sources\WooCommerce\OrdersSource;
use SortCapy\Sources\WooCommerce\OrderTables;
use Yoast\WPTestUtils\BrainMonkey\TestCase;

/**
 * @covers \SortCapy\Sources\WooCommerce\OrderSignals
 * @covers \SortCapy\Sources\WooCommerce\OrdersSource::risk
 * @covers \SortCapy\Sources\Forms\PersonalData::scrub
 * @covers \SortCapy\Sources\Forms\PersonalData::scrub_emails
 * @covers \SortCapy\Sources\Posts\TermsSource
 */
final class WooCommerceSourcesTest extends TestCase {

	public function set_up(): void {
		parent::set_up();
		Functions\stubTranslationFunctions();
		Functions\when( 'number_format_i18n' )->alias( static fn ( $number, int $decimals = 0 ): string => number_format( (float) $number, $decimals ) );
	}

	public function test_email_domains_are_typed_never_sent(): void {
		$this->assertSame( 'disposable', OrderSignals::email_domain_type( 'Someone@Mailinator.com' ) );
		$this->assertSame( 'disposable', OrderSignals::email_domain_type( 'x@eu.yopmail.com' ), 'A subdomain of a listed domain.' );
		$this->assertSame( 'free webmail', OrderSignals::email_domain_type( 'jane@gmail.com' ) );
		$this->assertSame( 'other', OrderSignals::email_domain_type( 'jane@acme-industries.fr' ) );
		$this->assertSame( 'other', OrderSignals::email_domain_type( 'jane@notmailinator.com' ), 'Only whole labels match.' );
		$this->assertSame( '', OrderSignals::email_domain_type( '' ) );
	}

	public function test_filters_extend_the_domain_lists(): void {
		Functions\when( 'apply_filters' )->alias( static fn ( string $hook, $value ) => 'sortcapy/orders/disposable_domains' === $hook ? array_merge( (array) $value, array( 'throwaway.test' ) ) : $value );
		$this->assertSame( 'disposable', OrderSignals::email_domain_type( 'a@throwaway.test' ) );
	}

	public function test_the_total_is_compared_with_the_store_average(): void {
		$this->assertSame( 4.2, OrderSignals::ratio( 420.0, 100.0 ) );
		$this->assertSame( 0.5, OrderSignals::ratio( 25.0, 50.0 ) );
		$this->assertNull( OrderSignals::ratio( 25.0, 0.0 ), 'No paid order yet: no average.' );
	}

	public function test_addresses_are_compared_on_the_site_only(): void {
		$a = array(
			'address_1' => '12, Rue des Lilas',
			'city'      => 'LYON',
			'postcode'  => '69001',
		);
		$b = array(
			'address_1' => '12 rue des lilas',
			'city'      => 'Lyon',
			'postcode'  => '69 001',
		);
		$this->assertTrue( OrderSignals::same_address( $a, $b ) );
		$this->assertFalse( OrderSignals::same_address( $a, array( 'city' => 'Lagos' ) + $b ) );
	}

	public function test_the_note_lists_the_usual_fraud_signals(): void {
		$flags = OrderSignals::flags(
			array(
				'email_domain'                    => 'disposable',
				'countries_match'                 => false,
				'total_vs_store_average'          => 4.2,
				'orders_same_ip_24h'              => 3,
				'failed_orders_same_customer_24h' => 2,
				'shipping_same_as_billing'        => false,
			)
		);
		$this->assertSame(
			array( 'throwaway e-mail domain', 'countries differ', '4.2 × the average order', '3 other orders from the same IP address today', '2 failed orders today', 'shipped to another address' ),
			$flags
		);
		$this->assertSame(
			array(),
			OrderSignals::flags(
				array(
					'email_domain'           => 'free webmail',
					'countries_match'        => true,
					'total_vs_store_average' => 1.1,
				)
			)
		);
	}

	public function test_texts_sent_with_an_order_lose_their_emails_and_phone_numbers(): void {
		$this->assertSame( 'Call [provided] or [provided]', PersonalData::scrub( 'Call +33 6 12 34 56 78 or jane@example.org' ) );
		$this->assertSame( 'Gift card 100 €, pack of 3', PersonalData::scrub( 'Gift card 100 €, pack of 3' ), 'Short numbers stay.' );
		$this->assertSame( 'Model 2024', PersonalData::scrub( 'Model 2024' ) );
		$this->assertSame( 'Reach [provided]', PersonalData::scrub_emails( 'Reach a.b@c.example.com' ) );
	}

	public function test_the_risk_score_adds_up_the_risky_categories(): void {
		$source   = self::orders();
		$settings = new SourceSettings(
			true,
			0.85,
			0.6,
			array(
				new Category( 'normal', 'Looks normal', 'Normal.', OrdersSource::ACCEPT ),
				new Category( 'suspicious', 'Suspicious', 'Risky.', Source::REVIEW ),
				new Category( 'reseller', 'Reseller', 'Risky too.', Source::REVIEW ),
			)
		);
		$answer   = new ChoiceAnswer(
			'normal',
			0.55,
			array(
				'normal'     => 0.55,
				'suspicious' => 0.3,
				'reseller'   => 0.15,
			)
		);
		$this->assertSame( 45, $source->risk( self::decision( 'normal', 0.55, $answer ), $settings ) );

		$bare = new ChoiceAnswer( 'suspicious', 0.9, array() );
		$this->assertSame( 90, $source->risk( self::decision( 'suspicious', 0.9, $bare ), $settings ), 'Without probabilities: the confidence.' );
		$this->assertSame( 20, $source->risk( self::decision( 'normal', 0.8, new ChoiceAnswer( 'normal', 0.8, array() ) ), $settings ), 'Or its complement.' );
	}

	public function test_orders_and_products_need_the_new_api_and_the_posts_source_does_not(): void {
		$this->assertSame( '1.8', self::orders()->min_core_version() );
		$this->assertSame( MetaMirror::ORDER, self::orders()->object_type() );
		$this->assertSame( array(), self::orders()->hooks(), 'Never in the checkout request.' );
		$this->assertSame( '1.6', PostsTermChoiceTest::source()->min_core_version() );
		$this->assertInstanceOf( TermsSource::class, PostsTermChoiceTest::source() );
		$this->assertSame( 'Choose the term that best describes this content published on a website.', PostsTermChoiceTest::source()->instructions(), 'Unchanged for posts.' );
	}

	private static function orders(): OrdersSource {
		return self::orders_source();
	}

	/**
	 * An orders Source whose collaborators are never called by unit tests.
	 */
	public static function orders_source(): OrdersSource {
		$gate    = ( new ReflectionClass( RealtimeGate::class ) )->newInstanceWithoutConstructor();
		$webhook = ( new ReflectionClass( \SortCapy\Sources\Forms\Webhook::class ) )->newInstanceWithoutConstructor();
		return new OrdersSource( new SourceSettingsStore(), new MetaMirror(), new Scheduler(), $gate, new OrderSignals( new OrderTables() ), new OrderTables(), $webhook );
	}

	private static function decision( string $label, float $confidence, ChoiceAnswer $answer ): Decision {
		$result = new Result( 'typesafe/jev-1.14', array( Source::QUESTION => $answer ), new Usage( 300, 20, null ) );
		return new Decision( Decision::AUTO, $label, $confidence, null, $result, null, 100, 'v', 'openrouter', 'typesafe/jev-1.14', Decision::CONTEXT_RECHECK );
	}
}
