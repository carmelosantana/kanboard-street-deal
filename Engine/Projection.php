<?php

declare(strict_types=1);

namespace Kanboard\Plugin\StreetDeal\Engine;

final class Projection
{
    public static function forClient(State $state, Pack $pack, int $version): array
    {
        $goods = array_column($pack->goods, 'id', 'id');
        $hold = array_intersect_key($state->hold, $goods);
        $netWorth = $state->cash + $state->bank - $state->debt;

        $legal = Engine::legal($state, $pack);
        foreach ($legal as &$intent) {
            $max = Engine::amountMax($state, $intent, $pack);
            if ($max !== null) {
                $intent['max'] = $max;
            }
            if ($intent['t'] === 'arm') {
                $intent['cost'] = Engine::gunCost($state);
            }
        }
        unset($intent);

        return [
            'day' => $state->day,
            'place' => $state->place,
            'cash' => $state->cash,
            'bank' => $state->bank,
            'debt' => $state->debt,
            'health' => $state->health,
            'capacity' => $state->capacity,
            'used' => Engine::usedCapacity($state),
            'guns' => $state->guns,
            'hold' => $hold,
            'paid' => array_intersect_key($state->paid, $goods),
            'prices' => array_intersect_key($state->prices, $goods),
            'pending' => self::pending($state->pending),
            'status' => $state->status,
            'netWorth' => $netWorth,
            'log' => array_map(
                static fn (array $entry): array => [
                    'kind' => $entry['kind'],
                    'text' => $entry['text'],
                    'day' => $entry['day'],
                ],
                array_slice($state->log, -50),
            ),
            'legal' => $legal,
            'version' => $version,
        ];
    }

    private static function pending(?array $pending): ?array
    {
        return match ($pending['type'] ?? null) {
            'patrol' => ['type' => 'patrol', 'fee' => $pending['fee']],
            'coat' => ['type' => 'coat', 'capacity' => $pending['capacity'], 'cost' => $pending['cost']],
            'pistol' => ['type' => 'pistol', 'cost' => $pending['cost']],
            default => null,
        };
    }
}
