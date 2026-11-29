<?php

declare(strict_types=1);

namespace Kanboard\Plugin\StreetDeal\Engine;

use InvalidArgumentException;
use OverflowException;

final class HmacRng implements Rng
{
    private const WORD_COUNT = 4294967296;

    public function __construct(
        private readonly string $secret,
        private int $counter = 0,
    ) {
        if (strlen($secret) !== 32) {
            throw new InvalidArgumentException('The RNG secret must be exactly 32 bytes.');
        }
        if ($counter < 0) {
            throw new InvalidArgumentException('The RNG counter must be nonnegative.');
        }
    }

    public static function fresh(): self
    {
        return new self(random_bytes(32));
    }

    /** For server-side persistence only. */
    public function secret(): string
    {
        return $this->secret;
    }

    /** For server-side persistence only. */
    public function counter(): int
    {
        return $this->counter;
    }

    public function float(): float
    {
        return $this->word() / self::WORD_COUNT;
    }

    public function int(int $lo, int $hi): int
    {
        $span = $hi - $lo;
        if ($span < 0 || $span >= self::WORD_COUNT) {
            throw new InvalidArgumentException('The RNG range must contain between 1 and 2^32 integers.');
        }

        $width = $span + 1;
        $limit = self::WORD_COUNT - (self::WORD_COUNT % $width);
        do {
            $word = $this->word();
        } while ($word >= $limit);

        return $lo + ($word % $width);
    }

    private function word(): int
    {
        if ($this->counter === PHP_INT_MAX) {
            throw new OverflowException('The RNG counter is exhausted.');
        }

        // One big-endian word per counter so the persisted counter fully identifies the next draw.
        $block = hash_hmac('sha256', pack('J', $this->counter++), $this->secret, true);
        return unpack('N', $block)[1];
    }
}
