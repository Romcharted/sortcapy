<?php
/**
 * The model of a site already in use when the default changes.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration;

use SortCapy\Db\Migrator;
use SortCapy\Installer;
use SortCapy\Jev\ProviderId;
use SortCapy\Plugin;
use SortCapy\Settings\ApiKeyStore;
use SortCapy\Settings\Settings;
use SortCapy\Stats\ModelHistory;
use Yoast\WPTestUtils\WPIntegration\TestCase;

/**
 * Jev 1.16 became the default model with schema version 10.
 *
 * @covers \SortCapy\Settings\ModelPin
 * @covers \SortCapy\Db\Migrator
 * @covers \SortCapy\Settings\Settings
 */
final class ModelPinTest extends TestCase {

	private const KEY = 'sk-or-v1-model-pin-test-key-0000000000';

	private Settings $settings;

	public function set_up(): void {
		parent::set_up();
		Plugin::instance()->activate();
		Plugin::instance()->container()->reset_all_resolved();
		delete_option( Settings::OPTION );
		delete_option( ApiKeyStore::OPTION );
		delete_option( ModelHistory::OPTION );
		delete_option( Migrator::LOCK_OPTION );
		$this->settings = Plugin::instance()->container()->get( Settings::class );
	}

	private function update_from_schema_9(): void {
		update_option( Migrator::OPTION, 9 );
		Plugin::instance()->container()->get( Installer::class )->maybe_install();
		$this->assertSame( Migrator::VERSION, (int) get_option( Migrator::OPTION ) );
	}

	private function save_key(): void {
		Plugin::instance()->container()->get( ApiKeyStore::class )->save( ProviderId::OpenRouter, self::KEY );
	}

	public function test_a_key_without_a_stored_model_keeps_jev_1_14(): void {
		$this->save_key();
		$this->assertSame( 'typesafe/jev-1.16', $this->settings->model( ProviderId::OpenRouter ), 'Without the update step, the site would switch.' );

		$this->update_from_schema_9();

		$this->assertSame( 'typesafe/jev-1.14', $this->settings->model( ProviderId::OpenRouter ) );
		$this->assertSame( 'jev-1.14.0', $this->settings->model( ProviderId::TypeSafe ) );
		$this->assertSame( 'typesafe-ai/jev-1.14.0', $this->settings->model( ProviderId::Vercel ) );
		$this->assertSame( ProviderId::OpenRouter, $this->settings->provider() );
		$this->assertSame( array(), Plugin::instance()->container()->get( ModelHistory::class )->entries(), 'The model did not change.' );
	}

	public function test_a_stored_model_is_never_changed(): void {
		$this->save_key();
		$this->settings->update( ProviderId::OpenRouter, 'typesafe/jev-1.13' );
		$before = get_option( Settings::OPTION );

		$this->update_from_schema_9();

		$this->assertSame( $before, get_option( Settings::OPTION ) );
	}

	public function test_a_site_without_a_key_takes_the_new_default(): void {
		$this->update_from_schema_9();

		$this->assertFalse( get_option( Settings::OPTION ) );
		$this->assertSame( 'typesafe/jev-1.16', $this->settings->model( ProviderId::OpenRouter ) );
	}

	public function test_the_owner_can_switch_afterwards_and_the_change_is_noted(): void {
		$this->save_key();
		$this->update_from_schema_9();

		$this->settings->update( null, 'typesafe/jev-1.16' );

		$this->assertSame( 'typesafe/jev-1.16', $this->settings->model( ProviderId::OpenRouter ) );
		$this->assertSame(
			array( 'typesafe/jev-1.14', 'typesafe/jev-1.16' ),
			array_column( Plugin::instance()->container()->get( ModelHistory::class )->entries(), 'model' )
		);
	}
}
