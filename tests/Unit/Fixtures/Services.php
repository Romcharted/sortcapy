<?php
/**
 * Classes used by ContainerTest.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Unit\Fixtures;

final class NoDependency {
}

final class DependsOnNoDependency {
	public function __construct( public NoDependency $dependency ) {
	}
}

final class NestedDependencies {
	public function __construct( public DependsOnNoDependency $first, public NoDependency $second ) {
	}
}

final class WithDefaultScalar {
	public function __construct( public NoDependency $dependency, public int $retries = 2 ) {
	}
}

final class WithRequiredScalar {
	public function __construct( public string $api_key ) {
	}
}

final class CircularA {
	public function __construct( public CircularB $b ) {
	}
}

final class CircularB {
	public function __construct( public CircularA $a ) {
	}
}

abstract class AbstractService {
}

interface ServiceInterface {
}

class Replaceable {
	public function name(): string {
		return 'real';
	}
}

final class PrivateConstructor {
	private function __construct() {
	}
}
