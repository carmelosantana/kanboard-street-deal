<?php

declare(strict_types=1);

namespace Kanboard\Plugin\StreetDeal\Test\Support;

use Kanboard\Plugin\StreetDeal\Engine\Difficulty;
use Kanboard\Plugin\StreetDeal\Engine\Engine;
use Kanboard\Plugin\StreetDeal\Engine\HmacRng;
use Kanboard\Plugin\StreetDeal\Engine\Pack;
use Kanboard\Plugin\StreetDeal\Engine\State;

final class Bots
{
    private const BUY_FRACTIONS = [
        'midpoint' => 0.30,
        'homebody' => 0.35,
        'coward' => 0.30,
        'brawler' => 0.40,
    ];
    private const TRADING_FLOAT = 3000;

    /** @return array<string, array{runs: int, dead: int, inRed: int, p10: int, median: int, p90: int, best: int}> */
    public static function arena(Pack $pack, Difficulty $difficulty, int $runs): array
    {
        $results = [];
        foreach (self::BUY_FRACTIONS as $bot => $fraction) {
            $scores = [];
            $dead = 0;
            $inRed = 0;
            for ($seed = 1; $seed <= $runs; $seed++) {
                $state = self::play($pack, $difficulty, $bot, $fraction, $seed);
                $score = $state->cash + $state->bank - $state->debt;
                $scores[] = $score;
                $dead += (int) ($state->status === 'dead');
                $inRed += (int) ($score < 0);
            }
            sort($scores, SORT_NUMERIC);
            $last = $runs - 1;
            $results[$bot] = [
                'runs' => $runs,
                'dead' => $dead,
                'inRed' => $inRed,
                'p10' => $scores[(int) floor($last * 0.1)],
                'median' => $scores[intdiv($last, 2)],
                'p90' => $scores[(int) floor($last * 0.9)],
                'best' => $scores[$last],
            ];
        }

        return $results;
    }

    private static function play(Pack $pack, Difficulty $difficulty, string $bot, float $fraction, int $seed): State
    {
        $rng = new HmacRng(hash('sha256', "streetdeal-arena-v1:$seed", true));
        $state = Engine::newRun($pack, $difficulty, $rng);
        $goods = array_column($pack->goods, null, 'id');
        $risks = array_column($pack->places, 'risk', 'id');

        // The prototype's route RNG is independent of the engine's HMAC draws.
        $routeSeed = $seed * 9301 + 49297;
        while ($state->status === 'open') {
            if ($state->pending !== null) {
                Engine::apply($state, self::answer($state, $pack, $bot), $pack, $rng);
                continue;
            }

            // The trip to day 30 ends trading. Liquidate everything this market takes.
            $lastStop = $state->day === $pack->days - 1;
            if ($lastStop) {
                foreach ($state->prices as $id => $price) {
                    self::act($state, $pack, ['t' => 'sell', 'g' => $id], $state->hold[$id] ?? 0);
                }
            }

            if ($state->place === $pack->home) {
                $reserve = $state->day >= $pack->days - 2 ? 0 : self::TRADING_FLOAT;
                self::act($state, $pack, ['t' => 'repay'], max(0, $state->cash - $reserve));
                if ($state->health < 60) {
                    self::act($state, $pack, ['t' => 'heal']);
                }
                if ($bot === 'brawler') {
                    for ($attempt = 0; $attempt < 3; $attempt++) {
                        self::act($state, $pack, ['t' => 'arm']);
                    }
                }
            }

            if (!$lastStop) {
                self::trade($state, $pack, $bot, $goods, $fraction);
            }

            $destinations = array_column(Engine::legal($state, $pack), 'p');
            $place = self::destination($state, $pack, $bot, $destinations, $risks, $routeSeed);
            Engine::apply($state, ['t' => 'go', 'p' => $place], $pack, $rng);
        }

        return $state;
    }

    private static function trade(State $state, Pack $pack, string $bot, array $goods, float $fraction): void
    {
        $bargains = [];
        foreach ($state->prices as $id => $price) {
            $good = $goods[$id];
            $min = $good['min'];
            $max = $good['max'];
            $sellAbove = $bot === 'midpoint' ? ($min + $max) / 2 : ($state->paid[$id] ?? 0);
            if ($price > $sellAbove) {
                self::act($state, $pack, ['t' => 'sell', 'g' => $id], $state->hold[$id] ?? 0);
            }
            if (($price - $min) / ($max - $min) < $fraction) {
                $bargains[] = $id;
            }
        }

        if ($bot === 'midpoint' || $bot === 'brawler') {
            usort($bargains, static fn (string $a, string $b): int => $goods[$b]['max'] <=> $goods[$a]['max']);
        }
        foreach ($bargains as $id) {
            self::act($state, $pack, ['t' => 'buy', 'g' => $id], intdiv($state->cash, $state->prices[$id]));
        }
    }

    private static function act(State $state, Pack $pack, array $intent, ?int $amount = null): void
    {
        if ($amount === 0 || !in_array($intent, Engine::legal($state, $pack), true)) {
            return;
        }
        if ($amount !== null) {
            $intent['n'] = $amount;
        }
        Engine::apply($state, $intent, $pack);
    }

    private static function answer(State $state, Pack $pack, string $bot): array
    {
        $legal = Engine::legal($state, $pack);
        $pending = $state->pending;
        if ($pending['type'] === 'patrol') {
            $answer = match ($bot) {
                'midpoint' => $state->cash > $pending['fee'] * 4 ? 'pay' : 'run',
                'homebody' => 'run',
                'coward' => 'pay',
                'brawler' => 'fight',
            };
            $fallback = 'run';
        } else {
            $buy = match ($bot) {
                'midpoint' => $state->cash > $pending['cost'] * 5,
                'homebody' => $state->cash > $pending['cost'] * 3,
                'coward' => $pending['type'] === 'coat' && $state->cash > $pending['cost'] * 3,
                'brawler' => $pending['type'] === 'pistol' || $state->cash > $pending['cost'] * 3,
            };
            $answer = $buy ? 'yes' : 'no';
            $fallback = 'no';
        }

        $intent = ['t' => 'answer', 'v' => $answer];
        return in_array($intent, $legal, true) ? $intent : ['t' => 'answer', 'v' => $fallback];
    }

    private static function destination(
        State $state,
        Pack $pack,
        string $bot,
        array $destinations,
        array $risks,
        int &$routeSeed,
    ): string {
        if ($bot === 'homebody') {
            return $state->place === $pack->home ? $pack->places[1]['id'] : $pack->home;
        }
        if ($bot === 'brawler') {
            usort($destinations, static fn (string $a, string $b): int => $risks[$b] <=> $risks[$a]);
            return $destinations[0];
        }

        $routeSeed = ($routeSeed * 1103515245 + 12345) & 0xffffffff;
        $roll = $routeSeed / 4294967296;
        if ($bot === 'coward') {
            usort($destinations, static fn (string $a, string $b): int => $risks[$a] <=> $risks[$b]);
            return $destinations[$roll < 0.5 ? 0 : 1];
        }
        return $destinations[(int) floor($roll * count($destinations))];
    }
}
