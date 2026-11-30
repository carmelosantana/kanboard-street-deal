<?php

declare(strict_types=1);

namespace Kanboard\Plugin\StreetDeal\Model;

use Kanboard\Core\Base;
use Kanboard\Plugin\LanParty\Model\ScoreRejected;
use PDO;
use PDOException;
use Throwable;

final class LanPartyMirror extends Base
{
    private const BACKFILL = 'streetdeal_lanparty_backfill';
    private const BATCH_SIZE = 500;

    public function mirror(string $runId): void
    {
        if (!isset($this->container['lanpartyScores'])) {
            return;
        }

        try {
            $statement = $this->db->getConnection()->prepare(
                'SELECT user_id, score, difficulty, ruleset, is_bot, finished_at FROM streetdeal_scores WHERE run_id = ?',
            );
            $statement->execute([$runId]);
            $score = $statement->fetch(PDO::FETCH_ASSOC);
            if ($score === false) {
                return;
            }

            $this->record($runId, $score);
        } catch (Throwable $e) {
            $this->logger->error('StreetDeal: LAN Party score mirror failed for run '.$runId.': '.$e->getMessage());
        }
    }

    public function backfill(): void
    {
        if (!isset($this->container['lanpartyScores'], $this->container['gameRegistry'])
            || $this->container['gameRegistry']->get('streetdeal') === null) {
            return;
        }

        $cursor = $this->db->table('settings')->eq('option', self::BACKFILL)->findOneColumn('value');
        if ($cursor === 'done') {
            return;
        }

        $where = '';
        $params = [];
        if ($cursor !== false && preg_match('/\A([0-9]+):([a-f0-9]{32})\z/', $cursor, $parts) === 1) {
            [, $finishedAt, $runId] = $parts;
            $where = ' WHERE (finished_at > ? OR (finished_at = ? AND run_id > ?))';
            $params = [(int) $finishedAt, (int) $finishedAt, $runId];
        }

        $pdo = $this->db->getConnection();
        $batch = $pdo->prepare('SELECT run_id, user_id, score, difficulty, ruleset, is_bot, finished_at FROM streetdeal_scores'
            .$where.' ORDER BY finished_at, run_id LIMIT '.(self::BATCH_SIZE + 1));
        $batch->execute($params);
        $scores = $batch->fetchAll(PDO::FETCH_ASSOC);
        $hasMore = count($scores) > self::BATCH_SIZE;
        $nextCursor = $cursor;
        foreach (array_slice($scores, 0, self::BATCH_SIZE) as $score) {
            $runId = $score['run_id'];
            try {
                $this->record($runId, $score);
            } catch (Throwable $e) {
                $this->logger->error('StreetDeal: LAN Party backfill failed for run '.$runId.': '.$e->getMessage());
                if (!$e instanceof ScoreRejected) {
                    $hasMore = true;
                    break;
                }
            }
            $nextCursor = $score['finished_at'].':'.$runId;
        }

        $nextCursor = $hasMore ? $nextCursor : 'done';
        if ($nextCursor !== $cursor) {
            $this->saveBackfillCursor($pdo, $cursor, $nextCursor);
        }
    }

    private function saveBackfillCursor(PDO $pdo, string|false $cursor, string $nextCursor): void
    {
        // Concurrent batches can replay the same run references. Only update the cursor we read.
        $changedOn = time();
        $changedBy = $this->userSession->getId();
        $option = $this->db->escapeIdentifier('option');
        $value = $this->db->escapeIdentifier('value');
        if ($cursor !== false) {
            $statement = $pdo->prepare("UPDATE settings SET $value = ?, changed_on = ?, changed_by = ? WHERE $option = ? AND $value = ?");
            $statement->execute([$nextCursor, $changedOn, $changedBy, self::BACKFILL, $cursor]);
        } else {
            $statement = $pdo->prepare("INSERT INTO settings ($value, changed_on, changed_by, $option) VALUES (?, ?, ?, ?)");
            try {
                $statement->execute([$nextCursor, $changedOn, $changedBy, self::BACKFILL]);
            } catch (PDOException $e) {
                if (!str_starts_with((string) $e->getCode(), '23') || !$this->configModel->exists(self::BACKFILL)) {
                    throw $e;
                }
            }
        }
        $this->memoryCache->remove('proxy:'.get_class($this->configModel).':getAll');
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
