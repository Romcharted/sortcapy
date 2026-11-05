<?php
/**
 * Dependency injection container.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy;

// Exception messages are developer-facing and built from class names; they are
// never rendered as HTML.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

use ReflectionClass;
use ReflectionException;
use ReflectionNamedType;

/**
 * Small autowiring container, modelled on WooCommerce's RuntimeContainer.
 *
 * Any concrete class of the SortCapy namespace can be resolved: constructor
 * parameters typed with a class are resolved recursively, scalar parameters
 * must have a default value. Every class is a shared instance (one per
 * container). Tests swap a service with replace().
 */
final class Container {

	private const NAMESPACE_PREFIX = 'SortCapy\\';

	/**
	 * Instances already built, keyed by class name.
	 *
	 * @var array<string, object>
	 */
	private array $resolved = array();

	/**
	 * Instances provided by replace(), keyed by class name.
	 *
	 * @var array<string, object>
	 */
	private array $replacements = array();

	/**
	 * Instances provided by bind(), keyed by class name.
	 *
	 * @var array<string, object>
	 */
	private array $bound = array();

	/**
	 * Classes being built, to detect circular dependencies.
	 *
	 * @var array<string, true>
	 */
	private array $resolving = array();

	/**
	 * Returns the shared instance of a class, building it if needed.
	 *
	 * @template T of object
	 * @param string $id Fully qualified class name.
	 * @phpstan-param class-string<T> $id
	 * @return object
	 * @phpstan-return T
	 * @throws ContainerException When the class cannot be built.
	 */
	public function get( string $id ): object {
		$key = ltrim( $id, '\\' );

		$instance = $this->replacements[ $key ] ?? $this->bound[ $key ] ?? $this->resolved[ $key ] ?? null;
		if ( null === $instance ) {
			$instance               = $this->build( $key );
			$this->resolved[ $key ] = $instance;
		}

		if ( ! $instance instanceof $id ) {
			throw new ContainerException( sprintf( 'Service %s is not an instance of itself.', $id ) );
		}

		return $instance;
	}

	/**
	 * Whether get() can return an instance for this id.
	 *
	 * @param string $id Fully qualified class name.
	 */
	public function has( string $id ): bool {
		$id = ltrim( $id, '\\' );

		if ( isset( $this->replacements[ $id ] ) || isset( $this->bound[ $id ] ) || isset( $this->resolved[ $id ] ) ) {
			return true;
		}

		if ( ! $this->is_managed( $id ) || ! $this->exists( $id ) ) {
			return false;
		}

		return ( new ReflectionClass( $id ) )->isInstantiable();
	}

	/**
	 * Replaces a service with a given instance (intended for tests).
	 *
	 * @param string $id       Fully qualified class name.
	 * @param object $instance Instance to return from get().
	 * @throws ContainerException When the instance does not match the id.
	 */
	public function replace( string $id, object $instance ): void {
		$id = ltrim( $id, '\\' );
		if ( ! $instance instanceof $id ) {
			throw new ContainerException( sprintf( 'Replacement for %s must be an instance of it.', $id ) );
		}
		$this->replacements[ $id ] = $instance;
	}

	/**
	 * Binds a service to an instance the plugin built and filled itself (the
	 * Source registry, filled once on plugins_loaded). Unlike resolved
	 * instances, it survives reset_all_resolved() and reset_replacements().
	 *
	 * @param string $id       Fully qualified class name.
	 * @param object $instance Instance to return from get().
	 * @throws ContainerException When the instance does not match the id.
	 */
	public function bind( string $id, object $instance ): void {
		$id = ltrim( $id, '\\' );
		if ( ! $instance instanceof $id ) {
			throw new ContainerException( sprintf( 'Binding for %s must be an instance of it.', $id ) );
		}
		$this->bound[ $id ] = $instance;
	}

	/**
	 * Drops every replacement made with replace().
	 */
	public function reset_replacements(): void {
		$this->replacements = array();
	}

	/**
	 * Forgets every built instance so the next get() builds fresh ones.
	 */
	public function reset_all_resolved(): void {
		$this->resolved = array();
	}

	/**
	 * Builds a new instance by reflection.
	 *
	 * @param string $id Fully qualified class name.
	 * @throws ContainerException When the class cannot be built.
	 */
	private function build( string $id ): object {
		if ( ! $this->is_managed( $id ) ) {
			throw new ContainerException( sprintf( 'Class %s is outside the SortCapy namespace.', $id ) );
		}
		if ( ! $this->exists( $id ) ) {
			throw new ContainerException( sprintf( 'Class %s does not exist.', $id ) );
		}
		if ( isset( $this->resolving[ $id ] ) ) {
			throw new ContainerException(
				sprintf( 'Circular dependency: %s.', implode( ' -> ', array_merge( array_keys( $this->resolving ), array( $id ) ) ) )
			);
		}

		$class = new ReflectionClass( $id );
		if ( ! $class->isInstantiable() ) {
			throw new ContainerException( sprintf( 'Class %s is not instantiable.', $id ) );
		}

		$this->resolving[ $id ] = true;
		try {
			$constructor = $class->getConstructor();
			if ( null === $constructor ) {
				return $class->newInstance();
			}

			$arguments = array();
			foreach ( $constructor->getParameters() as $parameter ) {
				$type = $parameter->getType();
				if ( $type instanceof ReflectionNamedType && ! $type->isBuiltin() && $this->exists( $type->getName() ) ) {
					$arguments[] = $this->get( $type->getName() );
					continue;
				}
				if ( $parameter->isDefaultValueAvailable() ) {
					$arguments[] = $parameter->getDefaultValue();
					continue;
				}
				throw new ContainerException(
					sprintf( 'Cannot resolve parameter $%s of %s::__construct().', $parameter->getName(), $id )
				);
			}

			return $class->newInstanceArgs( $arguments );
		} catch ( ReflectionException $e ) {
			throw new ContainerException( $e->getMessage(), 0, $e );
		} finally {
			unset( $this->resolving[ $id ] );
		}//end try
	}

	/**
	 * Whether a class or interface with this name can be autoloaded.
	 *
	 * @param string $id Fully qualified name.
	 * @phpstan-assert-if-true class-string $id
	 */
	private function exists( string $id ): bool {
		return class_exists( $id ) || interface_exists( $id );
	}

	/**
	 * Whether a class belongs to the namespace this container manages.
	 *
	 * @param string $id Fully qualified class name.
	 */
	private function is_managed( string $id ): bool {
		return str_starts_with( $id, self::NAMESPACE_PREFIX );
	}
}
