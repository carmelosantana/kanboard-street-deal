<?php

declare(strict_types=1);

use Kanboard\Plugin\StreetDeal\Engine\Engine;
use Kanboard\Plugin\StreetDeal\Engine\HmacRng;
use Kanboard\Plugin\StreetDeal\Engine\Invariants;
use Kanboard\Plugin\StreetDeal\Engine\Pack;
use Kanboard\Plugin\StreetDeal\Engine\State;
use PHPUnit\Framework\TestCase;

final class InvariantsTest extends TestCase
{
    private Pack $pack;

    protected function setUp(): void
    {
        $this->pack = Pack::load('city');
    }

    /** @dataProvider corruptStates */
    public function testRejectsCorruptState(array $overrides): void
    {
        // C8. Each row kills removal of the check named by its dataset.
        $this->expectException(LogicException::class);
        Invariants::assert($this->state($overrides), $this->pack);
    }

    public static function corruptStates(): array
    {
        return [
            'negative cash' => [['cash' => -1]],
            'negative bank' => [['bank' => -1]],
            'negative debt' => [['debt' => -1]],
            'negative holding' => [['hold' => ['weed' => -1]]],
            'total cargo over capacity' => [['capacity' => 3, 'hold' => ['weed' => 2, 'acid' => 2]]],
            'more than three guns' => [['guns' => 4]],
            'health over max' => [['health' => 101]],
            'day below one' => [['day' => 0]],
            'day above thirty' => [['day' => 31]],
            'unknown place' => [['place' => 'unknown']],
            'unknown price good' => [['prices' => ['unknown' => 50]]],
            'unknown holding good' => [['hold' => ['unknown' => 1]]],
            'unknown paid good' => [['paid' => ['unknown' => 50]]],
            'dead with positive health' => [['status' => 'dead']],
            'invalid status' => [['status' => 'unknown']],
            'float price' => [['prices' => ['weed' => 50.0]]],
            'numeric string holding' => [['hold' => ['weed' => '1']]],
            'boolean paid price' => [['paid' => ['weed' => true]]],
            'numeric string prompt fee' => [['pending' => ['type' => 'patrol', 'fee' => '200', 'cops' => 1]]],
            'float log day' => [['log' => [['kind' => 'patrol', 'text' => 'Patrol', 'day' => 1.0]]]],
        ];
    }

    public function testAcceptsValidBoundaryValuesAndTextFields(): void
    {
        // C8. Mutations: make an inclusive maximum exclusive, or demand integers in text fields.
        $state = $this->state([
            'day' => 30,
            'cash' => 0,
            'bank' => 0,
            'debt' => 0,
            'capacity' => 2,
            'hold' => ['weed' => 2],
            'paid' => ['weed' => 50],
            'guns' => 3,
            'pending' => ['type' => 'patrol', 'fee' => 200, 'cops' => 1],
            'log' => [['kind' => 'patrol', 'text' => 'Patrol', 'day' => 30]],
        ]);
        Invariants::assert($state, $this->pack);

        $state->pending = null;
        foreach (['finished', 'forfeit', 'dead'] as $status) {
            $state->status = $status;
            $state->health = $status === 'dead' ? 0 : $this->pack->health;
            Invariants::assert($state, $this->pack);
        }
        $this->addToAssertionCount(4);
    }

    /** @dataProvider appliedIntents */
    public function testApplyChecksInvariantsAfterMutation(array $overrides, array $intent): void
    {
        // C8. Mutations: skip the assertion on any dispatch path, or check only before mutating.
        $state = $this->state($overrides);
        $this->expectException(LogicException::class);
        Engine::apply($state, $intent, $this->pack, new HmacRng(str_repeat('a', 32)));
    }

    public static function appliedIntents(): array
    {
        return [
            'travel advances past day thirty' => [['day' => 30], ['t' => 'go', 'p' => 'bronx']],
            'answer' => [
                ['bank' => -1, 'pending' => ['type' => 'coat', 'capacity' => 20, 'cost' => 400]],
                ['t' => 'answer', 'v' => 'yes'],
            ],
            'trade' => [['bank' => -1], ['t' => 'buy', 'g' => 'weed', 'n' => 1]],
            'heal' => [['bank' => -1, 'health' => 99], ['t' => 'heal']],
            'arm' => [['bank' => -1], ['t' => 'arm']],
            'funds' => [['debt' => -1], ['t' => 'deposit', 'n' => 1]],
        ];
    }

    private function state(array $overrides): State
    {
        return State::fromArray(array_replace([
            'ruleset' => $this->pack->ruleset,
            'difficulty' => 'classic',
            'day' => 1,
            'place' => $this->pack->home,
            'cash' => $this->pack->cash,
            'bank' => 0,
            'debt' => $this->pack->debt,
            'capacity' => $this->pack->capacity,
            'health' => $this->pack->health,
            'prices' => ['weed' => 50],
        ], $overrides));
    }
}
