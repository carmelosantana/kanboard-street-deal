<?php

declare(strict_types=1);

namespace Kanboard\Plugin\StreetDeal\Engine;

final class Engine
{
    private const MAX_AMOUNT = 1_000_000_000;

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

    public static function apply(State $state, array $intent, Pack $pack, ?Rng $rng = null): void
    {
        $action = $intent['t'] ?? null;
        if ($action === 'answer') {
            self::answer($state, $intent['v'] ?? null, $pack, $rng);
            return;
        }

        if ($action === 'buy' || $action === 'sell') {
            self::trade($state, $action, $intent);
            return;
        }

        if ($state->place !== $pack->home) {
            throw new IntentRejected('bad_request');
        }

        switch ($action) {
            case 'heal':
                $missing = $pack->health - $state->health;
                $cost = $missing * $pack->healCost;
                if ($missing <= 0 || $state->cash < $cost) {
                    throw new IntentRejected('bad_request');
                }
                $state->cash -= $cost;
                $state->health = $pack->health;
                return;
            case 'arm':
                $cost = 400 + 300 * $state->guns;
                if ($state->guns >= 3 || $state->cash < $cost) {
                    throw new IntentRejected('bad_request');
                }
                $state->cash -= $cost;
                $state->guns++;
                return;
        }

        $available = match ($action) {
            'deposit' => $state->cash,
            'withdraw' => $state->bank,
            'repay' => min($state->cash, $state->debt),
            'borrow' => max(0, ($state->cash + $state->bank - $state->debt) * 2 + $pack->debt) - $state->debt,
            default => throw new IntentRejected('bad_request'),
        };
        $amount = self::cappedAmount($intent['n'] ?? null, $available);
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

    private static function answer(State $state, mixed $answer, Pack $pack, ?Rng $rng): void
    {
        $pending = $state->pending;
        if (!is_string($answer) || $state->status !== 'open' || $pending === null || $rng === null) {
            throw new IntentRejected('bad_request');
        }

        switch ($pending['type']) {
            case 'patrol':
                self::answerPatrol($state, $pending, $answer, $rng);
                break;
            case 'coat':
            case 'pistol':
                if ($answer === 'no') {
                    break;
                }
                if ($answer !== 'yes' || $state->cash < $pending['cost']
                    || ($pending['type'] === 'pistol' && $state->guns >= 3)
                ) {
                    throw new IntentRejected('bad_request');
                }

                $state->cash -= $pending['cost'];
                if ($pending['type'] === 'coat') {
                    $state->capacity += $pending['capacity'];
                } else {
                    $state->guns++;
                }
                break;
            default:
                throw new IntentRejected('bad_request');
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
                if ($state->cash < $pending['fee']) {
                    throw new IntentRejected('bad_request');
                }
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
        $good = $intent['g'] ?? null;
        if (!is_string($good) || !isset($state->prices[$good])) {
            throw new IntentRejected('bad_request');
        }

        $price = $state->prices[$good];
        $held = $state->hold[$good] ?? 0;
        if ($action === 'buy') {
            $available = min(intdiv($state->cash, $price), $state->capacity - array_sum($state->hold));
            $quantity = self::cappedAmount($intent['n'] ?? null, $available);
            $cost = $quantity * $price;
            $previousCost = $held * ($state->paid[$good] ?? 0);
            $state->paid[$good] = (int) round(($previousCost + $cost) / ($held + $quantity));
            $state->hold[$good] = $held + $quantity;
            $state->cash -= $cost;
            return;
        }

        $quantity = self::cappedAmount($intent['n'] ?? null, $held);
        $state->cash += $quantity * $price;
        if ($held === $quantity) {
            unset($state->hold[$good], $state->paid[$good]);
        } else {
            $state->hold[$good] = $held - $quantity;
        }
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
