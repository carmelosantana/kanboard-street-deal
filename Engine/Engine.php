<?php

declare(strict_types=1);

namespace Kanboard\Plugin\StreetDeal\Engine;

final class Engine
{
    private const MAX_AMOUNT = 1_000_000_000;
    private const INTENT_KEYS = [
        'go' => ['t', 'p'],
        'answer' => ['t', 'v'],
        'buy' => ['t', 'g', 'n'],
        'sell' => ['t', 'g', 'n'],
        'deposit' => ['t', 'n'],
        'withdraw' => ['t', 'n'],
        'repay' => ['t', 'n'],
        'borrow' => ['t', 'n'],
        'heal' => ['t'],
        'arm' => ['t'],
    ];

    public static function newRun(Pack $pack, Difficulty $difficulty, Rng $rng): State
    {
        return new State(
            ruleset: $pack->ruleset,
            difficulty: $difficulty->id,
            day: 1,
            place: $pack->home,
            cash: $pack->cash,
            bank: 0,
            debt: $pack->debt,
            capacity: $pack->capacity,
            health: $pack->health,
            prices: self::rollPrices($pack, $rng),
        );
    }

    public static function go(
        State $state,
        string $destination,
        Pack $pack,
        Rng $rng,
        ?Difficulty $difficulty = null,
    ): bool
    {
        if ($state->status !== 'open'
            || $destination === $state->place
            || !in_array($destination, array_column($pack->places, 'id'), true)
        ) {
            return false;
        }

        $prices = self::rollPrices($pack, $rng);
        $state->day++;
        $state->place = $destination;
        $state->debt = (int) round($state->debt * (1 + $pack->debtRate));
        $state->bank = (int) round($state->bank * (1 + $pack->bankRate));
        $state->prices = $prices;

        if ($difficulty !== null) {
            Events::arrive($state, $pack, $difficulty, $rng);
        }

        if ($state->day >= $pack->days && $state->pending === null) {
            $state->status = 'finished';
        }

        return true;
    }

    /** @return list<array<string, string>> Amount actions require an additional n when submitted. */
    public static function legal(State $state, ?Pack $pack = null): array
    {
        if ($state->status !== 'open') {
            return [];
        }

        if ($state->pending !== null) {
            $pending = $state->pending;
            $answers = match ($pending['type']) {
                'patrol' => $state->cash >= $pending['fee'] ? ['run', 'fight', 'pay'] : ['run', 'fight'],
                'coat', 'pistol' => $state->cash >= $pending['cost']
                    && ($pending['type'] === 'coat' || $state->guns < 3) ? ['no', 'yes'] : ['no'],
                default => [],
            };
            return array_map(static fn (string $v): array => ['t' => 'answer', 'v' => $v], $answers);
        }

        $pack ??= Pack::load('city');
        $intents = [];
        foreach ($pack->places as $place) {
            if ($place['id'] !== $state->place) {
                $intents[] = ['t' => 'go', 'p' => $place['id']];
            }
        }
        foreach ($pack->goods as $good) {
            $id = $good['id'];
            if (!isset($state->prices[$id])) {
                continue;
            }
            if (self::buyRoom($state, $id) > 0) {
                $intents[] = ['t' => 'buy', 'g' => $id];
            }
            if (($state->hold[$id] ?? 0) > 0) {
                $intents[] = ['t' => 'sell', 'g' => $id];
            }
        }
        if ($state->place === $pack->home) {
            foreach (['deposit', 'withdraw', 'repay', 'borrow'] as $action) {
                if (self::fundsAvailable($state, $action, $pack) > 0) {
                    $intents[] = ['t' => $action];
                }
            }
            $healCost = self::healCost($state, $pack);
            if ($healCost > 0 && $state->cash >= $healCost) {
                $intents[] = ['t' => 'heal'];
            }
            if ($state->guns < 3 && $state->cash >= self::gunCost($state)) {
                $intents[] = ['t' => 'arm'];
            }
        }

        return $intents;
    }

    public static function apply(State $state, array $intent, Pack $pack, ?Rng $rng = null): void
    {
        $action = $intent['t'] ?? null;
        $keys = is_string($action) ? (self::INTENT_KEYS[$action] ?? []) : [];
        $fields = array_fill_keys($keys, null);
        if ($keys === [] || count($intent) !== count($keys) || array_diff_key($intent, $fields) !== []) {
            throw new IntentRejected('bad_request');
        }

        // Put keys in schema order so strict comparison checks values and types, regardless of input order.
        $selection = array_replace($fields, $intent);
        unset($selection['n']);
        if (!in_array($selection, self::legal($state, $pack), true)) {
            throw new IntentRejected('bad_request');
        }

        self::applyLegalIntent($state, $action, $intent, $pack, $rng);
        Invariants::assert($state, $pack);
    }

