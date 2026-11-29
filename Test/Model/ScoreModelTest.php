<?php

declare(strict_types=1);

require_once 'tests/units/Base.php';

use Kanboard\Core\Security\Role;
use Kanboard\Model\UserModel;
use Kanboard\Plugin\StreetDeal\Model\RunModel;
use Kanboard\Plugin\StreetDeal\Model\ScoreModel;
use Kanboard\Plugin\StreetDeal\Schema;
use KanboardTests\units\Base;

final class ScoreModelTest extends Base
{
    private const REQUEST = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const DECLINE = ['t' => 'answer', 'v' => 'no'];

    use \Kanboard\Plugin\StreetDeal\Test\ReleasesConnection;

    private PDO $pdo;
    private UserModel $users;
    private RunModel $runs;
    private ScoreModel $scores;
    private int $userId;
    private int $fixtureId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__.'/../../Schema/'.ucfirst(DB_DRIVER).'.php';
        $this->pdo = $this->container['db']->getConnection();
        Schema\version_1($this->pdo);
        $this->users = new UserModel($this->container);
        $this->userId = $this->users->create(['username' => 'player']);
        $this->runs = new RunModel($this->container);
        $this->scores = new ScoreModel($this->container);
    }

    // D12, D16, C10–C12. Kills valuing cargo at market price, reading classification
    // from state JSON, or reading the player's current name when listing a score.
    public function testFinalMoveRecordsOneScoreWithFinishTimeIdentity(): void
    {
        $runId = $this->terminalFixture(['difficulty' => 'fair'], true, 'city-0');
        $this->users->update(['id' => $this->userId, 'name' => 'Name at finish', 'role' => Role::APP_ADMIN]);

        $response = $this->runs->act($this->userId, $runId, 0, self::REQUEST, self::DECLINE);
        $this->assertSame('finished', $response['status']);
        $this->assertSame('finished', $this->runRow($runId)['status']);

        $this->users->update(['id' => $this->userId, 'name' => 'Renamed', 'role' => Role::APP_USER]);
        $this->assertSame($response, $this->runs->act($this->userId, $runId, 0, self::REQUEST, self::DECLINE));
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM streetdeal_scores')->fetchColumn());
        $row = $this->scoreRow($runId);
        $this->assertSame($this->userId, (int) $row['user_id']);
        $this->assertSame('Name at finish', $row['name']);
        $this->assertSame(850, (int) $row['score']);
        $this->assertSame(30, (int) $row['day']);
        $this->assertSame('classic', $row['difficulty']);
        $this->assertSame('city-0', $row['ruleset']);
        $this->assertSame(1, (int) $row['is_bot']);
        $this->assertSame(1, (int) $row['is_admin']);
        $this->assertGreaterThan(0, (int) $row['finished_at']);
        $this->assertSame($row['finished_at'], $this->runRow($runId)['finished_at']);
        $this->assertSame([], $this->scores->top('classic', 'city-0', 'humans'));
        $top = $this->scores->top('classic', 'city-0', 'bots');
        $this->assertSame(['Name at finish'], array_column($top, 'name'));
        $this->assertSame([1], array_column($top, 'is_admin'));
    }

    // C10. Kills a bare insert that aborts the terminal move if its score already exists.
    public function testExistingScoreForTheRunIsKept(): void
    {
        $runId = $this->terminalFixture();
        $this->fixtureScore($this->userId, 'First snapshot', 900, 1, runId: $runId);
        $before = $this->scoreRow($runId);

        $response = $this->runs->act($this->userId, $runId, 0, self::REQUEST, self::DECLINE);

        $this->assertSame('finished', $response['status']);
        $this->assertSame($before, $this->scoreRow($runId));
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM streetdeal_scores')->fetchColumn());
    }

    // D12. Kills ranking a death or keeping the run open after a lethal move.
    public function testDeathIsRecordedWithoutAScore(): void
    {
        $runId = $this->terminalFixture([
            'day' => 3,
            'health' => 1,
            'pending' => ['type' => 'patrol', 'fee' => 200, 'cops' => 1],
        ]);

        $response = $this->runs->act($this->userId, $runId, 0, self::REQUEST, ['t' => 'answer', 'v' => 'fight']);

        $this->assertSame('dead', $response['status']);
        $row = $this->runRow($runId);
        $this->assertSame('dead', $row['status']);
        $this->assertGreaterThan(0, (int) $row['finished_at']);
        $this->assertFalse($this->scoreRow($runId));
        $this->assertNull($this->scores->best($this->userId, 'classic', 'city-1', 'humans'));
    }

    // C10. Kills inserting the score after the move transaction has committed.
    public function testScoreWriteFailureRollsBackTheLastMoveAndItsReceipt(): void
    {
        $runId = $this->terminalFixture();
        $before = $this->runRow($runId);
        $this->pdo->exec('DROP TABLE streetdeal_scores');

        try {
            $this->runs->act($this->userId, $runId, 0, self::REQUEST, self::DECLINE);
            $this->fail('Expected the score write to fail');
        } catch (PDOException) {
            $this->assertSame($before, $this->runRow($runId));
            $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM streetdeal_requests')->fetchColumn());
        }
    }

    // C11. Kills saving an empty display name instead of the username.
    public function testWithoutADisplayNameTheScoreUsesTheUsername(): void
    {
        $runId = $this->terminalFixture();
        $this->runs->act($this->userId, $runId, 0, self::REQUEST, self::DECLINE);

        $row = $this->scoreRow($runId);
        $this->assertSame('player', $row['name']);
        $this->assertSame(0, (int) $row['is_admin']);
    }

    // D12, D14, D16. Kills ranking two scores from one player, limiting before deduplication,
    // choosing a later finish in a tie, or omitting a difficulty, ruleset or bot filter.
    public function testTopRanksTheBestScorePerPlayerWithinEachList(): void
    {
        $rivalId = $this->users->create(['username' => 'rival']);
        $this->fixtureScore($this->userId, 'Player later', 900, 4);
        $this->fixtureScore($this->userId, 'Player best', 900, 3);
        $this->fixtureScore($this->userId, 'Player lower', 800, 1);
        $this->fixtureScore($rivalId, 'Early rival', 900, 2);
        $this->fixtureScore($this->userId, 'Bot', 1200, 1, bot: true);
        $this->fixtureScore($this->userId, 'Past season', 1300, 1, ruleset: 'city-0');
        $this->fixtureScore($this->userId, 'Fair player', 1400, 1, difficulty: 'fair');

        $expected = ['Early rival', 'Player best'];
        for ($i = 0; $i < 10; ++$i) {
            $name = 'extra-'.$i;
            $userId = $this->users->create(['username' => $name]);
            $this->fixtureScore($userId, $name, 700 - $i, 1);
            if ($i < 8) {
                $expected[] = $name;
            }
        }

        $this->assertSame($expected, array_column($this->scores->top('classic', 'city-1', 'humans'), 'name'));
        $this->assertSame(['Bot'], array_column($this->scores->top('classic', 'city-1', 'bots'), 'name'));
        $this->assertSame(['Past season'], array_column($this->scores->top('classic', 'city-0', 'humans'), 'name'));
        $this->assertSame(['city-1', 'city-0'], $this->scores->seasons());
    }

    // D12, D14, D15, C1. Kills dropping the caller or any selector, or choosing the later tied score.
    public function testBestReturnsOnlyTheCallersHighestScoreForTheSelectedBoard(): void
    {
        $rivalId = $this->users->create(['username' => 'rival']);
        $this->fixtureScore($rivalId, 'Rival', 2000, 1);
        $this->fixtureScore($this->userId, 'Lower score', 800, 1);
        $this->fixtureScore($this->userId, 'Later finish', 900, 4);
        $this->fixtureScore($this->userId, 'Best finish', 900, 3);
        $this->fixtureScore($this->userId, 'Bot', 1200, 1, bot: true);
        $this->fixtureScore($this->userId, 'Past season', 1300, 1, ruleset: 'city-0');
        $this->fixtureScore($this->userId, 'Fair player', 1400, 1, difficulty: 'fair');

        $this->assertSame(
            ['name' => 'Best finish', 'score' => 900, 'day' => 30, 'finished_at' => 3, 'is_admin' => 0],
            $this->scores->best($this->userId, 'classic', 'city-1', 'humans'),
        );
        $this->assertSame(1200, $this->scores->best($this->userId, 'classic', 'city-1', 'bots')['score']);
        $this->assertSame(1300, $this->scores->best($this->userId, 'classic', 'city-0', 'humans')['score']);
        $this->assertSame(1400, $this->scores->best($this->userId, 'fair', 'city-1', 'humans')['score']);
        $this->assertNull($this->scores->best($rivalId, 'fair', 'city-1', 'humans'));
    }

    private function terminalFixture(array $overrides = [], bool $bot = false, string $ruleset = 'city-1'): string
    {
        $runId = $this->runs->create($this->userId, 'classic', $bot)['run'];
        $state = array_replace(json_decode($this->runRow($runId)['state'], true, flags: JSON_THROW_ON_ERROR), [
            'day' => 30,
            'cash' => 700,
            'bank' => 400,
            'debt' => 250,
            'hold' => ['weed' => 5],
            'paid' => ['weed' => 200],
            'pending' => ['type' => 'coat', 'cost' => 400, 'capacity' => 20],
        ], $overrides);
        $this->pdo->prepare('UPDATE streetdeal_runs SET state = ?, ruleset = ?, rng_secret = ?, rng_counter = 0 WHERE id = ?')
            ->execute([json_encode($state, JSON_THROW_ON_ERROR), $ruleset, str_repeat('0', 64), $runId]);
        return $runId;
    }

    private function fixtureScore(
        int $userId,
        string $name,
        int $score,
        int $finishedAt,
        bool $bot = false,
        string $ruleset = 'city-1',
        string $difficulty = 'classic',
        ?string $runId = null,
    ): void {
        $runId ??= sprintf('%032x', ++$this->fixtureId);
        $this->pdo->prepare(
            'INSERT INTO streetdeal_scores
                (run_id, user_id, name, difficulty, ruleset, score, day, finished_at, is_bot, is_admin)
             VALUES (?, ?, ?, ?, ?, ?, 30, ?, ?, 0)',
        )->execute([$runId, $userId, $name, $difficulty, $ruleset, $score, $finishedAt, (int) $bot]);
    }

    private function runRow(string $id): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM streetdeal_runs WHERE id = ?');
        $statement->execute([$id]);
        return $statement->fetch(PDO::FETCH_ASSOC);
    }

    private function scoreRow(string $runId): array|false
    {
        $statement = $this->pdo->prepare('SELECT * FROM streetdeal_scores WHERE run_id = ?');
        $statement->execute([$runId]);
        return $statement->fetch(PDO::FETCH_ASSOC);
    }
}
