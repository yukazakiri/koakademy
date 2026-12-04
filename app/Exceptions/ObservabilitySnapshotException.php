<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * Raised when publishing or removing the observability runtime snapshot fails.
 * Separated from generic RuntimeException so controllers never expose raw
 * database or infrastructure exception messages to end users.
 */
final class ObservabilitySnapshotException extends RuntimeException {}
