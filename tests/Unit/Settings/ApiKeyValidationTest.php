<?php
/**
 * Key validation and fingerprint.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Unit\Settings;

use Brain\Monkey\Functions;
use SortCapy\Settings\ApiKeyStore;
use SortCapy\Settings\InvalidKeyException;
use Yoast\WPTestUtils\BrainMonkey\TestCase;

/**
 * @covers \SortCapy\Settings\ApiKeyStore::validate
 * @covers \SortCapy\Settings\ApiKeyStore::fingerprint
 */
final class ApiKeyValidationTest extends TestCase {

	protected function set_up(): void {
		parent::set_up();
		Functions\stubTranslationFunctions();
	}

	public function test_fingerprint_is_the_start_of_the_sha256(): void {
		$key = 'sk-or-v1-fingerprint-example';

		$this->assertSame( substr( hash( 'sha256', $key ), 0, 8 ), ApiKeyStore::fingerprint( $key ) );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{8}$/', ApiKeyStore::fingerprint( $key ) );
	}

	public function test_fingerprint_reveals_no_character_of_the_key(): void {
		$key = 'abcdefgh12345678';

		foreach ( array( substr( $key, 0, 4 ), substr( $key, -4 ) ) as $part ) {
			$this->assertStringNotContainsString( $part, ApiKeyStore::fingerprint( $key ) );
		}
	}

	public function test_surrounding_whitespace_is_trimmed(): void {
		$this->assertSame( 'sk-or-v1-abcdef', ApiKeyStore::validate( "  sk-or-v1-abcdef\n" ) );
	}

	/**
	 * @dataProvider invalid_keys
	 */
	public function test_invalid_keys_are_rejected( string $key ): void {
		try {
			ApiKeyStore::validate( $key );
			$this->fail( 'Expected an invalid key.' );
		} catch ( InvalidKeyException $error ) {
			$this->assertSame( 'sortcapy_invalid_key', $error->error_code );
			if ( '' !== trim( $key ) ) {
				$this->assertStringNotContainsString( trim( $key ), $error->getMessage() );
			}
		}
	}

	public static function invalid_keys(): array {
		return array(
			'empty'        => array( '' ),
			'too short'    => array( 'abc' ),
			'inner space'  => array( 'sk-or v1-abcdef' ),
			'non ascii'    => array( 'sk-or-v1-é-abcdef' ),
			'too long'     => array( str_repeat( 'a', 513 ) ),
			'control char' => array( "sk-or-v1-abc\x00def" ),
		);
	}
}
