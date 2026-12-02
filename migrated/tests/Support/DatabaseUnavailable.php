<?php

declare(strict_types=1);

namespace MedCare\Tests\Support;

use RuntimeException;

/**
 * Thrown when the isolated test database cannot be reached or provisioned.
 * Tests catch this and mark themselves skipped (never passed).
 */
final class DatabaseUnavailable extends RuntimeException
{
}
