<?php

declare(strict_types=1);

namespace Seller360;

/**
 * The server could not be reached, timed out, or answered something that is
 * not the API's JSON, after every retry.
 */
class TransportError extends Seller360Error
{
}
