<?php

declare(strict_types=1);

require_once __DIR__.'/../EndpointHarness.php';

use Kanboard\Core\Security\Role;
use Kanboard\Plugin\StreetDeal\Model\ScoreModel;
use Kanboard\Plugin\StreetDeal\Test\EndpointHarness;

final class AccountRulesTest extends EndpointHarness
{
    // D16. Kills dropping the users join or the active filter, applying them to past
    // seasons, or replacing the finish-time name with the user's current name.
    public function testOnlyTheCurrentSeasonHidesDisabledAndDeletedPlayers(): void
    {
        $users = $this->container['userModel'];
        $removed = $users->create(['username' => 'removed']);
        $run = $this->runs->create($removed, 'classic', false);
        $insert = $this->pdo->prepare('INSERT INTO streetdeal_scores
            (run_id, user_id, name, difficulty, ruleset, score, day, finished_at, is_bot, is_admin)
            VALUES (?, ?, ?, ?, ?, ?, 30, 1, ?, 0)');
        $insert->execute([str_repeat('a', 32), $this->player, 'Active snapshot', 'classic', 'city-1', 100, 0]);
        $insert->execute([str_repeat('b', 32), $this->other, 'Disabled snapshot', 'classic', 'city-1', 300, 0]);
        $insert->execute([str_repeat('c', 32), $this->other, 'Disabled snapshot', 'classic', 'city-0', 300, 0]);
        $insert->execute([str_repeat('d', 32), $removed, 'Deleted snapshot', 'classic', 'city-1', 200, 0]);
        $insert->execute([str_repeat('e', 32), $removed, 'Deleted snapshot', 'classic', 'city-0', 200, 0]);
        $insert->execute([str_repeat('f', 32), $this->other, 'Disabled bot', 'classic', 'city-1', 300, 1]);

        $users->update(['id' => $this->other, 'name' => 'Renamed']);
        $users->disable($this->other);
        $users->remove($removed);

        $scores = new ScoreModel($this->container);
        $this->assertSame(['Active snapshot'], array_column($scores->top('classic', 'city-1', 'humans'), 'name'));
        $this->assertSame([], $scores->top('classic', 'city-1', 'bots'));
        $this->assertSame(
            ['Disabled snapshot', 'Deleted snapshot'],
            array_column($scores->top('classic', 'city-0', 'humans'), 'name'),
        );
        $this->assertNotContains($run['run'], array_column($this->runRows(), 'id'));
        $this->assertSame(6, (int) $this->pdo->query('SELECT COUNT(*) FROM streetdeal_scores')->fetchColumn());
    }

    // D16/C9. Kills omitting the sweep from scores, forfeiting active or terminal runs,
    // or leaving a stale version eligible for a concurrent move.
    public function testScoresReadForfeitsOnlyOpenRunsOfDisabledPlayers(): void
    {
        $active = $this->runs->create($this->player, 'classic', false);
        $open = $this->runs->create($this->other, 'classic', false);
        $finished = $this->runs->create($this->other, 'fair', false);
        $this->finish($this->other, $finished['run']);
        $this->container['userModel']->disable($this->other);

        [$status, $scores] = $this->callEndpoint('street-deal/scores', query: [
            'difficulty' => 'classic', 'list' => 'humans', 'season' => 'city-0',
        ]);
        $this->assertSame(200, $status);
        $this->assertSame([], $scores['rows']);

        $rows = array_column($this->runRows(), null, 'id');
        $this->assertSame('forfeit', $rows[$open['run']]['status']);
        $this->assertSame($open['version'] + 1, (int) $rows[$open['run']]['version']);
        $this->assertSame('open', $rows[$active['run']]['status']);
        $this->assertSame('finished', $rows[$finished['run']]['status']);
    }

    // D16. Kills omitting the sweep from run/new or limiting it to the caller's difficulty.
    public function testNewRunForfeitsOtherDisabledPlayersRuns(): void
    {
        $other = $this->runs->create($this->other, 'fair', false);
        $this->container['userModel']->disable($this->other);

        [$status, $new] = $this->callEndpoint('street-deal/run/new', 'POST', [
            'difficulty' => 'classic', 'csrf_token' => $this->csrf,
        ]);

        $this->assertSame(200, $status);
        $rows = array_column($this->runRows(), null, 'id');
        $this->assertSame('forfeit', $rows[$other['run']]['status']);
        $this->assertSame('open', $rows[$new['run']]['status']);
    }

    // D16. Kills omitting the admin mark or reading the user's role when listing a score.
    public function testFinishedAdminRunKeepsItsAdminMark(): void
    {
        $users = $this->container['userModel'];
        $users->update(['id' => $this->player, 'role' => Role::APP_ADMIN]);
        $run = $this->runs->create($this->player, 'classic', false);
        $this->finish($this->player, $run['run']);
        $users->update(['id' => $this->player, 'role' => Role::APP_USER]);

        $scores = new ScoreModel($this->container);
        $this->assertSame([1], array_column($scores->top('classic', 'city-1', 'humans'), 'is_admin'));
    }

    private function finish(int $userId, string $runId): void
    {
        $row = array_column($this->runRows(), null, 'id')[$runId];
        $state = json_decode($row['state'], true, flags: JSON_THROW_ON_ERROR);
        $state['day'] = 30;
        $state['pending'] = ['type' => 'coat', 'cost' => 400, 'capacity' => 20];
        $this->pdo->prepare('UPDATE streetdeal_runs SET state = ? WHERE id = ?')
            ->execute([json_encode($state, JSON_THROW_ON_ERROR), $runId]);
        $result = $this->runs->act($userId, $runId, 0, str_repeat('a', 32), ['t' => 'answer', 'v' => 'no']);
        $this->assertSame('finished', $result['status']);
    }
}
