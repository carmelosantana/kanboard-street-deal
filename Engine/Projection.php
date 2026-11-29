<?php

declare(strict_types=1);

namespace Kanboard\Plugin\StreetDeal\Engine;

final class Projection
{
    public static function forClient(State $state, Pack $pack, int $version): array
    {
        $goods = array_column($pack->goods, 'id', 'id');
        $hold = array_intersect_key($state->hold, $goods);
        $used = array_sum($hold);
        $netWorth = $state->cash + $state->bank - $state->debt;

        $legal = Engine::legal($state, $pack);
        foreach ($legal as &$intent) {
            // Match Engine's available quantities and request limit.
            $available = match ($intent['t']) {
                'buy' => min(intdiv($state->cash, $state->prices[$intent['g']]), $state->capacity - $used),
                'sell' => $hold[$intent['g']],
                'deposit' => $state->cash,
                'withdraw' => $state->bank,
                'repay' => min($state->cash, $state->debt),
                'borrow' => max(0, $netWorth * 2 + $pack->debt) - $state->debt,
                default => null,
            };
            if ($available !== null) {
                $intent['max'] = min($available, 1_000_000_000);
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
            'used' => $used,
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
