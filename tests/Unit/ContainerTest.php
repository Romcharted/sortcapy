<?php
/**
 * Unit tests for the autowiring container.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Unit;

use SortCapy\Container;
use SortCapy\ContainerException;
use SortCapy\Tests\Unit\Fixtures\AbstractService;
use SortCapy\Tests\Unit\Fixtures\CircularA;
use SortCapy\Tests\Unit\Fixtures\DependsOnNoDependency;
use SortCapy\Tests\Unit\Fixtures\NestedDependencies;
use SortCapy\Tests\Unit\Fixtures\NoDependency;
use SortCapy\Tests\Unit\Fixtures\PrivateConstructor;
use SortCapy\Tests\Unit\Fixtures\Replaceable;
use SortCapy\Tests\Unit\Fixtures\ServiceInterface;
use SortCapy\Tests\Unit\Fixtures\WithDefaultScalar;
use SortCapy\Tests\Unit\Fixtures\WithRequiredScalar;
use Yoast\WPTestUtils\BrainMonkey\TestCase;

require_once __DIR__ . '/Fixtures/Services.php';

/**
 * @covers \SortCapy\Container
 */
final class ContainerTest extends TestCase {

	private Container $container;

	protected function set_up(): void {
		parent::set_up();
		$this->container = new Container();
	}

	public function test_get_builds_a_class_without_constructor(): void {
		$this->assertInstanceOf( NoDependency::class, $this->container->get( NoDependency::class ) );
	}

	public function test_get_returns_a_shared_instance(): void {
		$this->assertSame(
			$this->container->get( NoDependency::class ),
			$this->container->get( NoDependency::class )
		);
	}

	public function test_get_accepts_a_leading_backslash(): void {
		$this->assertSame(
			$this->container->get( NoDependency::class ),
			$this->container->get( '\\' . NoDependency::class )
		);
	}

	public function test_get_autowires_constructor_dependencies(): void {
		$service = $this->container->get( DependsOnNoDependency::class );

		$this->assertSame( $this->container->get( NoDependency::class ), $service->dependency );
	}

	public function test_get_autowires_nested_dependencies_and_reuses_them(): void {
		$service = $this->container->get( NestedDependencies::class );

		$this->assertSame( $service->second, $service->first->dependency );
	}

	public function test_get_uses_default_values_for_scalar_parameters(): void {
		$this->assertSame( 2, $this->container->get( WithDefaultScalar::class )->retries );
	}

	public function test_get_throws_on_scalar_parameter_without_default(): void {
		$this->expectException( ContainerException::class );
		$this->expectExceptionMessage( '$api_key' );

		$this->container->get( WithRequiredScalar::class );
	}

	public function test_get_throws_on_circular_dependency(): void {
		$this->expectException( ContainerException::class );
		$this->expectExceptionMessage( 'Circular dependency' );

		$this->container->get( CircularA::class );
	}

	public function test_get_refuses_classes_outside_the_namespace(): void {
		$this->expectException( ContainerException::class );
		$this->expectExceptionMessage( 'outside the SortCapy namespace' );

		$this->container->get( \ArrayObject::class );
	}

	public function test_get_throws_on_unknown_class(): void {
		$this->expectException( ContainerException::class );

		$this->container->get( 'SortCapy\\DoesNotExist' );
	}

	/**
	 * @dataProvider data_not_instantiable
	 *
	 * @param class-string $id Class that cannot be built.
	 */
	public function test_get_throws_on_not_instantiable_class( string $id ): void {
		$this->expectException( ContainerException::class );
		$this->expectExceptionMessage( 'not instantiable' );

		$this->container->get( $id );
	}

	/**
	 * @return array<string, array{class-string}>
	 */
	public function data_not_instantiable(): array {
		return array(
			'abstract class'      => array( AbstractService::class ),
			'interface'           => array( ServiceInterface::class ),
			'private constructor' => array( PrivateConstructor::class ),
		);
	}

	public function test_has(): void {
		$this->assertTrue( $this->container->has( NoDependency::class ) );
		$this->assertFalse( $this->container->has( 'SortCapy\\DoesNotExist' ) );
		$this->assertFalse( $this->container->has( \ArrayObject::class ) );
		$this->assertFalse( $this->container->has( ServiceInterface::class ) );
	}

	public function test_replace_overrides_a_service(): void {
		$fake = new class() extends Replaceable {
			public function name(): string {
				return 'fake';
			}
		};

		$this->container->replace( Replaceable::class, $fake );

		$this->assertSame( 'fake', $this->container->get( Replaceable::class )->name() );
		$this->assertTrue( $this->container->has( Replaceable::class ) );
	}

	public function test_replace_is_used_when_autowiring_dependents(): void {
		$fake = new NoDependency();
		$this->container->replace( NoDependency::class, $fake );

		$this->assertSame( $fake, $this->container->get( DependsOnNoDependency::class )->dependency );
	}

	public function test_replace_rejects_an_instance_of_another_class(): void {
		$this->expectException( ContainerException::class );

		$this->container->replace( Replaceable::class, new NoDependency() );
	}

	public function test_a_bound_instance_survives_resets(): void {
		$bound = new NoDependency();
		$this->container->bind( NoDependency::class, $bound );
		$this->container->reset_all_resolved();
		$this->container->reset_replacements();

		$this->assertSame( $bound, $this->container->get( NoDependency::class ) );
		$this->assertTrue( $this->container->has( NoDependency::class ) );
	}

	public function test_a_replacement_wins_over_a_binding(): void {
		$this->container->bind( NoDependency::class, new NoDependency() );
		$fake = new NoDependency();
		$this->container->replace( NoDependency::class, $fake );

		$this->assertSame( $fake, $this->container->get( NoDependency::class ) );
	}

	public function test_bind_rejects_an_instance_of_another_class(): void {
		$this->expectException( ContainerException::class );

		$this->container->bind( Replaceable::class, new NoDependency() );
	}

	public function test_reset_replacements_restores_the_real_service(): void {
		$this->container->replace( Replaceable::class, new class() extends Replaceable {} );
		$this->container->reset_replacements();

		$this->assertSame( Replaceable::class, get_class( $this->container->get( Replaceable::class ) ) );
	}

	public function test_reset_all_resolved_builds_new_instances(): void {
		$first = $this->container->get( NoDependency::class );
		$this->container->reset_all_resolved();

		$this->assertNotSame( $first, $this->container->get( NoDependency::class ) );
	}
}
