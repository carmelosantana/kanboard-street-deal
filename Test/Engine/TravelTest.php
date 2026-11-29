<?php

declare(strict_types=1);

use Kanboard\Plugin\StreetDeal\Engine\Difficulty;
use Kanboard\Plugin\StreetDeal\Engine\Engine;
use Kanboard\Plugin\StreetDeal\Engine\Pack;
use Kanboard\Plugin\StreetDeal\Engine\State;
use Kanboard\Plugin\StreetDeal\Test\Support\ScriptedRng;
use PHPUnit\Framework\TestCase;

final class TravelTest extends TestCase
{
    private Pack $pack;
    private Difficulty $difficulty;

    protected function setUp(): void
    {
        $this->pack = Pack::load('city');
        $this->difficulty = Difficulty::get('classic');
    }

    public function testNewRunStartsAtHomeWithPackValuesAndMarketPrices(): void
    {
        // D2, D5. Mutations: change the starting cash or include a good on a 0.75 roll.
        $state = Engine::newRun($this->pack, $this->difficulty, new ScriptedRng([
            0.74, 15, 0.0, 120, 0.5, 80, 0.75, 0.9, 0.9, 0.9, 0.9,
        ]));

        $this->assertSame('les', $state->place);
        $this->assertSame(1, $state->day);
        $this->assertSame('open', $state->status);
        $this->assertSame(0, $state->bank);
        $this->assertNull($state->pending);
        foreach (['cash', 'debt', 'capacity', 'health'] as $field) {
            $this->assertSame($this->pack->$field, $state->$field, $field);
        }
        $this->assertSame(['ludes' => 15, 'weed' => 120, 'speed' => 80], $state->prices);
    }

    public function testMarketOffersAtLeastThreeGoodsWhenEveryVisibilityRollMisses(): void
    {
        // D2. Mutation: remove the fallback when fewer than three goods are visible.
        $state = Engine::newRun($this->pack, $this->difficulty, new ScriptedRng([
            0.9, 0.9, 0.9, 0.9, 0.9, 0.9, 0.9, 0.9, 15, 120, 80,
        ]));

        $goods = array_column($this->pack->goods, null, 'id');
        $this->assertGreaterThanOrEqual(3, count($state->prices));
        foreach ($state->prices as $id => $price) {
            $this->assertArrayHasKey($id, $goods);
            $this->assertIsInt($price);
            $this->assertGreaterThanOrEqual($goods[$id]['min'], $price);
            $this->assertLessThanOrEqual($goods[$id]['max'], $price);
        }
    }

    public function testTravelAdvancesTheClockRoundsInterestAndReplacesPrices(): void
    {
        $state = $this->newRun();
        $state->debt = 4010;
        $state->bank = 101;

        // D2, D5. Mutations: use bankRate for debt, truncate interest, or retain old prices.
        $this->assertTrue(Engine::go($state, 'bronx', $this->pack, new ScriptedRng([
            0.9, 0.9, 0.9, 0.0, 200, 0.0, 600, 0.0, 900, 0.9, 0.9,
        ])));
        $this->assertSame(2, $state->day);
        $this->assertSame('bronx', $state->place);
        $this->assertSame(4251, $state->debt);
        $this->assertSame(103, $state->bank);
        $this->assertSame(['shrooms' => 200, 'acid' => 600, 'pcp' => 900], $state->prices);

        // C8. Mutation: omit the bank balance from serialized state.
        $data = $state->toArray();
        $this->assertSame(103, $data['bank']);
        $decoded = json_decode(json_encode($data, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($data, State::fromArray($decoded)->toArray());
    }

    public function testTravelToCurrentOrUnknownPlaceLeavesStateUnchanged(): void
    {
        $state = $this->newRun();
        $before = $state->toArray();

        // C7. Mutation: drop either destination check. An unexpected draw also exhausts the RNG.
        foreach (['les', 'unknown'] as $destination) {
            $this->assertFalse(Engine::go($state, $destination, $this->pack, new ScriptedRng([])));
            $this->assertSame($before, $state->toArray());
        }
    }

    public function testTravelFinishesOnTheLastDay(): void
    {
        $state = $this->newRun();
        $state->day = 28;

        // D12. Mutation: change the end-of-run day check from >= to >.
        Engine::go($state, 'bronx', $this->pack, $this->marketRng());
        $this->assertSame(29, $state->day);
        $this->assertSame('open', $state->status);

        Engine::go($state, 'les', $this->pack, $this->marketRng());
        $this->assertSame(30, $state->day);
        $this->assertNull($state->pending);
        $this->assertSame('finished', $state->status);
    }

    private function newRun(): State
    {
        return Engine::newRun($this->pack, $this->difficulty, $this->marketRng());
    }

    private function marketRng(): ScriptedRng
    {
        return new ScriptedRng([0.0, 15, 0.0, 30, 0.0, 80, 0.9, 0.9, 0.9, 0.9, 0.9]);
    }
}
