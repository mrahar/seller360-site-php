<?php

declare(strict_types=1);

namespace Seller360Site;

/**
 * Base class of every exception the library throws on its own.
 *
 * Catch this to handle any Seller 360 failure in one place.
 */
class Seller360Error extends \RuntimeException
{
}
