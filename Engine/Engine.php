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
            foreach (['buy', 'sell'] as $action) {
                $intent = ['t' => $action, 'g' => $id];
                if (self::amountMax($state, $intent, $pack) > 0) {
                    $intents[] = $intent;
                }
            }
        }
        if ($state->place === $pack->home) {
            foreach (['deposit', 'withdraw', 'repay', 'borrow'] as $action) {
                $intent = ['t' => $action];
                if (self::amountMax($state, $intent, $pack) > 0) {
                    $intents[] = $intent;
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

    public static function usedCapacity(State $state): int
    {
        return array_sum($state->hold);
    }

    /** Returns the quantity limit for a known intent, or null for actions without an amount. */
    public static function amountMax(State $state, array $intent, Pack $pack): ?int
    {
        $available = match ($intent['t']) {
            'buy' => min(
                intdiv($state->cash, $state->prices[$intent['g']]),
                $state->capacity - self::usedCapacity($state),
            ),
            'sell' => $state->hold[$intent['g']] ?? 0,
            'deposit' => $state->cash,
            'withdraw' => $state->bank,
            'repay' => min($state->cash, $state->debt),
            'borrow' => max(0, ($state->cash + $state->bank - $state->debt) * 2 + $pack->debt) - $state->debt,
            default => null,
        };

        return $available === null ? null : max(0, min(self::MAX_AMOUNT, $available));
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

        $amount = self::cappedAmount($intent['n'], self::amountMax($state, $intent, $pack));
        switch ($action) {
            case 'buy':
            case 'sell':
                self::trade($state, $action, $intent['g'], $amount);
                break;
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

        if ($pending['type'] === 'patrol') {
            [$kind, $text] = self::answerPatrol($state, $pending, $answer, $pack, $rng);
        } else {
            $cost = self::money($pack, $pending['cost']);
            if ($answer === 'no') {
                $kind = $pending['type'] . '_declined';
                $text = sprintf($pack->text[$kind], $cost);
            } else {
                $state->cash -= $pending['cost'];
                if ($pending['type'] === 'coat') {
                    $state->capacity += $pending['capacity'];
                    $kind = 'coat_bought';
                    $text = sprintf($pack->text[$kind], $cost, $pending['capacity']);
                } else {
                    $state->guns++;
                    $kind = 'pistol_bought';
                    $text = sprintf($pack->text[$kind], $cost);
                }
            }
        }

        $state->pending = null;
        if ($state->health <= 0) {
            $state->status = 'dead';
            $kind = 'death';
            $text .= ' ' . $pack->text[$kind];
        } elseif ($state->day >= $pack->days) {
            $state->status = 'finished';
        }
        $state->log[] = ['kind' => $kind, 'text' => $text, 'day' => $state->day];
    }

    /** @return array{string, string} Ledger kind and text. */
    private static function answerPatrol(State $state, array $pending, string $answer, Pack $pack, Rng $rng): array
    {
        switch ($answer) {
            case 'pay':
                $state->cash -= $pending['fee'];
                return ['paid', sprintf($pack->text['paid'], self::money($pack, $pending['fee']))];
            case 'run':
                if ($rng->float() < 0.55) {
                    return ['escaped', $pack->text['escaped']];
                }
                $damage = $rng->int(10, 30);
                break;
            case 'fight':
                $cops = $pending['cops'];
                $winChance = min(90, 20 + 25 * $state->guns - 5 * ($cops - 1)) / 100;
                if ($rng->float() < $winChance) {
                    $reward = 100 * $rng->int(5, 15) * $cops;
                    $state->cash += $reward;
                    return ['win', sprintf($pack->text['win'], self::money($pack, $reward))];
                }
                $damage = max(10, $rng->int(20, 45) - 5 * $state->guns);
                break;
            default:
                throw new IntentRejected('bad_request');
        }

        $seize = 0.5 * Difficulty::get($state->difficulty)->seize;
        $state->health = max(0, $state->health - $damage);
        $seized = 0;
        foreach ($state->hold as $good => $quantity) {
            $taken = (int) round($quantity * $seize);
            $seized += $taken;
            $remaining = $quantity - $taken;
            if ($remaining === 0) {
                unset($state->hold[$good], $state->paid[$good]);
            } else {
                $state->hold[$good] = $remaining;
            }
        }

        return $answer === 'run'
            ? ['caught', sprintf($pack->text['caught'], $damage, $seized)]
            : ['lost', sprintf($pack->text['lost'], $damage)];
    }

    private static function money(Pack $pack, int $amount): string
    {
        return $pack->currency . number_format($amount, 0, '.', ',');
    }

    private static function trade(State $state, string $action, string $good, int $quantity): void
    {
        $price = $state->prices[$good];
        $held = $state->hold[$good] ?? 0;
        if ($action === 'buy') {
            $cost = $quantity * $price;
            $previousCost = $held * ($state->paid[$good] ?? 0);
            $state->paid[$good] = (int) round(($previousCost + $cost) / ($held + $quantity));
            $state->hold[$good] = $held + $quantity;
            $state->cash -= $cost;
            return;
        }

        $state->cash += $quantity * $price;
        if ($held === $quantity) {
            unset($state->hold[$good], $state->paid[$good]);
        } else {
            $state->hold[$good] = $held - $quantity;
        }
    }

    private static function cappedAmount(mixed $n, int $available): int
    {
        if ($available <= 0 || !is_int($n) || $n <= 0 || $n > self::MAX_AMOUNT) {
            throw new IntentRejected('bad_request');
        }

        return min($n, $available);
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
