<?php

declare(strict_types=1);

require_once 'tests/units/Base.php';

use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Model\UserModel;
use Kanboard\Plugin\LanParty\Model\ScoreRejected;
use Kanboard\Plugin\StreetDeal\Model\LanPartyMirror;
use Kanboard\Plugin\StreetDeal\Model\RunModel;
use Kanboard\Plugin\StreetDeal\Test\ReleasesConnection;
use KanboardTests\units\Base;
use Psr\Log\LoggerInterface;

final class LanPartyMirrorTest extends Base
{
    use ReleasesConnection { tearDown as private releaseConnection; }

    private const NOW = 1_800_000_000;
    private const REQUEST = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private PDO $pdo;
    private RunModel $runs;
    private int $userId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pdo = $this->container['db']->getConnection();
        (new SchemaHandler($this->container))->loadSchema('StreetDeal');
        $this->userId = (new UserModel($this->container))->create(['username' => 'player']);
        $this->runs = new RunModel($this->container, static fn (): int => self::NOW);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->pdo->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, false);
        }
        $this->releaseConnection();
    }

    // D9. Kills mirroring before commit, dropping bots, passing numeric strings, or mirroring a replay.
    public function testMirrorsFinishedRunOnceAfterCommit(): void
    {
        $calls = [];
        $this->installRecorder(function (...$args) use (&$calls): void {
            $calls[] = [$this->pdo->inTransaction(), $args];
        });
        $runId = $this->createLastMove(isBot: true);
        $this->pdo->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);

        $response = $this->finish($runId);
        $this->assertSame('finished', $response['status']);
        $this->assertSame($response, $this->finish($runId));
        $this->assertSame([[false, ['streetdeal', $this->userId, $this->localScore($runId), [
            'mode' => 'fair',
            'season' => 'city-1',
            'run_ref' => 'sd-'.$runId,
            'bots' => true,
            'finished_at' => self::NOW,
        ]]]], $calls);
    }

    // D9. Kills clamping a finished score to zero or dropping a run that finishes in debt.
    public function testMirrorsFinishedRunInDebtWithoutLoggingAnError(): void
    {
        $scores = [];
        $this->installRecorder(static function (string $game, int $userId, int $score) use (&$scores): void {
            $scores[] = $score;
        });
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('error');
        $this->container['logger'] = $logger;
        $runId = $this->createLastMove(debt: 20_000);

        $response = $this->finish($runId);

        $this->assertSame('finished', $response['status']);
        $score = $this->localScore($runId);
        $this->assertLessThan(0, $score);
        $this->assertSame([$score], $scores);
    }

    // D9. Kills requiring LanParty to finish and store a run.
    public function testFinishesWithoutScoreHosting(): void
    {
        $runId = $this->createLastMove();
        $response = $this->finish($runId);

        $this->assertSame('finished', $response['status']);
        $this->assertSame($response['netWorth'], $this->localScore($runId));
    }

    // D9. Kills losing a committed score after a transient live mirror failure.
    public function testFailedLiveMirrorCanBeCopiedLater(): void
    {
        $runId = $this->createLastMove();
        $calls = [];
        $this->installRecorder(static function (string $game, int $userId, int $score, array $opts) use (&$calls): void {
            $calls[] = $opts['run_ref'];
            if (count($calls) === 1) {
                throw new RuntimeException('Score host unavailable');
            }
        });
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with($this->stringContains($runId));
        $this->container['logger'] = $logger;

        $response = $this->finish($runId);
        $this->assertSame('finished', $response['status']);
        $this->assertSame(15_000, $this->localScore($runId));
        $this->assertSame($response, $this->finish($runId));
        $this->assertSame(['sd-'.$runId], $calls);
        $this->assertSame([null, null], $this->claimState($runId));

        $mirror = new LanPartyMirror($this->container);
        $this->assertSame(['copied' => 1, 'skipped' => 0, 'left' => 0], $mirror->backfill());
        $this->assertSame(['copied' => 0, 'skipped' => 0, 'left' => 0], $mirror->backfill());
        $mirror->mirror($runId);
        $this->assertSame(['sd-'.$runId, 'sd-'.$runId], $calls);
        $this->assertSame(['done', null], $this->claimState($runId));
    }

    public static function failureKinds(): array
    {
        return ['transient failure' => [false], 'rejected score' => [true]];
    }

    // D9. Kills marking a failed row done, retrying permanent refusals, or continuing after a transient failure.
    /** @dataProvider failureKinds */
    public function testBackfillHandlesRecordFailures(bool $rejected): void
    {
        if ($rejected && !class_exists(ScoreRejected::class)) {
            $this->markTestSkipped('LAN Party ScoreRejected is unavailable.');
        }
        foreach ([1, 2, 3] as $index) {
            $this->seedScore($index, self::NOW, $this->userId);
        }
        $calls = [];
        $this->installRecorder(static function (string $game, int $userId, int $score, array $opts) use (&$calls, $rejected): void {
            $calls[] = $opts['run_ref'];
            if ($score === 2 && count($calls) === 2) {
                throw $rejected ? new ScoreRejected('bad_request', 'invalid score') : new RuntimeException('Score host unavailable');
            }
        });
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with($this->stringContains(substr(self::runRef(2), 3)));
        $this->container['logger'] = $logger;

        $mirror = new LanPartyMirror($this->container);
        $result = $mirror->backfill();
        $this->assertSame(
            $rejected ? ['copied' => 2, 'skipped' => 1, 'left' => 0] : ['copied' => 1, 'skipped' => 0, 'left' => 2],
            $result,
        );
        $this->assertSame($rejected ? [self::runRef(1), self::runRef(2), self::runRef(3)] : [self::runRef(1), self::runRef(2)], $calls);
        $this->assertSame(['done', null], $this->claimState(substr(self::runRef(1), 3)));
        $this->assertSame([$rejected ? 'refused' : null, null], $this->claimState(substr(self::runRef(2), 3)));

        $mirror->backfill();
        $this->assertSame(
            $rejected ? [self::runRef(1), self::runRef(2), self::runRef(3)] : [self::runRef(1), self::runRef(2), self::runRef(2), self::runRef(3)],
            $calls,
        );
    }

    // D9. Kills treating live refusals as transient and retrying them in backfill.
    public function testLiveRejectionIsNotRetried(): void
    {
        if (!class_exists(ScoreRejected::class)) {
            $this->markTestSkipped('LAN Party ScoreRejected is unavailable.');
        }
        $runId = $this->createLastMove();
        $calls = 0;
        $this->installRecorder(static function () use (&$calls): void {
            ++$calls;
            throw new ScoreRejected('bad_request', 'invalid score');
        });
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with($this->stringContains($runId));
        $this->container['logger'] = $logger;

        $this->assertSame('finished', $this->finish($runId)['status']);
        $this->assertSame(['refused', null], $this->claimState($runId));
        (new LanPartyMirror($this->container))->backfill();
        $this->assertSame(1, $calls);
    }

    // D9. Kills processing fresh claims or failing to reclaim abandoned ones.
    public function testBackfillSkipsFreshClaimsAndRecoversStaleClaims(): void
    {
        foreach ([1 => time(), 2 => time() - 601] as $index => $claimedAt) {
            $this->seedScore($index, self::NOW, $this->userId);
            $this->pdo->prepare("UPDATE streetdeal_scores SET lanparty_state = 'claimed', lanparty_claimed_at = ? WHERE run_id = ?")
                ->execute([$claimedAt, substr(self::runRef($index), 3)]);
        }
        $calls = [];
        $this->installRecorder(static function (string $game, int $userId, int $score, array $opts) use (&$calls): void {
            $calls[] = $opts['run_ref'];
        });
        (new LanPartyMirror($this->container))->backfill();

        $this->assertSame([self::runRef(2)], $calls);
        $this->assertSame('claimed', $this->claimState(substr(self::runRef(1), 3))[0]);
        $this->assertSame(['done', null], $this->claimState(substr(self::runRef(2), 3)));
    }

    // D9. Kills claiming after record() or recording after losing an atomic claim.
    public function testOverlappingBatchesDoNotRecordTheSameRows(): void
    {
        foreach ([1, 2] as $index) {
            $this->seedScore($index, self::NOW, $this->userId);
        }
        $mirror = new LanPartyMirror($this->container);
        $calls = [];
        $this->installRecorder(static function (string $game, int $userId, int $score, array $opts) use (&$calls, $mirror): void {
            $calls[] = $opts['run_ref'];
            if (count($calls) === 1) {
                $mirror->backfill();
            }
        });
        $mirror->backfill();

        $this->assertSame([self::runRef(1), self::runRef(2)], $calls);
    }

    public static function unavailableRegistries(): array
    {
        return ['missing host' => [null], 'missing registry' => [false], 'unknown game' => [true]];
    }

    // D9. Kills calling record or changing state before Street Deal is registered.
    /** @dataProvider unavailableRegistries */
    public function testBackfillWaitsForGameRegistration(?bool $hasRegistry): void
    {
        $this->seedScore(1, self::NOW, $this->userId);
        $calls = [];
        $record = static function (string $game, int $userId, int $score, array $opts) use (&$calls): void {
            $calls[] = $opts['run_ref'];
        };
        if ($hasRegistry !== null) {
            $this->installRecorder($record);
            if ($hasRegistry) {
                $this->installRegistry(false);
            } else {
                unset($this->container['gameRegistry']);
            }
        }
        $mirror = new LanPartyMirror($this->container);

        $mirror->backfill();

        $this->assertSame([], $calls);
        $this->assertSame([null, null], $this->claimState(substr(self::runRef(1), 3)));

        if ($hasRegistry === null) {
            $this->installRecorder($record);
        } else {
            $this->installRegistry();
        }
        $mirror->backfill();

        $this->assertSame([self::runRef(1)], $calls);
        $this->assertSame(['done', null], $this->claimState(substr(self::runRef(1), 3)));
    }

    private function seedScore(int $index, int $finishedAt, int $userId): void
    {
        $this->pdo->prepare('INSERT INTO streetdeal_scores
            (run_id, user_id, name, difficulty, ruleset, score, day, finished_at, is_bot, is_admin)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([substr(self::runRef($index), 3), $userId, 'player', 'fair', 'city-1', $index, 30, $finishedAt, (int) ($index === 2), 0]);
    }

    private static function runRef(int $index): string
    {
        return sprintf('sd-%032x', $index);
    }

    private function claimState(string $runId): array
    {
        $statement = $this->pdo->prepare('SELECT lanparty_state, lanparty_claimed_at FROM streetdeal_scores WHERE run_id = ?');
        $statement->execute([$runId]);

        return $statement->fetch(PDO::FETCH_NUM);
    }

    private function installRecorder(Closure $onRecord): void
    {
        $this->installRegistry();
        $this->container['lanpartyScores'] = new class ($onRecord) {
            public function __construct(private readonly Closure $onRecord)
            {
            }

            public function record(string $game, int $userId, int $score, array $opts): void
            {
                ($this->onRecord)($game, $userId, $score, $opts);
            }
        };
    }

    private function installRegistry(bool $registered = true): void
    {
        $this->container['gameRegistry'] = new class ($registered) {
            public function __construct(private readonly bool $registered)
            {
            }

            public function get(string $slug): ?array
            {
                return $this->registered && $slug === 'streetdeal' ? ['slug' => $slug] : null;
            }
        };
    }

    private function createLastMove(bool $isBot = false, int $debt = 0): string
    {
        $runId = $this->runs->create($this->userId, 'fair', $isBot)['run'];
        $statement = $this->pdo->prepare('SELECT state FROM streetdeal_runs WHERE id = ?');
        $statement->execute([$runId]);
        $state = json_decode($statement->fetchColumn(), true, flags: JSON_THROW_ON_ERROR);
        $state['day'] = 30;
        $state['cash'] = 15_000;
        $state['debt'] = $debt;
        $state['pending'] = ['type' => 'coat', 'cost' => 400, 'capacity' => 20];
        $this->pdo->prepare('UPDATE streetdeal_runs SET state = ? WHERE id = ?')
            ->execute([json_encode($state, JSON_THROW_ON_ERROR), $runId]);

        return $runId;
    }

    private function finish(string $runId): array
    {
        return $this->runs->act($this->userId, $runId, 0, self::REQUEST, ['t' => 'answer', 'v' => 'no']);
    }

    private function localScore(string $runId): int
    {
        $statement = $this->pdo->prepare('SELECT score FROM streetdeal_scores WHERE run_id = ?');
        $statement->execute([$runId]);
        $score = $statement->fetchColumn();
        $this->assertNotFalse($score);

        return (int) $score;
    }
}
