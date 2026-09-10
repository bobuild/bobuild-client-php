<?php

declare(strict_types=1);

namespace Bobuild;

final class InsertMultipleResponse
{
    /**
     * @param list<int> $id
     */
    public function __construct(
        public readonly bool $success,
        public readonly string $error,
        public readonly string $object,
        public readonly array $id,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $ids = [];
        foreach ($data['id'] ?? [] as $id) {
            $ids[] = (int) $id;
        }

        return new self(
            success: (bool) ($data['success'] ?? false),
            error: (string) ($data['error'] ?? ''),
            object: (string) ($data['object'] ?? ''),
            id: $ids,
        );
    }
}
