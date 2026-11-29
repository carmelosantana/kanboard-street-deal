<?php

declare(strict_types=1);

require_once 'tests/units/Base.php';

use Kanboard\Model\UserModel;
use Kanboard\Plugin\StreetDeal\Engine\Engine;
use Kanboard\Plugin\StreetDeal\Engine\HmacRng;
use Kanboard\Plugin\StreetDeal\Engine\Pack;
use Kanboard\Plugin\StreetDeal\Engine\State;
use Kanboard\Plugin\StreetDeal\Model\RunModel;
use Kanboard\Plugin\StreetDeal\Model\RunRejected;
use Kanboard\Plugin\StreetDeal\Model\ScoreModel;
use Kanboard\Plugin\StreetDeal\Schema;
use KanboardTests\units\Base;
use PicoDb\Database;
use Pimple\Container;

final class RunModelTest extends Base
{
    private const REQUEST = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const OTHER_REQUEST = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const DEPOSIT = ['t' => 'deposit', 'n' => 100];

    use \Kanboard\Plugin\StreetDeal\Test\ReleasesConnection;

    private PDO $pdo;
    private RunModel $runs;
    private int $userId;
    private int $otherUserId;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__.'/../../Schema/'.ucfirst(DB_DRIVER).'.php';
        $this->pdo = $this->container['db']->getConnection();
        Schema\version_1($this->pdo);
        $users = new UserModel($this->container);
        $this->userId = $users->create(['username' => 'player']);
        $this->otherUserId = $users->create(['username' => 'other-player']);
        $this->runs = new RunModel($this->container);
    }

    // D11. Kills deleting the old run, reusing its secret, or dropping either restart filter.
    public function testRestartRecordsForfeitOnlyForTheSamePlayerAndDifficulty(): void
    {
        $first = $this->runs->create($this->userId, 'classic', false);
        $fair = $this->runs->create($this->userId, 'fair', false);
        $other = $this->runs->create($this->otherUserId, 'classic', false);
        $replacement = $this->runs->create($this->userId, 'classic', true);

        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/D', $replacement['run']);
        $this->assertNotSame($first['run'], $replacement['run']);
        $oldRow = $this->row($first['run']);
        $newRow = $this->row($replacement['run']);
        $this->assertSame('forfeit', $oldRow['status']);
        $this->assertSame('open', $this->row($fair['run'])['status']);
        $this->assertSame('open', $this->row($other['run'])['status']);
        $this->assertSame('open', $newRow['status']);
        $this->assertSame(1, (int) $newRow['is_bot']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $newRow['rng_secret']);
        $this->assertNotSame($oldRow['rng_secret'], $newRow['rng_secret']);
        $this->assertArrayNotHasKey('rng_secret', $replacement);
        $this->assertArrayNotHasKey('rng_counter', $replacement);
        $this->assertRejected('conflict', fn () => $this->runs->act(
            $this->userId, $first['run'], (int) $oldRow['version'], self::REQUEST, self::DEPOSIT
        ));
        $this->assertSame($oldRow, $this->row($first['run']));
    }

    // C13. Kills dropping the status or age filter, using an inclusive cutoff, or skipping the version bump.
    public function testIdleSweepForfeitsOnlyOpenRunsOlderThanSevenDays(): void
    {
        $idle = $this->runs->create($this->userId, 'classic', false);
        $recent = $this->runs->create($this->userId, 'fair', false);
        $boundary = $this->runs->create($this->otherUserId, 'classic', false);
        $other = $this->runs->create($this->otherUserId, 'fair', false);
        $now = time();
        $cutoff = $now - 7 * 86400;
        $this->setUpdatedAt($idle['run'], $cutoff - 1);
        $this->setUpdatedAt($recent['run'], $cutoff + 1);
        $this->setUpdatedAt($boundary['run'], $cutoff);

        $this->assertSame(1, $this->runs->expireIdle($now));
        $expired = $this->row($idle['run']);
        $this->assertSame('forfeit', $expired['status']);
        $this->assertSame($now, (int) $expired['finished_at']);
        $this->assertSame($idle['version'] + 1, (int) $expired['version']);
        foreach ([$recent, $boundary, $other] as $run) {
            $row = $this->row($run['run']);
            $this->assertSame('open', $row['status']);
            $this->assertSame($run['version'], (int) $row['version']);
            $this->assertNull($row['finished_at']);
        }
        $this->assertSame(0, $this->runs->expireIdle($now));
        foreach ([$idle['version'], (int) $expired['version']] as $version) {
            $this->assertRejected('conflict', fn () => $this->runs->act(
                $this->userId, $idle['run'], $version, self::REQUEST, self::DEPOSIT
            ));
        }
        $this->assertSame($expired, $this->row($idle['run']));
        $this->assertSame(0, $this->requestCount());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM streetdeal_scores')->fetchColumn());
    }

    // C13. Kills omitting the lazy sweep from run creation, sweeping on every creation, or never again.
    public function testRunCreationSweepsIdleRunsAcrossPlayersAtMostOncePerMinute(): void
    {
        $now = time();
        $runs = new RunModel($this->container, static function () use (&$now): int {
            return $now;
        });
        $idle = $runs->create($this->otherUserId, 'fair', false);
        $this->setUpdatedAt($idle['run'], $now - 8 * 86400);

        $runs->create($this->userId, 'classic', false);
        $now += 59;
        $runs->create($this->userId, 'fair', false);
        $this->assertSame('open', $this->row($idle['run'])['status']);

        $now += 1;
        $runs->create($this->userId, 'classic', false);
        $this->assertSame('forfeit', $this->row($idle['run'])['status']);
    }

    // C13. Kills writing anything on a leaderboard read.
    public function testReadingTopScoresChangesNoRuns(): void
    {
        $idle = $this->runs->create($this->userId, 'classic', false);
        $this->setUpdatedAt($idle['run'], time() - 8 * 86400);
        $disabled = $this->runs->create($this->otherUserId, 'classic', false);
        $this->pdo->prepare('UPDATE users SET is_active = ? WHERE id = ?')->execute([0, $this->otherUserId]);
        $this->container['db']->table('settings')->eq('option', 'streetdeal_sweep_at')->remove();

        $this->assertSame([], (new ScoreModel($this->container))->top('classic', 'city-1', 'humans'));
        $this->assertSame('open', $this->row($idle['run'])['status']);
        $this->assertSame('open', $this->row($disabled['run'])['status']);
        $this->assertFalse($this->container['db']->table('settings')->eq('option', 'streetdeal_sweep_at')->findOneColumn('value'));
    }

    // C6. Kills letting an unbounded string or an unknown key reach the run lookup.
    public function testLongIntentStringsAndUnknownKeysAreRejectedBeforeTheRunLookup(): void
    {
        $missing = str_repeat('0', 32);
        foreach ([
            ['t' => str_repeat('go', 5000)],
            ['t' => 'go', 'p' => str_repeat('x', 33)],
            ['t' => 'answer', 'v' => str_repeat('r', 1000)],
            ['t' => 'buy', 'g' => str_repeat('g', 33), 'n' => 1],
            [str_repeat('k', 33) => 1],
            ['t' => 'deposit', 'x' => 1],
        ] as $intent) {
            $this->assertRejected('bad_request', fn () => $this->runs->act($this->userId, $missing, 0, self::REQUEST, $intent));
        }
        $this->assertRejected('not_found', fn () => $this->runs->act(
            $this->userId, $missing, 0, self::REQUEST, ['t' => 'go', 'p' => str_repeat('x', 32)]
        ));
    }

    // D16. Kills starting a run for a player disabled after their request was authenticated.
    public function testCreateRejectsADisabledPlayerAfterTakingTheLock(): void
    {
        $this->pdo->prepare('UPDATE users SET is_active = ? WHERE id = ?')->execute([0, $this->userId]);

        $this->assertRejected('forbidden', fn () => $this->runs->create($this->userId, 'classic', false));
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM streetdeal_runs')->fetchColumn());
    }

    // C13. Kills treating a lost first-sweep race as an error.
    public function testLosingTheFirstSweepClaimSkipsTheSweep(): void
    {
        $this->sqliteOnly();
        $this->pdo->exec("CREATE TRIGGER streetdeal_claim_race BEFORE INSERT ON settings
            WHEN NEW.option = 'streetdeal_sweep_at' AND NOT EXISTS (SELECT 1 FROM settings WHERE option = 'streetdeal_sweep_at')
            BEGIN INSERT INTO settings (option, value) VALUES ('streetdeal_sweep_at', '1'); END");

        $this->assertFalse($this->runs->sweepIfDue());
    }

    // C13. Kills swallowing failures other than a lost claim race.
    public function testOtherSweepClaimFailuresPropagate(): void
    {
        $this->sqliteOnly();
        $this->pdo->exec("CREATE TRIGGER streetdeal_claim_broken BEFORE INSERT ON settings
            WHEN NEW.option = 'streetdeal_sweep_at' BEGIN SELECT * FROM streetdeal_missing_table; END");

        $this->expectException(PDOException::class);
        $this->runs->sweepIfDue();
    }

    // C9. Kills looking up a saved response before checking who owns the run.
    public function testOnlyTheOwnerCanActOrReplay(): void
    {
        $run = $this->runs->create($this->userId, 'classic', false);
        $this->runs->act($this->userId, $run['run'], $run['version'], self::REQUEST, self::DEPOSIT);
        $row = $this->row($run['run']);

        $this->assertRejected('not_found', fn () => $this->runs->act(
            $this->otherUserId, $run['run'], $run['version'], self::REQUEST, self::DEPOSIT
        ));
        $this->assertSame($row, $this->row($run['run']));
    }

    // C9/C13. Kills dropping the move cap, making it inclusive, or applying it before replay.
    public function testRunAcceptsTwoThousandMovesAndNoMore(): void
    {
        $run = $this->runs->create($this->userId, 'classic', true);
        for ($move = 1; $move <= 2000; $move++) {
            $version = $run['version'];
            $request = sprintf('%032x', $move);
            $intent = ['t' => $move % 2 ? 'deposit' : 'withdraw', 'n' => 1];
            $run = $this->runs->act($this->userId, $run['run'], $version, $request, $intent);
        }
        $this->assertSame(2000, $run['version']);
        $before = $this->row($run['run']);
        $this->assertSame($run, $this->runs->act($this->userId, $run['run'], $version, $request, $intent));
        $this->assertRejected('conflict', fn () => $this->runs->act(
            $this->userId, $run['run'], $run['version'], self::REQUEST, self::DEPOSIT
        ));
        $this->assertSame($before, $this->row($run['run']));
        $this->assertSame(2000, $this->requestCount());
    }

    // C9/C13. Kills pruning open receipts by their own age or by the run's updated_at alone.
    public function testSweepKeepsOpenReceiptsAndPrunesClosedReceiptsAfterOneDay(): void
    {
        $now = 1_800_000_000;
        $runs = new RunModel($this->container, function () use (&$now): int { return $now; });
        $open = $runs->create($this->userId, 'fair', false);
        $openMove = $runs->act($this->userId, $open['run'], $open['version'], self::REQUEST, self::DEPOSIT);
        $finished = $runs->create($this->userId, 'classic', false);
        $state = json_decode($this->row($finished['run'])['state'], true, flags: JSON_THROW_ON_ERROR);
        $state['day'] = 30;
        $state['pending'] = ['type' => 'coat', 'cost' => 400, 'capacity' => 20];
        $this->pdo->prepare('UPDATE streetdeal_runs SET state = ? WHERE id = ?')
            ->execute([json_encode($state, JSON_THROW_ON_ERROR), $finished['run']]);
        $intent = ['t' => 'answer', 'v' => 'no'];
        $lastMove = $runs->act($this->userId, $finished['run'], $finished['version'], self::REQUEST, $intent);
        $this->assertSame('finished', $lastMove['status']);
        $this->setUpdatedAt($finished['run'], $now - 100);

        $now += 86400;
        $runs->forfeitInactive();
        $this->assertSame(2, $this->requestCount());
        $this->assertSame($lastMove, $runs->act($this->userId, $finished['run'], $finished['version'], self::REQUEST, $intent));
        $now++;
        $runs->forfeitInactive();
        $this->assertSame(1, $this->requestCount());
        $this->assertSame($openMove, $runs->act($this->userId, $open['run'], $open['version'], self::REQUEST, self::DEPOSIT));
        $this->assertRejected('conflict', fn () => $runs->act(
            $this->userId, $finished['run'], $finished['version'], self::REQUEST, $intent
        ));
    }

    // C13. Kills checking idle age only at read time, before the conditional write.
    public function testActForfeitsARunThatExpiresBeforeTheWrite(): void
    {
        $now = 1_800_000_000;
        $runs = new RunModel($this->container, static fn (): int => $now);
        $run = $runs->create($this->userId, 'classic', false);
        $now += 7 * 86400;
        $before = $this->row($run['run']);
        $clockReads = 0;
        $runs = new RunModel($this->container, static function () use ($now, &$clockReads): int {
            return $now + min($clockReads++, 1);
        });

        $this->assertRejected('conflict', fn () => $runs->act(
            $this->userId, $run['run'], $run['version'], self::REQUEST, self::DEPOSIT
        ));
        $this->assertSame($before['state'], $this->row($run['run'])['state']);
        $this->assertSame('forfeit', $this->row($run['run'])['status']);
        $this->assertSame($now + 1, (int) $this->row($run['run'])['finished_at']);
        $this->assertSame(0, $this->requestCount());
    }

    // C13. Kills skipping idle expiry on state reads or returning the serialized open status.
    public function testStateReadForfeitsOnlyAfterTheIdleCutoff(): void
    {
        $now = 1_800_000_000;
        $runs = new RunModel($this->container, function () use (&$now): int { return $now; });
        $run = $runs->create($this->userId, 'classic', false);
        $now += 7 * 86400;
        $this->assertSame($run, $runs->getState($this->userId, $run['run']));
        $now++;
        $state = $runs->getState($this->userId, $run['run']);
        $this->assertSame('forfeit', $state['status']);
        $this->assertSame([], $state['legal']);
        $this->assertSame($run['version'] + 1, $state['version']);
        $this->assertSame($now, (int) $this->row($run['run'])['finished_at']);
    }

    // C9. Kills applying an exact retry twice or comparing the current version before replaying.
    public function testExactRetryReturnsOriginalResponseAfterASecondMove(): void
    {
        $run = $this->runs->create($this->userId, 'classic', false);
        $first = $this->runs->act($this->userId, $run['run'], $run['version'], self::REQUEST, self::DEPOSIT);
        $second = $this->runs->act($this->userId, $run['run'], $first['version'], self::OTHER_REQUEST, self::DEPOSIT);
        $row = $this->row($run['run']);

        $this->assertSame($run['cash'] - 100, $first['cash']);
        $this->assertSame($run['cash'] - 200, $second['cash']);
        $this->assertSame($first, $this->runs->act(
            $this->userId, $run['run'], $run['version'], self::REQUEST, ['n' => 100, 't' => 'deposit']
        ));
        $this->assertRejected('conflict', fn () => $this->runs->act(
            $this->userId, $run['run'], $run['version'], self::REQUEST, ['t' => 'deposit', 'n' => 101]
        ));
        $this->assertSame($row, $this->row($run['run']));
        $this->assertSame(2, $this->requestCount());
    }

    // C9. Kills incrementing the response version without persisting it or skipping the RNG counter write.
    public function testTravelPersistsTheEngineStateVersionAndCounter(): void
    {
        $run = $this->runs->create($this->userId, 'fair', false);
        $before = $this->row($run['run']);
        $expected = State::fromArray(json_decode($before['state'], true, flags: JSON_THROW_ON_ERROR));
        $rng = new HmacRng(hex2bin($before['rng_secret']), (int) $before['rng_counter']);
        $intent = $run['legal'][0];
        Engine::apply($expected, $intent, Pack::load('city'), $rng);

        $response = $this->runs->act($this->userId, $run['run'], $run['version'], self::REQUEST, $intent);
        $after = $this->row($run['run']);
        $this->assertGreaterThan((int) $before['rng_counter'], $rng->counter());
        $this->assertSame($rng->counter(), (int) $after['rng_counter']);
        $this->assertSame($run['version'] + 1, $response['version']);
        $this->assertSame($response['version'], (int) $after['version']);
        $this->assertSame($expected->toArray(), json_decode($after['state'], true, flags: JSON_THROW_ON_ERROR));
        $this->assertArrayNotHasKey('rng_secret', $response);
        $this->assertArrayNotHasKey('rng_counter', $response);
    }

    // C9. Kills dropping the initial stale version check.
    public function testStaleVersionDoesNotChangeTheRun(): void
    {
        $run = $this->runs->create($this->userId, 'classic', false);
        $this->runs->act($this->userId, $run['run'], $run['version'], self::REQUEST, self::DEPOSIT);
        $row = $this->row($run['run']);

        $this->assertRejected('conflict', fn () => $this->runs->act(
            $this->userId, $run['run'], $run['version'], self::OTHER_REQUEST, self::DEPOSIT
        ));
        $this->assertSame($row, $this->row($run['run']));
        $this->assertSame(1, $this->requestCount());
    }

    // C9. Kills dropping AND version = ? from the write despite the version check on read.
    public function testTwoActsThatReadTheSameVersionCannotBothSpend(): void
    {
        $run = $this->runs->create($this->userId, 'classic', false);
        $db = $this->container['db'];
        $interleavedDb = $this->createPartialMock(Database::class, [
            'getConnection', 'startTransaction', 'closeTransaction', 'cancelTransaction', 'closeConnection',
        ]);
        $interleavedDb->method('getConnection')->willReturn($this->pdo);
        $interleavedDb->method('closeTransaction')->willReturnCallback([$db, 'closeTransaction']);
        $interleavedDb->method('cancelTransaction')->willReturnCallback([$db, 'cancelTransaction']);
        $interleavedDb->expects($this->once())->method('startTransaction')->willReturnCallback(function () use ($db, $run) {
            $this->runs->act($this->userId, $run['run'], $run['version'], self::REQUEST, self::DEPOSIT);
            $db->startTransaction();
        });
        $interleaved = new RunModel(new Container(['db' => $interleavedDb]));

        $this->assertRejected('conflict', fn () => $interleaved->act(
            $this->userId, $run['run'], $run['version'], self::OTHER_REQUEST, ['t' => 'deposit', 'n' => 200]
        ));
        $row = $this->row($run['run']);
        $state = json_decode($row['state'], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($run['cash'] - 100, $state['cash']);
        $this->assertSame($run['version'] + 1, (int) $row['version']);
        $this->assertSame(1, $this->requestCount());
    }

    // C9. Kills relaxing the request ID pattern, including allowing a trailing newline.
    public function testInvalidRequestIdsDoNotChangeTheRun(): void
    {
        $run = $this->runs->create($this->userId, 'classic', false);
        $row = $this->row($run['run']);
        foreach (['', substr(self::REQUEST, 1), strtoupper(self::REQUEST), self::REQUEST."\n", str_repeat('g', 32)] as $id) {
            $this->assertRejected('bad_request', fn () => $this->runs->act(
                $this->userId, $run['run'], $run['version'], $id, self::DEPOSIT
            ));
        }
        $this->assertSame($row, $this->row($run['run']));
        $this->assertSame(0, $this->requestCount());
    }

    private function sqliteOnly(): void
    {
        if (DB_DRIVER !== 'sqlite') {
            $this->markTestSkipped('Uses SQLite triggers to force the race');
        }
    }

    private function assertRejected(string $code, callable $act): void
    {
        try {
            $act();
            $this->fail("Expected RunRejected($code)");
        } catch (RunRejected $e) {
            $this->assertSame($code, $e->getMessage());
        }
    }

    private function row(string $id): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM streetdeal_runs WHERE id = ?');
        $statement->execute([$id]);
        return $statement->fetch(PDO::FETCH_ASSOC);
    }

    private function setUpdatedAt(string $id, int $timestamp): void
    {
        $statement = $this->pdo->prepare('UPDATE streetdeal_runs SET updated_at = ? WHERE id = ?');
        $statement->execute([$timestamp, $id]);
    }

    private function requestCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM streetdeal_requests')->fetchColumn();
    }
}
