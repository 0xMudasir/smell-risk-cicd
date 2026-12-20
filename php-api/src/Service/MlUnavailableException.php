<?php

declare(strict_types=1);

namespace SmellRisk\Api\Service;

use RuntimeException;

/**
 * The ML service could not be reached, timed out, or failed. Reported to clients as 502.
 */
final class MlUnavailableException extends RuntimeException
{
}
