<?php

declare(strict_types=1);

namespace Kanboard\Plugin\StreetDeal\Engine;

final class Events
{
    public static function arrive(State $state, Pack $pack, Difficulty $difficulty, Rng $rng): void
    {
        $used = array_sum($state->hold);
        if ($used > 0) {
            $risk = array_column($pack->places, 'risk', 'id')[$state->place];
            $chance = ($risk + $used / $state->capacity * 0.08) * $difficulty->patrol;
            if ($rng->float() < $chance) {
                $state->pending = [
                    'type' => 'patrol',
                    'fee' => max(200, (int) round($state->cash * 0.2)),
                    'cops' => $rng->int(1, 3),
                ];
                self::log($state, 'patrol', $pack->text['patrol']);
                return;
            }
        }

        // Accumulate whole percentage points before converting to probability.
        $crashEnd = 8;
        $spikeEnd = $crashEnd + 8;
        $mugEnd = $spikeEnd + 4 * $difficulty->bad;
        $coatEnd = $mugEnd + 8;
        $pistolEnd = $coatEnd + 4;

        $roll = $rng->float();
        if ($roll < $spikeEnd / 100) {
            $kind = $roll < $crashEnd / 100 ? 'crash' : 'spike';
            $ids = array_keys($state->prices);
            $id = $ids[$rng->int(0, count($ids) - 1)];
            $good = array_column($pack->goods, null, 'id')[$id];
            $factor = $rng->float();
            $state->prices[$id] = match ($kind) {
                'crash' => max(1, (int) round($good['min'] * (0.2 + $factor * 0.3))),
                'spike' => (int) round($good['max'] * (2 + $factor * 2)),
            };
            self::log($state, $kind, sprintf($pack->text[$kind], $good['label']));
        } elseif ($roll < $mugEnd / 100) {
            if ($state->cash > 100) {
                $loss = (int) round($state->cash * (0.1 + $rng->float() * 0.15));
                $state->cash -= $loss;
                self::log($state, 'mug', $pack->text['mug'] . ' −' . self::money($pack, $loss));
            }
        } elseif ($roll < $coatEnd / 100) {
            $capacity = 20;
            $cost = $rng->int(4, 9) * 100;
            $state->pending = ['type' => 'coat', 'capacity' => $capacity, 'cost' => $cost];
            self::log($state, 'coat', sprintf($pack->text['hold'], $capacity, self::money($pack, $cost)));
        } elseif ($roll < $pistolEnd / 100) {
            $cost = $rng->int(3, 6) * 100;
            $state->pending = ['type' => 'pistol', 'cost' => $cost];
            self::log($state, 'pistol', sprintf($pack->text['gun'], self::money($pack, $cost)));
        }
    }

    private static function log(State $state, string $kind, string $text): void
    {
        $state->log[] = ['kind' => $kind, 'text' => $text, 'day' => $state->day];
    }

    private static function money(Pack $pack, int $amount): string
    {
        return $pack->currency . number_format($amount, 0, '.', ',');
    }
}
