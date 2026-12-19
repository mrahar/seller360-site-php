<?php

declare(strict_types=1);

namespace Seller360;

/**
 * A webhook delivery failed signature verification (missing or malformed
 * header, stale timestamp, or no matching `v1`). Answer it with HTTP 400.
 */
class SignatureError extends Seller360Error
{
}
