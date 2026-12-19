<?php

declare(strict_types=1);

namespace Seller360;

/**
 * The key is missing, wrong, revoked or lacks access (HTTP 401 or 403).
 */
class AuthenticationError extends ApiError
{
}
