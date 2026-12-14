<?php

declare(strict_types=1);

namespace Bobuild;

/**
 * One page from a List endpoint.
 */
final class ListPage
{
    /**
     * @param list<array<string, mixed>> $items Records on this page.
     */
    public function __construct(
        public readonly int $status,
        public readonly array $items,
        public readonly ?string $next,
        public readonly ?int $retryAfter,
        public readonly string $error,
        public readonly string $url,
    ) {
    }
}
