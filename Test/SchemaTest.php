<?php

require_once 'tests/units/Base.php';

use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Model\UserModel;
use Kanboard\Plugin\StreetDeal\Schema;
use KanboardTests\units\Base;

class SchemaTest extends Base
{
    private const RUN_ID = '0123456789abcdef0123456789abcdef';
    private const OTHER_RUN_ID = '1123456789abcdef0123456789abcdef';
    private const REQUEST_ID = '22222222222222222222222222222222';
    private const OTHER_REQUEST_ID = '33333333333333333333333333333333';
    private const NOW = 1_800_000_000;

    use \Kanboard\Plugin\StreetDeal\Test\ReleasesConnection;

    private PDO $pdo;
    private int $userId;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__.'/../Schema/'.ucfirst(DB_DRIVER).'.php';
        $this->pdo = $this->container['db']->getConnection();
        Schema\version_1($this->pdo);
        $this->userId = (new UserModel($this->container))->create(['username' => 'streetdeal-player']);
    }

    // D16. Kills removing either ON DELETE CASCADE or linking scores to the user or run with a foreign key.
    public function testVersionOneCreatesTablesAndKeepsScoresAfterUserDeletion(): void
    {
        $this->insertRun(self::RUN_ID);
        $this->insertScore();
        $this->pdo->prepare(
            'INSERT INTO streetdeal_requests (run_id, request_id, response, created_at) VALUES (?, ?, ?, ?)'
        )->execute([self::RUN_ID, self::REQUEST_ID, '{}', self::NOW]);
        $this->pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$this->userId]);

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM streetdeal_runs')->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM streetdeal_requests')->fetchColumn());
        $score = $this->pdo->query('SELECT user_id, name, score FROM streetdeal_scores')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame($this->userId, (int) $score['user_id']);
        $this->assertSame('Player at finish', $score['name']);
        $this->assertSame(3_000_000_000, (int) $score['score']);
    }

    // D9. Kills carrying the old done flag forward or assigning a terminal state to existing rows.
    public function testVersionTwoMigratesExistingScoresAndRemovesTheBackfillSetting(): void
    {
        $this->insertScore();
        $this->insertScore(self::OTHER_RUN_ID);
        $this->container['configModel']->save(['streetdeal_lanparty_backfill' => 'done', 'streetdeal_sweep_at' => '12']);
        $schema = new SchemaHandler($this->container);
        $schema->setSchemaVersion('StreetDeal', 1);

        $schema->loadSchema('StreetDeal');

        $this->assertSame(2, $schema->getSchemaVersion('StreetDeal'));
        $this->assertSame(
            [[null, null], [null, null]],
            $this->pdo->query('SELECT lanparty_state, lanparty_claimed_at FROM streetdeal_scores')->fetchAll(PDO::FETCH_NUM),
        );
        $settings = $this->container['db']->table('settings');
        $this->assertFalse($settings->eq('option', 'streetdeal_lanparty_backfill')->exists());
        $this->assertTrue($this->container['db']->table('settings')->eq('option', 'streetdeal_sweep_at')->exists());
    }

    // C9/C13. Kills removing a maintenance or leaderboard index or changing its column order.
    public function testSqliteIndexesCoverMaintenanceAndLeaderboardQueries(): void
    {
        if (DB_DRIVER !== 'sqlite') {
            $this->markTestSkipped('Uses SQLite index introspection');
        }

        Schema\version_2($this->pdo);
        foreach ([
            'streetdeal_runs' => [['status', 'updated_at'], ['user_id', 'status', 'difficulty']],
            'streetdeal_requests' => [['created_at']],
            'streetdeal_scores' => [['difficulty', 'ruleset', 'is_bot', 'score'], ['lanparty_state']],
        ] as $table => $expected) {
            $indexes = [];
            foreach ($this->pdo->query("PRAGMA index_list($table)")->fetchAll(PDO::FETCH_ASSOC) as $index) {
                $name = $this->pdo->quote($index['name']);
                $indexes[] = $this->pdo->query("PRAGMA index_info($name)")->fetchAll(PDO::FETCH_COLUMN, 2);
            }
            foreach ($expected as $columns) {
                $this->assertContains($columns, $indexes);
            }
        }
    }

    // C10. Kills dropping UNIQUE from streetdeal_scores.run_id.
    public function testTwoScoresCannotUseTheSameRunId(): void
    {
        $this->insertRun(self::RUN_ID);
        $this->insertScore();

        $this->expectException(PDOException::class);
        $this->insertScore();
    }

    // C9. Kills removing either column from the composite request key or dropping the key entirely.
    public function testRequestIdsAreUniquePerRun(): void
    {
        $this->insertRun(self::RUN_ID);
        $this->insertRun(self::OTHER_RUN_ID);
        $insert = $this->pdo->prepare(
            'INSERT INTO streetdeal_requests (run_id, request_id, response, created_at) VALUES (?, ?, ?, ?)'
        );
        $this->assertTrue($insert->execute([self::RUN_ID, self::REQUEST_ID, '{}', self::NOW]));
        $this->assertTrue($insert->execute([self::OTHER_RUN_ID, self::REQUEST_ID, '{}', self::NOW]));
        $this->assertTrue($insert->execute([self::RUN_ID, self::OTHER_REQUEST_ID, '{}', self::NOW]));

        $this->expectException(PDOException::class);
        $insert->execute([self::RUN_ID, self::REQUEST_ID, '{}', self::NOW]);
    }

    private function insertRun(string $runId): void
    {
        $this->pdo->prepare(
            'INSERT INTO streetdeal_runs
                (id, user_id, difficulty, ruleset, status, version, state, rng_secret, rng_counter,
                 is_bot, created_at, updated_at, finished_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $runId, $this->userId, 'classic', 'city-1', 'open', 0, '{}', str_repeat('a', 64),
            0, 0, self::NOW, self::NOW, null,
        ]);
    }

    private function insertScore(string $runId = self::RUN_ID): void
    {
        $this->pdo->prepare(
            'INSERT INTO streetdeal_scores
                (run_id, user_id, name, difficulty, ruleset, score, day, finished_at, is_bot, is_admin)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $runId, $this->userId, 'Player at finish', 'classic', 'city-1', 3_000_000_000,
            30, self::NOW, 0, 0,
        ]);
    }
}
