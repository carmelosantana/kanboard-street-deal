<?php

declare(strict_types=1);

use Kanboard\Plugin\StreetDeal\Engine\Engine;
use Kanboard\Plugin\StreetDeal\Engine\IntentRejected;
use Kanboard\Plugin\StreetDeal\Engine\Pack;
use Kanboard\Plugin\StreetDeal\Engine\State;
use Kanboard\Plugin\StreetDeal\Test\Support\ScriptedRng;
use PHPUnit\Framework\TestCase;

final class PatrolTest extends TestCase
{
    /** @dataProvider rejectedAnswers */
    public function testRejectedAnswerLeavesPendingAndStateUnchanged(array $overrides, mixed $answer): void
    {
        // C6, C7, C15 (F03). Mutations: fall through to run, clear pending before validation, or skip the cash check.
        $state = $this->state($overrides);
        $before = $state->toArray();

        try {
            $this->answer($state, $answer);
            $this->fail('Expected the engine to reject the answer');
        } catch (IntentRejected $error) {
            $this->assertSame('bad_request', $error->getMessage());
            $this->assertSame($before, $state->toArray());
        }
    }

    public static function rejectedAnswers(): array
    {
        return [
            'unknown patrol answer' => [[], 'hide'],
            'offer answer to patrol' => [[], 'yes'],
            'array answer' => [[], ['run']],
            'boolean answer' => [[], true],
            'unaffordable fee' => [['cash' => 199], 'pay'],
            'no pending event' => [['pending' => null], 'run'],
            'patrol answer to coat offer' => [['pending' => ['type' => 'coat', 'cost' => 400, 'capacity' => 20]], 'run'],
            'patrol answer to pistol offer' => [['pending' => ['type' => 'pistol', 'cost' => 300]], 'fight'],
            'unaffordable coat' => [['pending' => ['type' => 'coat', 'cost' => 400, 'capacity' => 20], 'cash' => 399], 'yes'],
            'unaffordable pistol' => [['pending' => ['type' => 'pistol', 'cost' => 300], 'cash' => 299], 'yes'],
            'pistol limit' => [['pending' => ['type' => 'pistol', 'cost' => 300], 'cash' => 300, 'guns' => 3], 'yes'],
        ];
    }

    public function testPayAcceptsExactlyTheFeeAndClearsThePatrol(): void
    {
        // D7. Mutations: require cash greater than the fee, skip the deduction, or hurt the player.
        $state = $this->state();

        $this->answer($state, 'pay');

        $this->assertSame(0, $state->cash);
        $this->assertSame(100, $state->health);
        $this->assertSame(['weed' => 9, 'ludes' => 4, 'acid' => 1], $state->hold);
        $this->assertNull($state->pending);
    }

    public function testRunEscapesBelowTheCatchBoundary(): void
    {
        // D7. Mutation: hurt the player even on escape.
        $state = $this->state();

        $this->answer($state, 'run', [0.549]);

        $this->assertSame(100, $state->health);
        $this->assertSame(['weed' => 9, 'ludes' => 4, 'acid' => 1], $state->hold);
        $this->assertNull($state->pending);
    }

    /** @dataProvider catches */
    public function testRunCaughtSeizesEachGoodAndPreservesRemainingCostBasis(string $difficulty, array $hold): void
    {
        // D5, D7. Mutations: escape at 0.55, ignore the difficulty multiplier, or leave cost basis for confiscated goods.
        $state = $this->state(['difficulty' => $difficulty]);

        $this->answer($state, 'run', [0.55, 23]);

        $this->assertSame(77, $state->health);
        $this->assertSame($hold, $state->hold);
        $this->assertSame(['weed' => 75, 'ludes' => 40], $state->paid);
        $this->assertNull($state->pending);
    }

    public static function catches(): array
    {
        return [
            'classic takes 75 percent' => ['classic', ['weed' => 2, 'ludes' => 1]],
            'fair takes 50 percent' => ['fair', ['weed' => 4, 'ludes' => 2]],
        ];
    }

