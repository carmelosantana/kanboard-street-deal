<?php

declare(strict_types=1);

use Kanboard\Plugin\StreetDeal\Engine\Difficulty;
use Kanboard\Plugin\StreetDeal\Engine\Engine;
use Kanboard\Plugin\StreetDeal\Engine\HmacRng;
use Kanboard\Plugin\StreetDeal\Engine\IntentRejected;
use Kanboard\Plugin\StreetDeal\Engine\Pack;
use Kanboard\Plugin\StreetDeal\Engine\State;
use Kanboard\Plugin\StreetDeal\Test\Support\ScriptedRng;
use PHPUnit\Framework\TestCase;

final class LegalTest extends TestCase
{
    private Pack $pack;

    protected function setUp(): void
    {
        $this->pack = Pack::load('city');
    }

    /** @dataProvider rejectedIntents */
    public function testIllegalIntentLeavesStateAndRngUnchanged(array $overrides, array $intent): void
    {
        // C6, C7. Mutations: bypass legal() (same-place travel or trade during a prompt),
        // compare identifiers loosely, or discard unknown keys before matching.
        $this->assertRejected($this->state($overrides), $intent);
    }

    public static function rejectedIntents(): array
    {
        return [
            'current place' => [[], ['t' => 'go', 'p' => 'les']],
            'unknown place' => [[], ['t' => 'go', 'p' => 'unknown']],
            'unknown action' => [[], ['t' => 'teleport']],
            'missing action' => [[], ['p' => 'bronx']],
            'non-string action' => [[], ['t' => ['go'], 'p' => 'bronx']],
            'non-string place' => [[], ['t' => 'go', 'p' => true]],
            'non-string good' => [[], ['t' => 'buy', 'g' => true, 'n' => 1]],
            'non-integer amount' => [[], ['t' => 'buy', 'g' => 'weed', 'n' => '1']],
            'missing amount' => [[], ['t' => 'buy', 'g' => 'weed']],
            'extra field on buy' => [[], ['t' => 'buy', 'g' => 'weed', 'n' => 1, 'v' => null]],
            'extra amount on travel' => [[], ['t' => 'go', 'p' => 'bronx', 'n' => 1]],
            'unpriced good held' => [
                ['hold' => ['ludes' => 2], 'paid' => ['ludes' => 15]],
                ['t' => 'sell', 'g' => 'ludes', 'n' => 1],
            ],
            'home service away' => [['place' => 'bronx'], ['t' => 'deposit', 'n' => 1]],
            'buy during an offer' => [
                ['pending' => ['type' => 'coat', 'cost' => 400, 'capacity' => 20]],
                ['t' => 'buy', 'g' => 'weed', 'n' => 1],
            ],
            'travel during an offer' => [
                ['pending' => ['type' => 'coat', 'cost' => 400, 'capacity' => 20]],
                ['t' => 'go', 'p' => 'bronx'],
            ],
            'wrong answer for patrol' => [
                ['pending' => ['type' => 'patrol', 'fee' => 200, 'cops' => 1]],
                ['t' => 'answer', 'v' => 'yes'],
            ],
            'non-string answer' => [
                ['pending' => ['type' => 'patrol', 'fee' => 200, 'cops' => 1]],
                ['t' => 'answer', 'v' => true],
            ],
            'extra field on answer' => [
                ['pending' => ['type' => 'patrol', 'fee' => 200, 'cops' => 1]],
                ['t' => 'answer', 'v' => 'run', 'g' => 'weed'],
            ],
        ];
    }

    public function testTerminalRunsHaveNoLegalIntentsAndRejectEveryAction(): void
    {
        // C7, D12. Mutation: remove the status check from legal().
        $ready = $this->state([
            'cash' => 5000,
            'bank' => 1000,
            'health' => 80,
            'hold' => ['weed' => 1],
            'paid' => ['weed' => 50],
        ]);
        $patrol = clone $ready;
        $patrol->pending = ['type' => 'patrol', 'fee' => 200, 'cops' => 1];

        foreach ([$ready, $patrol] as $state) {
            $intents = Engine::legal($state);
            $this->assertNotEmpty($intents);
            foreach (['finished', 'dead', 'forfeit'] as $status) {
                $closed = clone $state;
                $closed->status = $status;
                $this->assertSame([], Engine::legal($closed), $status);
                foreach ($intents as $intent) {
                    $this->assertRejected($closed, $this->withAmount($intent, 1));
                }
            }
        }
    }

    public function testTravelMatchesByKeyAndRunsArrivalEvents(): void
    {
        // C7, D2, D7. Mutations: compare input key order or skip events during apply() travel.
        $state = $this->state();
        $rng = new ScriptedRng([0.0, 15, 0.0, 30, 0.0, 80, 0.9, 0.9, 0.9, 0.9, 0.9, 0.26, 4]);
        Engine::apply($state, ['p' => 'bronx', 't' => 'go'], $this->pack, $rng);

        $this->assertSame('bronx', $state->place);
        $this->assertSame(2, $state->day);
        $this->assertSame(['type' => 'coat', 'capacity' => 20, 'cost' => 400], $state->pending);
    }

    public function testEveryAdvertisedIntentAppliesDuring200ScriptedRandomWalks(): void
    {
        // C7. Mutations: advertise an unaffordable action or omit travel from the apply() dispatcher.
        for ($walk = 0; $walk < 200; $walk++) {
            $difficulty = Difficulty::get($walk % 2 === 0 ? 'classic' : 'fair');
            $rng = new HmacRng(hash('sha256', "engine:$walk", true));
            $state = Engine::newRun($this->pack, $difficulty, $rng);
            $choices = new HmacRng(hash('sha256', "walk:$walk", true));
            $draws = [];
            for ($step = 0; $step < 150; $step++) {
                $draws[] = $choices->int(0, 65535);
                $draws[] = $choices->int(1, 100);
            }
            $script = new ScriptedRng($draws);

            for ($step = 0; $step < 150 && $state->status === 'open'; $step++) {
                $intents = Engine::legal($state);
                $this->assertNotEmpty($intents, "Walk $walk, step $step");
                $chosen = $script->int(0, 65535) % count($intents);
                $amount = $script->int(1, 100);

                foreach ($intents as $index => $intent) {
                    $nextState = clone $state;
                    $nextRng = clone $rng;
                    Engine::apply($nextState, $this->withAmount($intent, $amount), $this->pack, $nextRng);
                    if ($index === $chosen) {
                        $chosenState = $nextState;
                        $chosenRng = $nextRng;
                    }
                }
                $state = $chosenState;
                $rng = $chosenRng;
            }
        }
    }

    private function withAmount(array $intent, int $amount): array
    {
        if (in_array($intent['t'], ['buy', 'sell', 'deposit', 'withdraw', 'repay', 'borrow'], true)) {
            $intent['n'] = $amount;
        }

        return $intent;
    }

    private function assertRejected(State $state, array $intent): void
    {
        $before = $state->toArray();
        $rng = new HmacRng(str_repeat('a', 32), 7);
        $counter = $rng->counter();

        try {
            Engine::apply($state, $intent, $this->pack, $rng);
            $this->fail('Expected bad_request for ' . json_encode($intent));
        } catch (IntentRejected $error) {
            $this->assertSame('bad_request', $error->getMessage());
            $this->assertSame($before, $state->toArray());
            $this->assertSame($counter, $rng->counter());
        }
    }

    private function state(array $overrides = []): State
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
