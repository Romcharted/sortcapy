<?php
/**
 * Encryption of stored secrets.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Unit\Settings;

use Brain\Monkey\Functions;
use SortCapy\Settings\DecryptionException;
use SortCapy\Settings\Encryptor;
use Yoast\WPTestUtils\BrainMonkey\TestCase;

/**
 * @covers \SortCapy\Settings\Encryptor
 */
final class EncryptorTest extends TestCase {

	private const SECRET = 'sk-or-v1-unit-test-secret-not-a-real-key-0123456789';

	protected function set_up(): void {
		parent::set_up();
		$this->use_salt( 'logged-in-key-and-salt-of-the-test-site' );
	}

	private function use_salt( string $salt ): void {
		Functions\when( 'wp_salt' )->justReturn( $salt );
	}

	public function test_round_trip(): void {
		$encryptor = new Encryptor();

		$this->assertSame( self::SECRET, $encryptor->decrypt( $encryptor->encrypt( self::SECRET ) ) );
	}

	public function test_ciphertext_is_versioned_and_never_contains_the_secret(): void {
		$payload = ( new Encryptor() )->encrypt( self::SECRET );

		$this->assertStringStartsWith( Encryptor::PREFIX, $payload );
		$this->assertStringNotContainsString( self::SECRET, $payload );
		$this->assertStringNotContainsString( 'unit-test-secret', base64_decode( substr( $payload, 4 ) ) );
	}

	public function test_each_encryption_uses_a_fresh_nonce(): void {
		$encryptor = new Encryptor();

		$this->assertNotSame( $encryptor->encrypt( self::SECRET ), $encryptor->encrypt( self::SECRET ) );
	}

	public function test_the_network_subkey_does_not_open_a_site_value_nor_the_reverse(): void {
		$site    = new Encryptor();
		$network = new Encryptor( Encryptor::SUBKEY_NETWORK );

		$this->assertSame( self::SECRET, $network->decrypt( $network->encrypt( self::SECRET ) ) );
		try {
			$site->decrypt( $network->encrypt( self::SECRET ) );
			$this->fail( 'A network value opened with the site subkey.' );
		} catch ( DecryptionException ) {
			$this->addToAssertionCount( 1 );
		}
		$this->expectException( DecryptionException::class );
		$network->decrypt( $site->encrypt( self::SECRET ) );
	}

	public function test_changed_salts_make_the_value_unreadable(): void {
		$payload = ( new Encryptor() )->encrypt( self::SECRET );
		$this->use_salt( 'the-salts-were-rotated' );

		$this->expectException( DecryptionException::class );
		( new Encryptor() )->decrypt( $payload );
	}

	public function test_altered_ciphertext_is_detected(): void {
		$payload = ( new Encryptor() )->encrypt( self::SECRET );
		$raw     = base64_decode( substr( $payload, 4 ) );
		$raw[30] = chr( ord( $raw[30] ) ^ 1 );

		$this->expectException( DecryptionException::class );
		( new Encryptor() )->decrypt( Encryptor::PREFIX . base64_encode( $raw ) );
	}

	/**
	 * @dataProvider malformed
	 */
	public function test_malformed_values_are_rejected( string $payload ): void {
		$this->expectException( DecryptionException::class );
		( new Encryptor() )->decrypt( $payload );
	}

	public static function malformed(): array {
		return array(
			'plaintext'    => array( self::SECRET ),
			'bad base64'   => array( 'sc1:***' ),
			'too short'    => array( 'sc1:' . base64_encode( 'short' ) ),
			'other prefix' => array( 'sc9:' . base64_encode( str_repeat( 'a', 64 ) ) ),
		);
	}
}