    public function testFightBelowTheThresholdPaysForEachCop(): void
    {
        // D6. Mutations: omit the base chance or gun bonus, or pay the bounty only once.
        $state = $this->state(['pending' => ['type' => 'patrol', 'fee' => 200, 'cops' => 3], 'guns' => 2]);

        $this->answer($state, 'fight', [0.599, 15]);

        $this->assertSame(4700, $state->cash);
        $this->assertSame(100, $state->health);
        $this->assertNull($state->pending);
    }

    public function testFightAtTheThresholdLosesAndGunsReduceDamage(): void
    {
        // D6. Mutations: omit the extra-cop penalty, accept a roll at the threshold, or omit gun protection.
        $state = $this->state(['pending' => ['type' => 'patrol', 'fee' => 200, 'cops' => 3], 'guns' => 2]);

        $this->answer($state, 'fight', [0.60, 45]);

        $this->assertSame(65, $state->health);
        $this->assertSame(200, $state->cash);
        $this->assertSame(['weed' => 2, 'ludes' => 1], $state->hold);
        $this->assertNull($state->pending);
    }

    public function testFightCapsWinChanceAndFloorsDamage(): void
    {
        // D6. Mutations: remove the 0.9 win cap or the 10 damage floor.
        $state = $this->state(['guns' => 3]);

        $this->answer($state, 'fight', [0.92, 20]);

        $this->assertSame(90, $state->health);
        $this->assertSame(200, $state->cash);
        $this->assertNull($state->pending);
    }

    public function testLethalPatrolEndsTheRunEvenOnTheLastDay(): void
    {
        // D12. Mutations: use health < 0 for death or let the day limit overwrite dead.
        $state = $this->state(['day' => 30, 'health' => 20]);

        $this->answer($state, 'fight', [0.90, 20]);

        $this->assertSame(0, $state->health);
        $this->assertSame('dead', $state->status);
        $this->assertNull($state->pending);
        $this->assertFalse(Engine::go($state, 'les', Pack::load('city'), new ScriptedRng([])));
    }

    /** @dataProvider offerAnswers */
    public function testOfferAnswersResolveAtExactCostOrDeclineForFree(string $answer, array $pending, array $expected): void
    {
        // D7, D12. Mutations: require more than the cost, buy on no, or leave a resolved last-day offer open.
        $state = $this->state(['pending' => $pending, 'cash' => $pending['cost'], 'day' => 30]);

        $this->answer($state, $answer);

        $this->assertSame($expected, [$state->cash, $state->capacity, $state->guns]);
        $this->assertNull($state->pending);
        $this->assertSame('finished', $state->status);
    }

    public static function offerAnswers(): array
    {
        $coat = ['type' => 'coat', 'capacity' => 20, 'cost' => 400];
        $pistol = ['type' => 'pistol', 'cost' => 300];

        return [
            'buy coat' => ['yes', $coat, [0, 80, 0]],
            'decline coat' => ['no', $coat, [400, 60, 0]],
            'buy pistol' => ['yes', $pistol, [0, 60, 1]],
            'decline pistol' => ['no', $pistol, [300, 60, 0]],
        ];
    }

    private function answer(State $state, mixed $answer, array $draws = []): void
    {
        Engine::apply($state, ['t' => 'answer', 'v' => $answer], Pack::load('city'), new ScriptedRng($draws));
    }

    private function state(array $overrides = []): State
    {
        return State::fromArray(array_replace([
            'ruleset' => 'city-1',
            'difficulty' => 'classic',
            'day' => 2,
            'place' => 'bronx',
            'cash' => 200,
            'bank' => 500,
            'debt' => 4000,
            'capacity' => 60,
            'health' => 100,
            'prices' => ['weed' => 75, 'ludes' => 40, 'speed' => 160],
            'pending' => ['type' => 'patrol', 'fee' => 200, 'cops' => 1],
            'hold' => ['weed' => 9, 'ludes' => 4, 'acid' => 1],
            'paid' => ['weed' => 75, 'ludes' => 40, 'acid' => 1500],
        ], $overrides));
    }
}
