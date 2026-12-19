<?php

declare(strict_types=1);

namespace Seller360Site;

/**
 * A hold was refused because at least one line is short (code `short`).
 *
 * Nothing was held. `getLines()` gives each line's status
 * (`row`, `quantity`, `available`, `why`).
 */
class ShortError extends ApiError
{
    /**
     * Each line's status, from `context.lines`.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getLines(): array
    {
        $context = $this->getContext();
        return isset($context['lines']) && is_array($context['lines']) ? array_values($context['lines']) : [];
    }
}
