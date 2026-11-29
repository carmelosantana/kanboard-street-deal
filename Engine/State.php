<?php

declare(strict_types=1);

namespace Kanboard\Plugin\StreetDeal\Engine;

final class State
{
    /**
     * @param array<string, int> $prices
     * @param array<string, string|int>|null $pending
     * @param array<string, int> $hold
     * @param array<string, int> $paid
     * @param list<array{kind: string, text: string, day: int}> $log
     */
    public function __construct(
        public string $ruleset,
        public string $difficulty,
        public int $day,
        public string $place,
        public int $cash,
        public int $bank,
        public int $debt,
        public int $capacity,
        public int $health,
        public array $prices,
        public string $status = 'open',
        public ?array $pending = null,
        public int $guns = 0,
        public array $hold = [],
        public array $paid = [],
        public array $log = [],
    ) {
    }

    public function toArray(): array
    {
        return get_object_vars($this);
    }

    public static function fromArray(array $data): self
    {
        return new self(...$data);
    }
}
