<?php

declare(strict_types=1);

use Kanboard\Plugin\StreetDeal\Engine\Difficulty;
use Kanboard\Plugin\StreetDeal\Engine\Engine;
use Kanboard\Plugin\StreetDeal\Engine\Events;
use Kanboard\Plugin\StreetDeal\Engine\Pack;
use Kanboard\Plugin\StreetDeal\Engine\State;
use Kanboard\Plugin\StreetDeal\Test\Support\ScriptedRng;
use PHPUnit\Framework\TestCase;

final class EventsTest extends TestCase
{
    private Pack $pack;
    private State $state;

    protected function setUp(): void
    {
        $this->pack = Pack::load('city');
        $this->state = new State(
            ruleset: 'city-1',
            difficulty: 'classic',
            day: 2,
            place: 'bronx',
            cash: 1503,
            bank: 500,
            debt: 4000,
            capacity: 60,
            health: 100,
            prices: ['weed' => 75, 'ludes' => 40, 'speed' => 160],
        );
    }

    public function testCrashUsesTheSelectedMarketGoodsMinimum(): void
    {
        // D7. Mutations: use the current price or select from all pack goods.
        $this->arrive([0.079, 0, 0.5]);

        $this->assertSame(['weed' => 11, 'ludes' => 40, 'speed' => 160], $this->state->prices);
        $this->assertEvent('crash', sprintf($this->pack->text['crash'], 'Weed'));
    }

    public function testSpikeStartsAtTheCrashBoundaryAndUsesTheGoodsMaximum(): void
    {
        // D7. Mutations: make the crash upper bound inclusive or use the good's minimum.
        $this->arrive([0.08, 2, 0.5]);

        $this->assertSame(['weed' => 75, 'ludes' => 40, 'speed' => 780], $this->state->prices);
        $this->assertEvent('spike', sprintf($this->pack->text['spike'], 'Speed'));
    }

    public function testMuggingTakesCashWithoutGrantingCargoInTheFormerFindBand(): void
    {
        // D7. Mutations: restore find or apply the loss to bank as well as cash.
        $this->arrive([0.18, 0.5]);

        $this->assertSame(1240, $this->state->cash);
        $this->assertSame(500, $this->state->bank);
        $this->assertSame([], $this->state->hold);
        $this->assertSame([], $this->state->paid);
        $this->assertEvent('mug', $this->pack->text['mug'] . ' −$263');
    }

    public function testMuggingAtTheCashThresholdDoesNothing(): void
    {
        // D7. Mutations: use >= 100 or fall through from a skipped mugging to the coat offer.
        $this->state->cash = 100;
        $before = $this->state->toArray();
        $this->arrive([0.23]);

        $this->assertSame($before, $this->state->toArray());
    }

    public function testClassicCoatBandStartsAfterTheDoubledMuggingBand(): void
    {
        // D5, D7. Mutations: use the prototype's overlapping boundaries or the Fair width.
        $this->arrive([0.24, 9]);

        $this->assertSame(['type' => 'coat', 'capacity' => 20, 'cost' => 900], $this->state->pending);
        $this->assertSame(60, $this->state->capacity);
        $this->assertSame(1503, $this->state->cash);
        $this->assertEvent('coat', sprintf($this->pack->text['hold'], 20, '$900'));
    }

    public function testFairCoatStartsAtTwentyPercent(): void
    {
        // D5, D7. Mutation: use the Classic mugging width for Fair.
        $this->state->difficulty = 'fair';
        $this->arrive([0.20, 4]);

        $this->assertSame(['type' => 'coat', 'capacity' => 20, 'cost' => 400], $this->state->pending);
    }

    public function testPistolStartsAtTheCoatBoundary(): void
    {
        // D7. Mutations: overlap the pistol and coat bands or grant a gun on arrival.
        $this->arrive([0.32, 6]);

        $this->assertSame(['type' => 'pistol', 'cost' => 600], $this->state->pending);
        $this->assertSame(0, $this->state->guns);
        $this->assertSame(1503, $this->state->cash);
        $this->assertEvent('pistol', sprintf($this->pack->text['gun'], '$600'));
    }

    public function testPatrolUsesCargoAndDifficultyBeforeTheArrivalBands(): void
    {
        // D5, D7. Mutations: omit cargo or difficulty from the odds, or check other events first.
        $this->state->hold = ['weed' => 30];
        $this->arrive([0.349, 3]);

        $this->assertSame(['type' => 'patrol', 'fee' => 301, 'cops' => 3], $this->state->pending);
        $this->assertSame(['weed' => 30], $this->state->hold);
        $this->assertSame(1503, $this->state->cash);
        $this->assertEvent('patrol', $this->pack->text['patrol']);
    }

    public function testPatrolFeeHasAMinimum(): void
    {
        // D7. Mutation: use only the percentage of cash.
        $this->state->cash = 500;
        $this->state->hold = ['weed' => 1];
        $this->arrive([0.0, 1]);

        $this->assertSame(['type' => 'patrol', 'fee' => 200, 'cops' => 1], $this->state->pending);
    }

    public function testNothingStartsAtThePistolBoundary(): void
    {
        // D7. Mutations: make the pistol upper bound inclusive or draw for patrol with empty cargo.
        $before = $this->state->toArray();
        $this->arrive([0.36]);

        $this->assertSame($before, $this->state->toArray());
    }

    public function testLastDayTravelRollsTheNewMarketAndKeepsAnOfferOpen(): void
    {
        // D7, D12. Mutations: roll events before prices or finish the run before the event.
        $this->state->day = 29;
        $rng = new ScriptedRng([0.0, 15, 0.0, 30, 0.0, 80, 0.9, 0.9, 0.9, 0.9, 0.9, 0.32, 3]);
        $this->assertTrue(Engine::go($this->state, 'les', $this->pack, $rng, Difficulty::get('classic')));

        $this->assertSame(30, $this->state->day);
        $this->assertSame('les', $this->state->place);
        $this->assertSame(['ludes' => 15, 'weed' => 30, 'speed' => 80], $this->state->prices);
        $this->assertSame('open', $this->state->status);
        $this->assertSame(['type' => 'pistol', 'cost' => 300], $this->state->pending);
        $this->assertEvent('pistol', sprintf($this->pack->text['gun'], '$300'));
    }

    /** @param list<float|int> $draws */
    private function arrive(array $draws): void
    {
        Events::arrive($this->state, $this->pack, Difficulty::get($this->state->difficulty), new ScriptedRng($draws));
    }

    private function assertEvent(string $kind, string $text): void
    {
        $this->assertSame([['kind' => $kind, 'text' => $text, 'day' => $this->state->day]], $this->state->log);
    }
}
