<?php

declare(strict_types=1);

namespace Kanboard\Plugin\StreetDeal\Test\Support;

use Kanboard\Plugin\StreetDeal\Engine\Rng;
use UnderflowException;
use UnexpectedValueException;

final class ScriptedRng implements Rng
{
    private int $cursor = 0;

    /** @param list<float|int> $draws */
    public function __construct(private readonly array $draws)
    {
    }

    public function float(): float
    {
        $draw = $this->next();
        if (!is_float($draw) || !($draw >= 0.0 && $draw < 1.0)) {
            throw new UnexpectedValueException('Expected a scripted float in [0, 1).');
        }

        return $draw;
    }

    public function int(int $lo, int $hi): int
    {
        $draw = $this->next();
        if (!is_int($draw) || $draw < $lo || $draw > $hi) {
            throw new UnexpectedValueException("Expected a scripted integer between $lo and $hi.");
        }

        return $draw;
    }

    private function next(): mixed
    {
        if ($this->cursor >= count($this->draws)) {
            throw new UnderflowException('The scripted RNG is exhausted.');
        }

        return $this->draws[$this->cursor++];
    }
}
