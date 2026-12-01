<?php

declare(strict_types=1);

namespace Kanboard\Plugin\StreetDeal\Model;

use Kanboard\Core\Base;
use Kanboard\Plugin\LanParty\Model\ScoreRejected;
use PDO;
use PDOStatement;
use Throwable;

final class LanPartyMirror extends Base
{
    private const BATCH_SIZE = 100;
    private const CLAIM_TTL = 600;
    private const PENDING = "(lanparty_state IS NULL OR (lanparty_state = 'claimed' AND lanparty_claimed_at < ?))";
    private const SCORE_FIELDS = 'run_id, user_id, score, difficulty, ruleset, is_bot, finished_at';

    public function mirror(string $runId): void
    {
        try {
            if (!$this->isRegistered()) {
                return;
            }

            $score = $this->query('SELECT '.self::SCORE_FIELDS.' FROM streetdeal_scores WHERE run_id = ?', [$runId])
                ->fetch(PDO::FETCH_ASSOC);
            if ($score !== false) {
                $this->copyScore($score);
            }
        } catch (Throwable $e) {
            $this->logFailure($runId, $e);
        }
    }

    public function pendingCount(): int
    {
        return $this->isRegistered() ? $this->countPending() : 0;
    }

    /** @return array{copied: int, skipped: int, left: int} */
    public function backfill(): array
    {
        $result = ['copied' => 0, 'skipped' => 0, 'left' => 0];
        if (!$this->isRegistered()) {
            return $result;
        }

        $scores = $this->query(
            'SELECT '.self::SCORE_FIELDS.' FROM streetdeal_scores WHERE '.self::PENDING
            .' ORDER BY finished_at, run_id LIMIT '.self::BATCH_SIZE,
            [time() - self::CLAIM_TTL],
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($scores as $score) {
            $state = $this->copyScore($score);
            if ($state === null) {
                break;
            }
            ++$result[$state === 'done' ? 'copied' : 'skipped'];
        }
        $result['left'] = $this->countPending();

        return $result;
    }

    private function isRegistered(): bool
    {
        return isset($this->container['lanpartyScores'], $this->container['gameRegistry'])
            && $this->container['gameRegistry']->get('streetdeal') !== null;
    }

    private function countPending(): int
    {
        return (int) $this->query(
            'SELECT COUNT(*) FROM streetdeal_scores WHERE '.self::PENDING,
            [time() - self::CLAIM_TTL],
        )->fetchColumn();
    }

    private function copyScore(array $score): ?string
    {
        $runId = $score['run_id'];
        $now = time();
        $claim = $this->query(
            "UPDATE streetdeal_scores SET lanparty_state = 'claimed', lanparty_claimed_at = ?
             WHERE run_id = ? AND ".self::PENDING,
            [$now, $runId, $now - self::CLAIM_TTL],
        );
        if ($claim->rowCount() !== 1) {
            return 'skipped';
        }

        $error = null;
        try {
            // The score service starts its own transaction. The claim is already committed.
            $this->record($runId, $score);
            $state = 'done';
        } catch (Throwable $e) {
            $error = $e;
            $state = $e instanceof ScoreRejected ? 'refused' : null;
        }

        // A worker resuming after its claim expired must leave a newer claim alone.
        $this->query(
            "UPDATE streetdeal_scores SET lanparty_state = ?, lanparty_claimed_at = NULL
             WHERE run_id = ? AND lanparty_state = 'claimed' AND lanparty_claimed_at = ?",
            [$state, $runId, $now],
        );
        if ($error !== null) {
            $this->logFailure($runId, $error);
        }

        return $state;
    }

    private function query(string $sql, array $params): PDOStatement
    {
        $statement = $this->db->getConnection()->prepare($sql);
        $statement->execute($params);

        return $statement;
    }

    private function logFailure(string $runId, Throwable $error): void
    {
        $this->logger->error('StreetDeal: LAN Party score mirror failed for run '.$runId.': '.$error->getMessage());
    }

    private function record(string $runId, array $score): void
    {
        $this->container['lanpartyScores']->record('streetdeal', (int) $score['user_id'], (int) $score['score'], [
            'mode' => $score['difficulty'],
            'season' => $score['ruleset'],
            'run_ref' => 'sd-'.$runId,
            'bots' => (bool) $score['is_bot'],
            'finished_at' => (int) $score['finished_at'],
        ]);
    }
}
