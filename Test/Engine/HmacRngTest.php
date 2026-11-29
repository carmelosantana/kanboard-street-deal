<?php

declare(strict_types=1);

use Kanboard\Plugin\StreetDeal\Engine\HmacRng;
use Kanboard\Plugin\StreetDeal\Test\Support\ScriptedRng;
use PHPUnit\Framework\TestCase;

final class HmacRngTest extends TestCase
{
    public function testSecretAndCounterReproduceTheSequence(): void
    {
        $secret = str_repeat('a', 32);
        $rng = new HmacRng($secret, 1);
        $first = $rng->float();
        $next = $rng->float();

        // C2. Mutations: ignore the initial counter, omit it from the HMAC, or change the key.
        $this->assertSame(1375829901 / 4294967296, $first);
        $this->assertNotSame($first, $next);
        $this->assertNotSame($first, (new HmacRng(str_repeat('b', 32), 1))->float());

        $copy = new HmacRng($secret, 1);
        $this->assertSame([$first, $next], [$copy->float(), $copy->float()]);

        $restored = new HmacRng($rng->secret(), $rng->counter());
        $this->assertSame($rng->int(-5, 5), $restored->int(-5, 5));
        $this->assertSame($rng->float(), $restored->float());
    }

    public function testFloatsStayInTheUnitIntervalAndAdvanceTheCounter(): void
    {
        $rng = new HmacRng(str_repeat('a', 32));

        // C2. Mutations: read a signed word, divide by a signed maximum, or skip the increment.
        for ($i = 0; $i < 256; $i++) {
            $before = $rng->counter();
            $draw = $rng->float();
            $this->assertGreaterThanOrEqual(0.0, $draw);
            $this->assertLessThan(1.0, $draw);
            $this->assertGreaterThan($before, $rng->counter());
        }
    }

    public function testIntegersStayInBoundsAndReachBothEnds(): void
    {
        $rng = new HmacRng(str_repeat('a', 32));
        $min = PHP_INT_MAX;
        $max = PHP_INT_MIN;

        // C2. Mutation: omit the lower offset or make the upper bound exclusive.
        for ($i = 0; $i < 20000; $i++) {
            $draw = $rng->int(-5, 21);
            $min = min($min, $draw);
            $max = max($max, $draw);
        }

        $this->assertSame(-5, $min);
        $this->assertSame(21, $max);
    }

    public function testSixSidedDrawsPassTheChiSquareCheck(): void
    {
        $rng = new HmacRng(str_repeat('b', 32));
        $counts = array_fill(1, 6, 0);

        // C2. Mutation: skew one face by assigning it part of another face's interval.
        for ($i = 0; $i < 20000; $i++) {
            $counts[$rng->int(1, 6)]++;
        }

        $expected = 20000 / 6;
        $chiSquare = 0.0;
        foreach ($counts as $count) {
            $chiSquare += ($count - $expected) ** 2 / $expected;
        }

        $this->assertLessThan(15.0863, $chiSquare); // 99th percentile, five degrees of freedom.
    }

    public function testIntegerDrawDiscardsWordsOutsideTheUnbiasedRange(): void
    {
        $rng = new HmacRng(str_repeat('a', 32), 3);

        // C2. Mutations: use floor(float() * width) or reduce every word modulo width.
        // For width 2^31 + 1, counters 3 through 7 give words outside the acceptance range.
        $this->assertSame(1813508169, $rng->int(-10, 2147483638));
        $this->assertSame(9, $rng->counter());

        $this->assertSame(7, $rng->int(7, 7));
        $this->assertGreaterThan(9, $rng->counter());
    }

    public function testAnIntegerRangeCanUseEveryWord(): void
    {
        // C2. Mutation: reject a range containing exactly 2^32 values.
        $rng = new HmacRng(str_repeat('a', 32));
        $this->assertSame(-1644443018, $rng->int(-2147483648, 2147483647));
    }

    public function testSecretMustBeExactly32Bytes(): void
    {
        // C2. Mutations: accept a shorter secret or truncate a longer one.
        foreach ([31, 33] as $length) {
            try {
                new HmacRng(str_repeat('a', $length));
                $this->fail("Accepted a $length-byte secret");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testFreshInstancesGenerateDifferentSecrets(): void
    {
        // C2. Mutation: reuse a fixed secret for fresh runs.
        $first = HmacRng::fresh();
        $second = HmacRng::fresh();
        $this->assertSame(32, strlen($first->secret()));
        $this->assertSame(32, strlen($second->secret()));
        $this->assertNotSame($first->secret(), $second->secret());
    }

    public function testScriptedDrawsReplayInOrderAndFailWhenExhausted(): void
    {
        // C2. Mutations: reorder scripted draws or return a default after exhaustion.
        $rng = new ScriptedRng([0.25, 3, 0.75]);
        $this->assertSame(0.25, $rng->float());
        $this->assertSame(3, $rng->int(1, 4));
        $this->assertSame(0.75, $rng->float());

        $this->expectException(UnderflowException::class);
        $rng->int(1, 4);
    }
}
