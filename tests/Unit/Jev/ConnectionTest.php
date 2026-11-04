<?php
/**
 * Connection and privacy fields.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Unit\Jev;

use LogicException;
use SortCapy\Jev\Connection;
use SortCapy\Jev\Privacy;
use SortCapy\Jev\ProviderId;
use SortCapy\Jev\ProviderProfiles;
use Yoast\WPTestUtils\BrainMonkey\TestCase;

/**
 * @covers \SortCapy\Jev\Connection
 * @covers \SortCapy\Jev\Privacy
 * @covers \SortCapy\Jev\ProviderProfile
 * @covers \SortCapy\Jev\ProviderProfiles
 */
final class ConnectionTest extends TestCase {

	private const KEY = 'sk-or-v1-secret-for-connection-test';

	private function connection( ProviderId $id = ProviderId::OpenRouter ): Connection {
		$profile = ( new ProviderProfiles() )->get( $id );
		return new Connection( $profile, $profile->default_model(), new Privacy(), self::KEY );
	}

	public function test_the_key_is_hidden_from_var_dump_and_print_r(): void {
		$connection = $this->connection();

		$this->assertStringNotContainsString( self::KEY, print_r( $connection, true ) );
		ob_start();
		var_dump( $connection );
		$this->assertStringNotContainsString( self::KEY, (string) ob_get_clean() );
	}

	public function test_a_connection_cannot_be_serialized(): void {
		$this->expectException( LogicException::class );
		serialize( $this->connection() );
	}

	public function test_redact_removes_an_echoed_key(): void {
		$this->assertSame( 'Invalid key [redacted]', $this->connection()->redact( 'Invalid key ' . self::KEY ) );
	}

	public function test_authorization_header(): void {
		$this->assertSame( 'Bearer ' . self::KEY, $this->connection()->authorization() );
	}

	public function test_endpoints_and_pinned_models(): void {
		$profiles = new ProviderProfiles();

		$this->assertSame( 'https://openrouter.ai/api/v1/systemone', $profiles->get( ProviderId::OpenRouter )->endpoint() );
		$this->assertSame( 'https://api.typesafe.ai/v1/systemone', $profiles->get( ProviderId::TypeSafe )->endpoint() );
		$this->assertSame( 'https://ai-gateway.vercel.sh/typesafe/v1/systemone', $profiles->get( ProviderId::Vercel )->endpoint() );

		$this->assertSame( 'typesafe/jev-1.14', $profiles->get( ProviderId::OpenRouter )->default_model() );
		$this->assertSame( 'jev-1.14.0', $profiles->get( ProviderId::TypeSafe )->default_model() );
		$this->assertSame( 'typesafe-ai/jev-1.14.0', $profiles->get( ProviderId::Vercel )->default_model() );

		foreach ( $profiles->all() as $profile ) {
			foreach ( $profile->models as $model ) {
				$this->assertStringNotContainsString( 'latest', $model, 'Aliases are never offered.' );
			}
		}
	}

	public function test_default_privacy_fields(): void {
		$profiles = new ProviderProfiles();
		$privacy  = new Privacy();

		$this->assertSame(
			array(
				'provider' => array(
					'zdr'             => true,
					'data_collection' => 'deny',
				),
			),
			$profiles->get( ProviderId::OpenRouter )->privacy_fields( $privacy )
		);
		$this->assertSame(
			array( 'providerOptions' => array( 'gateway' => array( 'disallowPromptTraining' => true ) ) ),
			$profiles->get( ProviderId::Vercel )->privacy_fields( $privacy )
		);
		$this->assertSame( array(), $profiles->get( ProviderId::TypeSafe )->privacy_fields( $privacy ) );
	}

	public function test_privacy_fields_follow_the_options(): void {
		$profiles = new ProviderProfiles();
		$privacy  = new Privacy( false, false, false, true );

		$this->assertSame( array(), $profiles->get( ProviderId::OpenRouter )->privacy_fields( $privacy ) );
		$this->assertSame(
			array( 'providerOptions' => array( 'gateway' => array( 'zeroDataRetention' => true ) ) ),
			$profiles->get( ProviderId::Vercel )->privacy_fields( $privacy )
		);
	}

	public function test_privacy_from_array_ignores_bad_values(): void {
		$privacy = Privacy::from_array(
			array(
				'openrouter_zdr'             => false,
				'vercel_zero_data_retention' => 'yes',
			)
		);

		$this->assertFalse( $privacy->openrouter_zdr );
		$this->assertTrue( $privacy->openrouter_deny_data_collection );
		$this->assertFalse( $privacy->vercel_zero_data_retention );
	}
}
