<?php

declare(strict_types=1);

require_once 'tests/units/Base.php';

use Kanboard\Core\Http\Response;
use Kanboard\Core\Plugin\Loader;
use Kanboard\Model\UserModel;
use Kanboard\Plugin\LanParty\Model\ScoreRejected;
use Kanboard\Plugin\StreetDeal\Controller\StreetDealDeskController;
use Kanboard\Plugin\StreetDeal\Model\LanPartyMirror;
use Kanboard\Plugin\StreetDeal\Model\RunModel;
use Kanboard\Plugin\StreetDeal\Schema;
use Kanboard\Plugin\StreetDeal\Test\ReleasesConnection;
use KanboardTests\units\Base;
use Psr\Log\LoggerInterface;

final class LanPartyMirrorTest extends Base
{
    use ReleasesConnection { tearDown as private releaseConnection; }

    private const NOW = 1_800_000_000;
    private const REQUEST = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const BACKFILL = 'streetdeal_lanparty_backfill';

    private PDO $pdo;
    private RunModel $runs;
    private int $userId;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__.'/../../Schema/'.ucfirst(DB_DRIVER).'.php';
        $this->pdo = $this->container['db']->getConnection();
        Schema\version_1($this->pdo);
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

    // D9. Kills propagating or silently swallowing a hosting failure and rolling back the local score.
    public function testHostingFailureIsLoggedAndKeepsLocalScoreAndResponse(): void
    {
        $runId = $this->createLastMove();
        $this->installRecorder(static function (): void {
            throw new RuntimeException('Score host unavailable');
        });
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with($this->stringContains($runId));
        $this->container['logger'] = $logger;

        $response = $this->finish($runId);

        $this->assertSame('finished', $response['status']);
        $this->assertSame(15_000, $response['netWorth']);
        $this->assertSame($response['netWorth'], $this->localScore($runId));
        $this->assertSame($response, $this->finish($runId));
    }

    // D9. Kills dropping the Desk trigger, running it before rendering, ignoring the batch limit or timestamp tie-break,
    // filtering disabled users, losing score fields, or never setting and honoring done.
    public function testDeskBackfillsOneBatchPerLoadAndStopsWhenDone(): void
    {
        $users = new UserModel($this->container);
        $disabledId = $users->create(['username' => 'disabled', 'is_active' => 0]);
        $this->assertSame(0, (int) $users->getById($disabledId)['is_active']);
        for ($index = 502; $index >= 1; --$index) {
            // Run 1 is newest, and the batch boundary splits runs with the same timestamp.
            $this->seedScore($index, $index === 1 ? self::NOW + 1 : self::NOW, $index === 2 ? $disabledId : $this->userId);
        }
        $this->pdo->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);

        $rendered = 0;
        $calls = [];
        $this->installRecorder(function (...$args) use (&$calls, &$rendered): void {
            $this->assertGreaterThan(0, $rendered);
            $calls[] = $args;
        });
        (new Loader($this->container))->initializePlugin('StreetDeal');
        $this->container['userSession']->initialize($this->container['userModel']->getById($this->userId));
        $response = $this->createMock(Response::class);
        $response->expects($this->exactly(3))->method('html')->willReturnCallback(static function () use (&$rendered): void {
            ++$rendered;
        });
        $this->container['response'] = $response;
        $desk = new StreetDealDeskController($this->container);

        $desk->index();

        $this->assertCount(500, $calls);
        $this->assertSame(array_map(self::runRef(...), range(2, 501)), array_column(array_column($calls, 3), 'run_ref'));
        $this->assertSame(['streetdeal', $disabledId, 2, [
            'mode' => 'fair',
            'season' => 'city-1',
            'run_ref' => self::runRef(2),
            'bots' => true,
            'finished_at' => self::NOW,
        ]], $calls[0]);
        $this->assertNotContains($this->backfillState(), ['', 'done']);

        $desk->index();

        $this->assertCount(502, $calls);
        $this->assertSame(self::runRef(502), $calls[500][3]['run_ref']);
        $this->assertSame(['streetdeal', $this->userId, 1, [
            'mode' => 'fair',
            'season' => 'city-1',
            'run_ref' => self::runRef(1),
            'bots' => false,
            'finished_at' => self::NOW + 1,
        ]], $calls[501]);
        $this->assertSame('done', $this->backfillState());

        $desk->index();

