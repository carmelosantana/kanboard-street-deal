<?php

declare(strict_types=1);

namespace Kanboard\Plugin\StreetDeal\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Plugin\StreetDeal\Engine\Pack;
use Kanboard\Plugin\StreetDeal\Model\RunRejected;
use Kanboard\Plugin\StreetDeal\Model\ScoreModel;

final class StreetDealScoreController extends BaseController
{
    use JsonErrors;

    public function board(): void
    {
        try {
            $userId = $this->userId();
            if ($this->request->getMethod() !== 'GET') {
                throw new RunRejected('bad_request');
            }

            $difficulty = $this->difficulty($this->request->getStringParam('difficulty'));
            $list = $this->request->getStringParam('list');
            $currentSeason = Pack::load('city')->ruleset;
            $season = $this->request->getStringParam('season', $currentSeason);
            if (!in_array($list, ['humans', 'bots'], true) || !is_string($season)
                || preg_match('/\A[a-z0-9][a-z0-9-]{0,31}\z/', $season) !== 1
            ) {
                throw new RunRejected('bad_request');
            }

            $scores = new ScoreModel($this->container);
            $this->response->withSecurityHeaders()->withHeader('Cache-Control', 'no-store')->json([
                'rows' => $scores->top($difficulty, $season, $list),
                'seasons' => $scores->seasons(),
                'current_season' => $currentSeason,
                'best' => $scores->best($userId, $difficulty, $season, $list),
            ]);
        } catch (RunRejected $e) {
            $this->rejected($e, 'street-deal/scores');
        }
    }
}
