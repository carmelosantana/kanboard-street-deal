<?php

declare(strict_types=1);

namespace Kanboard\Plugin\StreetDeal\Engine;

use InvalidArgumentException;

final readonly class Difficulty
{
    private function __construct(
        public string $id,
        public float $patrol,
        public float $bad,
        public float $seize,
    ) {
    }

    public static function get(string $id): self
    {
        return match ($id) {
            'classic' => new self($id, 2.5, 2.0, 1.5),
            'fair' => new self($id, 1.0, 1.0, 1.0),
            default => throw new InvalidArgumentException("Unknown difficulty: $id"),
        };
    }
}
