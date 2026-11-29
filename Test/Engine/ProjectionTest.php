<?php

declare(strict_types=1);

use Kanboard\Plugin\StreetDeal\Engine\Engine;
use Kanboard\Plugin\StreetDeal\Engine\IntentRejected;
use Kanboard\Plugin\StreetDeal\Engine\Pack;
use Kanboard\Plugin\StreetDeal\Engine\Projection;
use Kanboard\Plugin\StreetDeal\Engine\State;
use PHPUnit\Framework\TestCase;

final class ProjectionTest extends TestCase
{
    private Pack $pack;

    protected function setUp(): void
    {
        $this->pack = Pack::load('city');
    }

    public function testProjectsOnlyRenderableStateAndTheLastFiftyLogEntries(): void
    {
        // C1, D12. Mutations: return State::toArray(), include unsold goods in net worth, or keep the oldest logs.
        $log = [];
        for ($index = 1; $index <= 55; $index++) {
            $log[] = ['kind' => 'market', 'text' => "Entry $index", 'day' => 8];
        }
        $state = $this->state();
        $state->status = 'finished';
        $state->log = $log;
        $state->prices['counter'] = 32;

        $projection = Projection::forClient($state, $this->pack, 17);
        $expected = [
            'day' => 8,
            'place' => $this->pack->home,
            'cash' => 1000,
            'bank' => 500,
            'debt' => 200,
            'health' => 90,
            'capacity' => 10,
            'used' => 3,
            'guns' => 1,
            'hold' => ['weed' => 2, 'speed' => 1],
            'paid' => ['weed' => 40, 'speed' => 80],
            'prices' => ['weed' => 55, 'speed' => 200],
            'pending' => null,
            'status' => 'finished',
            'netWorth' => 1300,
            'log' => array_slice($log, 5),
            'legal' => [],
            'version' => 17,
        ];
        $this->assertCount(count($expected), $projection);
        foreach ($expected as $field => $value) {
            $this->assertArrayHasKey($field, $projection);
            $this->assertSame($value, $projection[$field], $field);
        }
    }

    public function testAddsIntegerMaximaOnlyToLegalAmountIntents(): void
    {
        // C7. Mutations: ignore free space or affordability, omit the amount bound, or add max to travel.
        $state = $this->state();
        $maxima = [
            'buy:weed' => 7,
            'buy:speed' => 5,
            'sell:weed' => 2,
            'sell:speed' => 1,
            'deposit' => 1000,
            'withdraw' => 500,
            'repay' => 200,
            'borrow' => 6400,
        ];
        $expected = [];
        foreach (Engine::legal($state, $this->pack) as $intent) {
            $key = isset($intent['g']) ? $intent['t'] . ':' . $intent['g'] : $intent['t'];
            if (isset($maxima[$key])) {
                $intent['max'] = $maxima[$key];
                unset($maxima[$key]);
            }
            if ($key === 'arm') {
                $intent['cost'] = 700;
            }
            $expected[] = $intent;
        }
        $this->assertSame([], $maxima);
        $this->assertSame($expected, Projection::forClient($state, $this->pack, 1)['legal']);
    }

    public function testProjectsTheActualCostOfEachLegalPistolPurchase(): void
    {
        // D6. Kills omitting the projected price or using a flat price for every pistol.
        $state = $this->state();
        foreach ([400, 700, 1000] as $guns => $cost) {
            $state->guns = $guns;
            $legal = array_column(Projection::forClient($state, $this->pack, 1)['legal'], null, 't');
            $this->assertSame(['t' => 'arm', 'cost' => $cost], $legal['arm']);
            $armed = clone $state;
            Engine::apply($armed, ['t' => 'arm'], $this->pack);
            $this->assertSame($cost, $state->cash - $armed->cash);
        }
    }

    public function testAmountMaximaRespectTheEngineInputLimit(): void
    {
        // C6. Mutation: expose available funds above the amount accepted by Engine::apply().
        $state = $this->state();
        $state->cash = 2_000_000_000;
        $legal = array_column(Projection::forClient($state, $this->pack, 1)['legal'], null, 't');
        $this->assertSame(1_000_000_000, $legal['deposit']['max']);
        $this->assertSame(1_000_000_000, $legal['borrow']['max']);
        Engine::apply($state, ['t' => 'deposit', 'n' => $legal['deposit']['max']], $this->pack);
        $this->assertSame(1_000_000_500, $state->bank);

        $this->expectException(IntentRejected::class);
        Engine::apply($state, ['t' => 'deposit', 'n' => $legal['deposit']['max'] + 1], $this->pack);
    }

