<?php

declare(strict_types=1);

namespace Kanboard\Plugin\StreetDeal\Engine;

interface Rng
{
    /** Draw from [0, 1). */
    public function float(): float;

    /** Draw from the inclusive range, which can contain up to 2^32 integers. */
    public function int(int $lo, int $hi): int;
}