        $this->assertCount(502, $calls);
    }

    public static function backfillFailures(): array
    {
        return ['permanent rejection' => [true], 'transient failure' => [false]];
    }

    // D9. Kills retrying a permanent rejection or advancing the cursor past a transient failure.
    /** @dataProvider backfillFailures */
    public function testBackfillHandlesRecordFailure(bool $permanent): void
    {
        if ($permanent && !class_exists(ScoreRejected::class)) {
            $this->markTestSkipped('LAN Party ScoreRejected is unavailable.');
        }
        foreach (range(1, 3) as $index) {
            $this->seedScore($index, self::NOW, $this->userId);
        }

        $fail = true;
        $calls = [];
        $this->installRecorder(static function (string $game, int $userId, int $score, array $opts) use (&$calls, &$fail, $permanent): void {
            $calls[] = $opts['run_ref'];
            if ($score === 2 && $fail) {
                if ($permanent) {
                    throw new ScoreRejected('bad_request', 'Unknown user.');
                }
                throw new RuntimeException('Score host unavailable');
            }
        });
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with($this->logicalAnd(
            $this->stringContains(substr(self::runRef(2), 3)),
            $this->stringContains($permanent ? 'Unknown user.' : 'Score host unavailable'),
        ));
        $this->container['logger'] = $logger;
        $mirror = new LanPartyMirror($this->container);

        $mirror->backfill();

        if ($permanent) {
            $this->assertSame(array_map(self::runRef(...), [1, 2, 3]), $calls);
            $this->assertSame('done', $this->backfillState());

            $mirror->backfill();

            $this->assertCount(3, $calls);
            return;
        }
        $this->assertSame([self::runRef(1), self::runRef(2)], $calls);
        $this->assertSame(self::NOW.':'.substr(self::runRef(1), 3), $this->backfillState());

        $fail = false;
        $mirror->backfill();

        $this->assertSame(array_map(self::runRef(...), [1, 2, 2, 3]), $calls);
        $this->assertSame('done', $this->backfillState());
    }

    public static function malformedCursors(): array
    {
        $lastRun = substr(self::runRef(2), 3);
        return [
            'missing separator' => [(string) (self::NOW + 1)],
            'invalid timestamp' => [(self::NOW + 1).'oops:'.$lastRun],
            'invalid run id' => [self::NOW.':invalid'],
        ];
    }

    // D9. Kills accepting a malformed cursor and skipping historical scores.
    /** @dataProvider malformedCursors */
    public function testBackfillRestartsAfterMalformedCursor(string $cursor): void
    {
        $this->seedScore(1, self::NOW, $this->userId);
        $this->seedScore(2, self::NOW, $this->userId);
        $this->container['configModel']->save([self::BACKFILL => $cursor]);
        $calls = [];
        $this->installRecorder(static function (string $game, int $userId, int $score, array $opts) use (&$calls): void {
            $calls[] = $opts['run_ref'];
        });

        (new LanPartyMirror($this->container))->backfill();

        $this->assertSame([self::runRef(1), self::runRef(2)], $calls);
        $this->assertSame('done', $this->backfillState());
    }

    // D9. Kills marking older scores done before a host is installed.
    public function testBackfillDoesNotSetACursorWithoutAHost(): void
    {
        $this->seedScore(1, self::NOW, $this->userId);

        (new LanPartyMirror($this->container))->backfill();

        $this->assertSame('', $this->backfillState());
    }

    public static function unavailableRegistries(): array
    {
        return ['missing registry' => [false], 'unknown game' => [true]];
    }

    // D9. Kills calling record or marking the backfill done before Street Deal is registered.
    /** @dataProvider unavailableRegistries */
    public function testBackfillWaitsForGameRegistration(bool $hasRegistry): void
    {
        $this->seedScore(1, self::NOW, $this->userId);
        $calls = [];
        $this->installRecorder(static function (string $game, int $userId, int $score, array $opts) use (&$calls): void {
            $calls[] = $opts['run_ref'];
        });
        if ($hasRegistry) {
            $this->installRegistry(false);
        } else {
            unset($this->container['gameRegistry']);
        }
        $mirror = new LanPartyMirror($this->container);

        $mirror->backfill();

        $this->assertSame([], $calls);
        $this->assertFalse($this->container['configModel']->exists(self::BACKFILL));

        $this->installRegistry();
        $mirror->backfill();

        $this->assertSame([self::runRef(1)], $calls);
        $this->assertSame('done', $this->backfillState());
    }

    // D9. Kills replacing a cursor advanced by another request with this request's older progress.
    public function testBackfillKeepsConcurrentCompletion(): void
    {
        foreach (range(1, 2) as $index) {
            $this->seedScore($index, self::NOW, $this->userId);
        }
        $this->installRecorder(function (string $game, int $userId, int $score): void {
            if ($score === 2) {
                $this->container['configModel']->save([self::BACKFILL => 'done']);
                throw new RuntimeException('Score host unavailable');
            }
        });
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with($this->stringContains('Score host unavailable'));
        $this->container['logger'] = $logger;

        (new LanPartyMirror($this->container))->backfill();

        $this->assertSame('done', $this->backfillState());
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

    private function backfillState(): string
    {
        return $this->container['configModel']->getOption(self::BACKFILL);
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
