<?php

declare(strict_types=1);

require_once 'tests/units/Base.php';

use Kanboard\Model\UserModel;
use Kanboard\Plugin\StreetDeal\Model\RunModel;
use Kanboard\Plugin\StreetDeal\Schema;
use Kanboard\Plugin\StreetDeal\Test\ReleasesConnection;
use KanboardTests\units\Base;
use Psr\Log\LoggerInterface;

final class LanPartyMirrorTest extends Base
{
    use ReleasesConnection;

    private const NOW = 1_800_000_000;
    private const REQUEST = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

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

    private function installRecorder(Closure $onRecord): void
    {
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
