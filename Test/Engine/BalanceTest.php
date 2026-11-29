<?php

declare(strict_types=1);

use Kanboard\Plugin\StreetDeal\Engine\Difficulty;
use Kanboard\Plugin\StreetDeal\Engine\Pack;
use Kanboard\Plugin\StreetDeal\Test\Support\Bots;
use PHPUnit\Framework\TestCase;

final class BalanceTest extends TestCase
{
    public function testCityBalanceAcrossFixedSeeds(): void
    {
        $pack = Pack::load('city');
        $classic = Bots::arena($pack, Difficulty::get('classic'), 300);
        $fair = Bots::arena($pack, Difficulty::get('fair'), 300);

        $careful = ['midpoint', 'homebody', 'coward'];
        $inRed = 0;
        foreach ($careful as $bot) {
            $inRed += $classic[$bot]['inRed'];
        }
        $debtRate = $inRed / 900;

        // D5. Mutation: ignore the Classic patrol multiplier, dropping the debt rate below 15%.
        $message = sprintf('Classic careful bots finished in debt in %d/900 runs (%.2f%%)', $inRed, $debtRate * 100);
        $this->assertGreaterThanOrEqual(0.15, $debtRate, $message);
        $this->assertLessThanOrEqual(0.35, $debtRate, $message);

        // D5. Mutation: apply the Classic preset to Fair too.
        foreach ($careful as $bot) {
            $this->assertGreaterThan($classic[$bot]['median'], $fair[$bot]['median'], "$bot Fair median");
        }

        // D6. Mutation: remove the pistol bonus from fight odds.
        $this->assertLessThan(150, $classic['brawler']['dead'], 'Classic brawler deaths out of 300 runs');
    }
}
