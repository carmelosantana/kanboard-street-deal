<?php

declare(strict_types=1);

require_once __DIR__.'/../EndpointHarness.php';

use Kanboard\Plugin\StreetDeal\Test\EndpointHarness;

final class StreetDealScoreControllerTest extends EndpointHarness
{
    // D14, C1/C6/C11. Kills HTML-encoding names, omitting season metadata, or exposing a rival as the caller's best.
    public function testScoresReturnNamesAsJsonDataAndFilterByDifficultySeasonAndList(): void
    {
        $run = $this->runs->create($this->player, 'classic', false);
        $insert = $this->pdo->prepare('INSERT INTO streetdeal_scores
            (run_id, user_id, name, difficulty, ruleset, score, day, finished_at, is_bot, is_admin)
            VALUES (?, ?, ?, ?, ?, ?, 30, 1, ?, 0)');
        $insert->execute([$run['run'], $this->player, self::PLAYER_NAME, 'classic', 'city-1', 123, 0]);
        $insert->execute([str_repeat('b', 32), $this->other, 'Bot', 'classic', 'city-1', 999, 1]);
        $insert->execute([str_repeat('c', 32), $this->other, 'Fair', 'fair', 'city-1', 888, 0]);
        $insert->execute([str_repeat('d', 32), $this->other, 'Earlier', 'classic', 'city-0', 777, 0]);

        $query = ['difficulty' => 'classic', 'list' => 'humans'];
        [$status, $scores] = $this->callEndpoint('street-deal/scores', query: $query);
        $this->assertSame(200, $status);
        $this->assertSame([
            ['name' => self::PLAYER_NAME, 'score' => 123, 'day' => 30, 'finished_at' => 1, 'is_admin' => 0],
        ], $scores['rows']);
        $this->assertSame($scores['rows'][0], $scores['best']);
        $this->assertSame(['city-1', 'city-0'], $scores['seasons']);
        $this->assertSame('city-1', $scores['current_season']);
        [, $scores] = $this->callEndpoint('street-deal/scores', query: $query + ['season' => 'city-0']);
        $this->assertSame(['Earlier'], array_column($scores['rows'], 'name'));
        $this->assertNull($scores['best']);
        $this->assertSame('city-1', $scores['current_season']);

        // C14. Kills omitting the audit entry for invalid score queries.
        $this->captureAudit();
        $this->assertError(400, 'bad_request', $this->callEndpoint('street-deal/scores', query: [
            'difficulty' => 'classic', 'list' => 'all',
        ]));
        $this->assertAudit("streetdeal bad_request user={$this->player} run=- route=street-deal/scores");
    }
}
