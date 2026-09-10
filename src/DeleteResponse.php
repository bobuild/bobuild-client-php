<?php

declare(strict_types=1);

namespace Bobuild;

final class DeleteResponse
{
    public function __construct(
        public readonly bool $success,
        public readonly string $error,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            success: (bool) ($data['success'] ?? false),
            error: (string) ($data['error'] ?? ''),
        );
    }
}
