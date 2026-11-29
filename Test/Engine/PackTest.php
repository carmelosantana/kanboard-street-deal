<?php

declare(strict_types=1);

use Kanboard\Plugin\StreetDeal\Engine\Difficulty;
use Kanboard\Plugin\StreetDeal\Engine\Pack;
use PHPUnit\Framework\TestCase;

final class PackTest extends TestCase
{
    public function testCityPackMatchesTheRulesTable(): void
    {
        $pack = Pack::load('city');

        // D2. Mutation: increasing any good's max by one changes its row.
        $this->assertSame([
            ['id' => 'ludes', 'label' => 'Ludes', 'min' => 15, 'max' => 70],
            ['id' => 'weed', 'label' => 'Weed', 'min' => 30, 'max' => 120],
            ['id' => 'speed', 'label' => 'Speed', 'min' => 80, 'max' => 260],
            ['id' => 'shrooms', 'label' => 'Shrooms', 'min' => 200, 'max' => 700],
            ['id' => 'acid', 'label' => 'Acid', 'min' => 600, 'max' => 1800],
            ['id' => 'pcp', 'label' => 'PCP', 'min' => 900, 'max' => 2600],
            ['id' => 'heroin', 'label' => 'Heroin', 'min' => 4000, 'max' => 11000],
            ['id' => 'coke', 'label' => 'Cocaine', 'min' => 12000, 'max' => 26000],
        ], $pack->goods);

        $this->assertSame([
            'les' => 0.04,
            'bronx' => 0.10,
            'harlem' => 0.08,
            'times' => 0.14,
            'coney' => 0.06,
            'queens' => 0.05,
        ], array_column($pack->places, 'risk', 'id'));

        foreach ([
            'cash' => 1500,
            'debt' => 4000,
            'capacity' => 60,
            'health' => 100,
            'days' => 30,
            'debtRate' => 0.06,
            'bankRate' => 0.015,
            'healCost' => 40,
            'home' => 'les',
            'ruleset' => 'city-1',
        ] as $property => $expected) {
            $this->assertSame($expected, $pack->$property, $property);
        }

        // D7. Mutation: copying the prototype's found-bag text restores the find key.
        $this->assertArrayNotHasKey('find', $pack->text);
    }

    public function testDifficultyPresetsMatchTheRulesTable(): void
    {
        // D5. Mutation: lowering Classic patrol to 2.0 changes the Classic row.
        foreach ([
            'classic' => [2.5, 2.0, 1.5],
            'fair' => [1.0, 1.0, 1.0],
        ] as $id => $expected) {
            $difficulty = Difficulty::get($id);
            $this->assertSame($expected, [$difficulty->patrol, $difficulty->bad, $difficulty->seize], $id);
        }
    }

    public function testUnknownDifficultyThrows(): void
    {
        // D5. Mutation: falling back to Fair accepts an unknown preset.
        $this->expectException(InvalidArgumentException::class);
        Difficulty::get('unknown');
    }
}
