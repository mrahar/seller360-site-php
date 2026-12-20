<?php

declare(strict_types=1);

namespace Seller360Site;

/**
 * Thrown by your `onOrderCommand` or `onProductContent` callback to refuse
 * an order command or a product content request.
 *
 * The message is the formal Persian reason shown in the Seller 360 panel
 * (at most 300 characters; longer text is cut).
 */
class Refusal extends \RuntimeException
{
    /**
     * @param string $reason Formal Persian reason, at most 300 characters.
     */
    public function __construct(string $reason)
    {
        parent::__construct($reason);
    }

    /**
     * The reason given.
     *
     * @return string
     */
    public function getReason(): string
    {
        return $this->getMessage();
    }
}
