<?php

declare(strict_types=1);

namespace Kanboard\Plugin\StreetDeal\Engine;

use InvalidArgumentException;

final readonly class Pack
{
    /**
     * @param list<array{id: string, label: string, min: int, max: int}> $goods
     * @param list<array{id: string, label: string, note: string, risk: float}> $places
     * @param array<string, string> $text
     */
    private function __construct(
        public string $ruleset,
        public string $name,
        public string $currency,
        public int $days,
        public int $cash,
        public int $debt,
        public int $capacity,
        public int $health,
        public float $debtRate,
        public float $bankRate,
        public string $home,
        public int $healCost,
        public array $goods,
        public array $places,
        public array $text,
    ) {
    }

    public static function load(string $id): self
    {
        $data = match ($id) {
            'city' => require __DIR__ . '/Packs/city.php',
            default => throw new InvalidArgumentException("Unknown pack: $id"),
        };

        return new self(...$data);
    }
}
