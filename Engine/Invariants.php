<?php

declare(strict_types=1);

namespace Kanboard\Plugin\StreetDeal\Engine;

use LogicException;

final class Invariants
{
    public static function assert(State $state, Pack $pack): void
    {
        if ($state->cash < 0 || $state->bank < 0 || $state->debt < 0) {
            throw new LogicException('Balances cannot be negative');
        }
        if ($state->guns > 3) {
            throw new LogicException('Gun limit exceeded');
        }
        if ($state->health > $pack->health) {
            throw new LogicException('Maximum health exceeded');
        }
        if ($state->day < 1 || $state->day > $pack->days) {
            throw new LogicException('Day outside the run');
        }
        if (!in_array($state->place, array_column($pack->places, 'id'), true)) {
            throw new LogicException('Unknown place');
        }
        if ($state->status === 'dead' && $state->health > 0) {
            throw new LogicException('Dead run has positive health');
        }
        if (!in_array($state->status, ['open', 'finished', 'dead', 'forfeit'], true)) {
            throw new LogicException('Unknown run status');
        }

        $goods = array_column($pack->goods, null, 'id');
        foreach (['prices', 'hold', 'paid'] as $field) {
            $values = $state->$field;
            if (array_diff_key($values, $goods) !== []) {
                throw new LogicException("Unknown good in $field");
            }
            self::assertFieldTypes($values, $field);
        }
        foreach ($state->hold as $quantity) {
            if ($quantity < 0) {
                throw new LogicException('Holdings cannot be negative');
            }
        }
        if (array_sum($state->hold) > $state->capacity) {
            throw new LogicException('Cargo capacity exceeded');
        }

        // State's scalar types are enforced by its properties. Check values inside its arrays here.
        self::assertFieldTypes($state->pending ?? [], 'pending', ['type']);
        foreach ($state->log as $entry) {
            if (!is_array($entry)) {
                throw new LogicException('Log entry must be an array');
            }
            self::assertFieldTypes($entry, 'log', ['kind', 'text']);
        }
    }

    private static function assertFieldTypes(array $fields, string $section, array $textFields = []): void
    {
        foreach ($fields as $field => $value) {
            $isValid = in_array($field, $textFields, true) ? is_string($value) : is_int($value);
            if (!$isValid) {
                throw new LogicException("Invalid type for $section.$field");
            }
        }
    }
}
