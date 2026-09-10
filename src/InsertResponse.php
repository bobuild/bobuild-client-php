<?php

declare(strict_types=1);

namespace Bobuild;

final class InsertResponse
{
    public function __construct(
        public readonly bool $success,
        public readonly string $error,
        public readonly string $object,
        public readonly int $id,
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
            object: (string) ($data['object'] ?? ''),
            id: (int) ($data['id'] ?? 0),
        );
    }
}
