<?php

declare(strict_types=1);

use Kanboard\Plugin\StreetDeal\Engine\Engine;
use Kanboard\Plugin\StreetDeal\Engine\IntentRejected;
use Kanboard\Plugin\StreetDeal\Engine\Pack;
use Kanboard\Plugin\StreetDeal\Engine\State;
use PHPUnit\Framework\TestCase;

final class TradeTest extends TestCase
{
    /** @dataProvider trades */
    public function testTrading(array $overrides, array $intent, int $cash, array $hold, array $paid): void
    {
        // C8. Mutations: remove a quantity cap, replace the weighted average, or retain it after liquidation.
        $state = $this->state($overrides);
        Engine::apply($state, $intent, Pack::load('city'));

        $this->assertSame($cash, $state->cash);
        $this->assertSame($hold, $state->hold);
        $this->assertSame($paid, $state->paid);
    }

    public static function trades(): array
    {
        return [
            'cash limits purchase' => [[], ['t' => 'buy', 'g' => 'weed', 'n' => 20], 100, ['weed' => 7], ['weed' => 200]],
            'free space counts other goods' => [
                ['capacity' => 5, 'hold' => ['ludes' => 3], 'paid' => ['ludes' => 25]],
                ['t' => 'buy', 'g' => 'weed', 'n' => 5],
                1100, ['ludes' => 3, 'weed' => 2], ['ludes' => 25, 'weed' => 200],
            ],
            'average uses previous holding and actual purchase' => [
                ['place' => 'bronx', 'cash' => 400, 'hold' => ['weed' => 3], 'paid' => ['weed' => 110]],
                ['t' => 'buy', 'g' => 'weed', 'n' => 4], 0, ['weed' => 5], ['weed' => 146],
            ],
            'partial sale preserves average' => [
                ['hold' => ['weed' => 3], 'paid' => ['weed' => 110]],
                ['t' => 'sell', 'g' => 'weed', 'n' => 1], 1700, ['weed' => 2], ['weed' => 110],
            ],
            'holding limits sale' => [
                ['hold' => ['weed' => 3], 'paid' => ['weed' => 110]],
                ['t' => 'sell', 'g' => 'weed', 'n' => 4], 2100, [], [],
            ],
        ];
    }

    /** @dataProvider homeServices */
    public function testHomeServices(array $overrides, array $intent, array $changes): void
    {
        // D2, D6. Mutations: remove a balance cap, omit bank from net worth, or charge a flat clinic or pistol price.
        $state = $this->state($overrides);
        $expected = array_replace($state->toArray(), $changes);
        Engine::apply($state, $intent, Pack::load('city'));
        $this->assertSame($expected, $state->toArray());

        // C7. Mutation: remove the home check.
        $this->assertRejected($this->state(array_replace($overrides, ['place' => 'bronx'])), $intent);
    }

    public static function homeServices(): array
    {
        return [
            'deposit caps at cash' => [[], ['t' => 'deposit', 'n' => 2000], ['cash' => 0, 'bank' => 1500]],
            'withdraw caps at bank' => [['bank' => 80], ['t' => 'withdraw', 'n' => 100], ['cash' => 1580, 'bank' => 0]],
            'repayment caps at debt' => [['debt' => 80], ['t' => 'repay', 'n' => 100], ['cash' => 1420, 'debt' => 0]],
            'repayment caps at cash' => [['cash' => 80], ['t' => 'repay', 'n' => 100], ['cash' => 0, 'debt' => 3920]],
            'borrowing caps at room' => [
                ['bank' => 1000, 'debt' => 2000], ['t' => 'borrow', 'n' => 5000], ['cash' => 4500, 'debt' => 5000],
            ],
            'clinic charges for missing health' => [['health' => 97], ['t' => 'heal'], ['health' => 100, 'cash' => 1380]],
            'first pistol costs 400' => [[], ['t' => 'arm'], ['guns' => 1, 'cash' => 1100]],
            'second pistol costs 700' => [['guns' => 1], ['t' => 'arm'], ['guns' => 2, 'cash' => 800]],
            'third pistol costs 1000' => [['guns' => 2], ['t' => 'arm'], ['guns' => 3, 'cash' => 500]],
        ];
    }

    /** @dataProvider rejectedIntents */
    public function testRejectedIntentLeavesStateByteIdentical(array $overrides, array $intent): void
    {
        // C6, C7, C15. Mutation: remove the positive integer guard. F02 then mints $100.
        $this->assertRejected($this->state($overrides), $intent);
    }

    public static function rejectedIntents(): array
    {
        return [
            'negative buy' => [[], ['t' => 'buy', 'g' => 'weed', 'n' => -100]],
            'zero buy' => [[], ['t' => 'buy', 'g' => 'weed', 'n' => 0]],
            'fractional buy' => [[], ['t' => 'buy', 'g' => 'weed', 'n' => 1.5]],
            'numeric-string buy' => [[], ['t' => 'buy', 'g' => 'weed', 'n' => '10']],
            'huge buy' => [[], ['t' => 'buy', 'g' => 'weed', 'n' => 10 ** 13]],
            'one over amount cap' => [[], ['t' => 'buy', 'g' => 'weed', 'n' => 1_000_000_001]],
            'null buy' => [[], ['t' => 'buy', 'g' => 'weed', 'n' => null]],
            'missing amount' => [[], ['t' => 'buy', 'g' => 'weed']],
            'F02 negative deposit' => [[], ['t' => 'deposit', 'n' => -100]],
            'F02 negative repayment' => [[], ['t' => 'repay', 'n' => -100]],
            'no borrowing room' => [[], ['t' => 'borrow', 'n' => 200]],
            'clinic bill exceeds cash' => [['health' => 98, 'cash' => 79], ['t' => 'heal']],
            'pistol limit' => [['guns' => 3], ['t' => 'arm']],
            'pistol costs more than cash' => [['cash' => 399], ['t' => 'arm']],
        ];
    }

    private function assertRejected(State $state, array $intent): void
    {
        $before = serialize($state->toArray());
        try {
            Engine::apply($state, $intent, Pack::load('city'));
            $this->fail('Expected the engine to reject the intent');
        } catch (IntentRejected $error) {
            $this->assertSame('bad_request', $error->getMessage());
            $this->assertSame($before, serialize($state->toArray()));
        }
    }

    private function state(array $overrides): State
    {
        return State::fromArray(array_replace([
            'ruleset' => 'city-1',
            'difficulty' => 'classic',
            'day' => 1,
            'place' => 'les',
            'cash' => 1500,
            'bank' => 0,
            'debt' => 4000,
            'capacity' => 60,
            'health' => 100,
            'prices' => ['weed' => 200],
        ], $overrides));
    }
}