    private static function applyLegalIntent(State $state, string $action, array $intent, Pack $pack, ?Rng $rng): void
    {
        if ($action === 'go' || $action === 'answer') {
            if ($rng === null) {
                throw new IntentRejected('bad_request');
            }
            if ($action === 'go') {
                self::go($state, $intent['p'], $pack, $rng, Difficulty::get($state->difficulty));
            } else {
                self::answer($state, $intent['v'], $pack, $rng);
            }
            return;
        }

        if ($action === 'buy' || $action === 'sell') {
            self::trade($state, $action, $intent);
            return;
        }

        switch ($action) {
            case 'heal':
                $state->cash -= self::healCost($state, $pack);
                $state->health = $pack->health;
                return;
            case 'arm':
                $state->cash -= self::gunCost($state);
                $state->guns++;
                return;
        }

        $amount = self::cappedAmount($intent['n'], self::fundsAvailable($state, $action, $pack));
        switch ($action) {
            case 'deposit':
                $state->cash -= $amount;
                $state->bank += $amount;
                break;
            case 'withdraw':
                $state->cash += $amount;
                $state->bank -= $amount;
                break;
            case 'repay':
                $state->cash -= $amount;
                $state->debt -= $amount;
                break;
            case 'borrow':
                $state->cash += $amount;
                $state->debt += $amount;
                break;
        }
    }

    private static function fundsAvailable(State $state, string $action, Pack $pack): int
    {
        return match ($action) {
            'deposit' => $state->cash,
            'withdraw' => $state->bank,
            'repay' => min($state->cash, $state->debt),
            'borrow' => max(0, ($state->cash + $state->bank - $state->debt) * 2 + $pack->debt) - $state->debt,
        };
    }

    private static function healCost(State $state, Pack $pack): int
    {
        return ($pack->health - $state->health) * $pack->healCost;
    }

    private static function gunCost(State $state): int
    {
        return 400 + 300 * $state->guns;
    }

    private static function answer(State $state, string $answer, Pack $pack, Rng $rng): void
    {
        $pending = $state->pending;

        switch ($pending['type']) {
            case 'patrol':
                self::answerPatrol($state, $pending, $answer, $rng);
                break;
            case 'coat':
            case 'pistol':
                if ($answer === 'no') {
                    break;
                }
                $state->cash -= $pending['cost'];
                if ($pending['type'] === 'coat') {
                    $state->capacity += $pending['capacity'];
                } else {
                    $state->guns++;
                }
                break;
        }

        $state->pending = null;
        if ($state->health <= 0) {
            $state->status = 'dead';
        } elseif ($state->day >= $pack->days) {
            $state->status = 'finished';
        }
    }

    private static function answerPatrol(State $state, array $pending, string $answer, Rng $rng): void
    {
        switch ($answer) {
            case 'pay':
                $state->cash -= $pending['fee'];
                return;
            case 'run':
                if ($rng->float() < 0.55) {
                    return;
                }
                $damage = $rng->int(10, 30);
                break;
            case 'fight':
                $cops = $pending['cops'];
                $winChance = min(90, 20 + 25 * $state->guns - 5 * ($cops - 1)) / 100;
                if ($rng->float() < $winChance) {
                    $state->cash += 100 * $rng->int(5, 15) * $cops;
                    return;
                }
                $damage = max(10, $rng->int(20, 45) - 5 * $state->guns);
                break;
            default:
                throw new IntentRejected('bad_request');
        }

        $seize = 0.5 * Difficulty::get($state->difficulty)->seize;
        $state->health = max(0, $state->health - $damage);
        foreach ($state->hold as $good => $quantity) {
            $remaining = $quantity - (int) round($quantity * $seize);
            if ($remaining === 0) {
                unset($state->hold[$good], $state->paid[$good]);
            } else {
                $state->hold[$good] = $remaining;
            }
        }
    }

    private static function trade(State $state, string $action, array $intent): void
    {
        $good = $intent['g'];
        $price = $state->prices[$good];
        $held = $state->hold[$good] ?? 0;
        if ($action === 'buy') {
            $quantity = self::cappedAmount($intent['n'], self::buyRoom($state, $good));
            $cost = $quantity * $price;
            $previousCost = $held * ($state->paid[$good] ?? 0);
            $state->paid[$good] = (int) round(($previousCost + $cost) / ($held + $quantity));
            $state->hold[$good] = $held + $quantity;
            $state->cash -= $cost;
            return;
        }

        $quantity = self::cappedAmount($intent['n'], $held);
        $state->cash += $quantity * $price;
        if ($held === $quantity) {
            unset($state->hold[$good], $state->paid[$good]);
        } else {
            $state->hold[$good] = $held - $quantity;
        }
    }

    private static function buyRoom(State $state, string $good): int
    {
        return min(intdiv($state->cash, $state->prices[$good]), $state->capacity - array_sum($state->hold));
    }

    private static function cappedAmount(mixed $n, int $available): int
    {
        if ($available <= 0) {
            throw new IntentRejected('bad_request');
        }

        return min(self::positiveInt($n, self::MAX_AMOUNT), $available);
    }

    private static function positiveInt(mixed $n, int $max): int
    {
        if (!is_int($n) || $n <= 0 || $n > $max) {
            throw new IntentRejected('bad_request');
        }

        return $n;
    }

    /** @return array<string, int> */
    private static function rollPrices(Pack $pack, Rng $rng): array
    {
        $prices = [];
        $omitted = [];

        foreach ($pack->goods as $good) {
            if ($rng->float() < 0.75) {
                $prices[$good['id']] = $rng->int($good['min'], $good['max']);
            } else {
                $omitted[] = $good;
            }
        }

        foreach (array_slice($omitted, 0, max(0, 3 - count($prices))) as $good) {
            $prices[$good['id']] = $rng->int($good['min'], $good['max']);
        }

        return $prices;
    }
}
