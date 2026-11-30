<?php

declare(strict_types=1);

namespace Kanboard\Plugin\StreetDeal\Model;

use Kanboard\Core\Base;
use PDO;
use Throwable;

final class LanPartyMirror extends Base
{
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

            $this->container['lanpartyScores']->record('streetdeal', (int) $score['user_id'], (int) $score['score'], [
                'mode' => $score['difficulty'],
                'season' => $score['ruleset'],
                'run_ref' => 'sd-'.$runId,
                'bots' => (bool) $score['is_bot'],
                'finished_at' => (int) $score['finished_at'],
            ]);
        } catch (Throwable $e) {
            $this->logger->error('StreetDeal: LAN Party score mirror failed for run '.$runId.': '.$e->getMessage());
        }
    }
}
