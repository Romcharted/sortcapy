<?php
/**
 * Demo mode refused.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Settings;

/**
 * Thrown when the demo mode is turned on while an API key exists, or when a
 * change to real content is attempted in demo mode.
 */
final class DemoRefusedException extends \RuntimeException {
}