    /** @dataProvider amountIntents */
    public function testProjectedMaximumMatchesEngineApplication(array $intent, string $field): void
    {
        // C7. Mutations: drift from the engine limit or apply a different quantity at that limit.
        $state = $this->state();
        $legal = Projection::forClient($state, $this->pack, 1)['legal'];
        $max = null;
        foreach ($legal as $projected) {
            if (array_diff_key($projected, ['max' => true]) === $intent) {
                $max = $projected['max'] ?? null;
                break;
            }
        }
        $this->assertIsInt($max);
        $this->assertSame(Engine::amountMax($state, $intent, $this->pack), $max);

        $atMax = clone $state;
        Engine::apply($atMax, $intent + ['n' => $max], $this->pack);
        $applied = abs($atMax->$field - $state->$field);
        if ($field === 'cash') {
            $applied = intdiv($applied, $state->prices[$intent['g']]);
        }
        $this->assertSame($max, $applied);

        $overMax = clone $state;
        Engine::apply($overMax, $intent + ['n' => $max + 1], $this->pack);
        $this->assertSame($atMax->toArray(), $overMax->toArray());
    }

    public static function amountIntents(): array
    {
        return [
            'buy' => [['t' => 'buy', 'g' => 'weed'], 'cash'],
            'sell' => [['t' => 'sell', 'g' => 'weed'], 'cash'],
            'deposit' => [['t' => 'deposit'], 'bank'],
            'withdraw' => [['t' => 'withdraw'], 'bank'],
            'repay' => [['t' => 'repay'], 'debt'],
            'borrow' => [['t' => 'borrow'], 'debt'],
        ];
    }

    public function testUsedSpaceAndBuyMaximumCountTheSameHoldings(): void
    {
        // C1, C7. Mutation: compute cargo usage from the public hold after filtering its keys.
        $state = $this->state();
        $state->hold['counter'] = 4;

        $projection = Projection::forClient($state, $this->pack, 1);
        $this->assertSame(['weed' => 2, 'speed' => 1], $projection['hold']);
        $this->assertSame(7, $projection['used']);
        $this->assertContains(['t' => 'buy', 'g' => 'weed', 'max' => 3], $projection['legal']);
    }

    /** @dataProvider pendingEvents */
    public function testPendingEventsExposeOnlyPublicDetails(array $pending, array $visible, array $answers): void
    {
        // C1. Mutations: pass pending or log entries through wholesale.
        $secret = hash('sha256', 'projection fixture', true);
        $state = $this->state();
        $state->pending = $pending + ['secret' => bin2hex($secret), 'counter' => 32];
        $state->log = [[
            'kind' => $pending['type'],
            'text' => 'Something happened.',
            'day' => 8,
            'debug' => ['rng' => base64_encode($secret), 'seed' => 42],
        ]];

        $projection = Projection::forClient($state, $this->pack, 2);
        $this->assertSame($visible, $projection['pending']);
        $this->assertSame(
            array_map(static fn (string $v): array => ['t' => 'answer', 'v' => $v], $answers),
            $projection['legal'],
        );
        $this->assertSame([['kind' => $pending['type'], 'text' => 'Something happened.', 'day' => 8]], $projection['log']);

        $fields = new RecursiveIteratorIterator(
            new RecursiveArrayIterator($projection),
            RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($fields as $key => $value) {
            $this->assertNotContains($key, ['secret', 'counter', 'rng', 'seed']);
        }
        $json = json_encode($projection, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $this->assertStringNotContainsString(bin2hex($secret), $json);
        $this->assertStringNotContainsString(base64_encode($secret), $json);
    }

    public static function pendingEvents(): array
    {
        return [
            'patrol' => [
                ['type' => 'patrol', 'fee' => 200, 'cops' => 2],
                ['type' => 'patrol', 'fee' => 200],
                ['run', 'fight', 'pay'],
            ],
            'coat' => [
                ['type' => 'coat', 'capacity' => 20, 'cost' => 600],
                ['type' => 'coat', 'capacity' => 20, 'cost' => 600],
                ['no', 'yes'],
            ],
            'pistol' => [
                ['type' => 'pistol', 'cost' => 400],
                ['type' => 'pistol', 'cost' => 400],
                ['no', 'yes'],
            ],
        ];
    }

    private function state(): State
    {
        return new State(
            ruleset: $this->pack->ruleset,
            difficulty: 'classic',
            day: 8,
            place: $this->pack->home,
            cash: 1000,
            bank: 500,
            debt: 200,
            capacity: 10,
            health: 90,
            prices: ['weed' => 55, 'speed' => 200],
            guns: 1,
            hold: ['weed' => 2, 'speed' => 1],
            paid: ['weed' => 40, 'speed' => 80],
        );
    }
}
