<?php

declare(strict_types=1);

namespace Kanboard\Plugin\StreetDeal\Engine;

final class Engine
{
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

    public static function go(State $state, string $destination, Pack $pack, Rng $rng): bool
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

        if ($state->day >= $pack->days && $state->pending === null) {
            $state->status = 'finished';
        }

        return true;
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
