<?php

declare(strict_types=1);

namespace Seller360Site;

/**
 * A product content answer is over the API's limits (100 products and 500
 * variants per answer). Raised before anything is sent.
 *
 * The API does not allow splitting one answer into several calls, so the
 * command must be refused (`Refusal`) or answered with fewer products.
 */
class ContentLimitError extends Seller360Error
{
    /** @var int */
    private $products;

    /** @var int */
    private $variants;

    /**
     * @param string $message  What is over the limit.
     * @param int    $products Products in the answer.
     * @param int    $variants Variants in the answer.
     */
    public function __construct(string $message, int $products, int $variants)
    {
        parent::__construct($message);
        $this->products = $products;
        $this->variants = $variants;
    }

    /**
     * Products in the answer.
     *
     * @return int
     */
    public function getProducts(): int
    {
        return $this->products;
    }

    /**
     * Variants in the answer, summed over the products.
     *
     * @return int
     */
    public function getVariants(): int
    {
        return $this->variants;
    }
}
