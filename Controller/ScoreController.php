<?php

declare(strict_types=1);

namespace Kanboard\Plugin\StreetDeal\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Plugin\StreetDeal\Engine\Pack;
use Kanboard\Plugin\StreetDeal\Model\RunRejected;
use Kanboard\Plugin\StreetDeal\Model\ScoreModel;

final class ScoreController extends BaseController
{
    use JsonErrors;

    public function board(): void
    {
        try {
            $this->userId();
            if ($this->request->getMethod() !== 'GET') {
                throw new RunRejected('bad_request');
            }

            $difficulty = $this->difficulty($this->request->getStringParam('difficulty'));
            $list = $this->request->getStringParam('list');
            $season = $this->request->getStringParam('season', Pack::load('city')->ruleset);
            if (!in_array($list, ['humans', 'bots'], true) || !is_string($season)
                || preg_match('/\A[a-z0-9][a-z0-9-]{0,31}\z/', $season) !== 1
            ) {
                throw new RunRejected('bad_request');
            }

            $rows = (new ScoreModel($this->container))->top($difficulty, $season, $list);
            $this->response->withSecurityHeaders()->json(['rows' => $rows]);
        } catch (RunRejected $e) {
            $this->rejected($e);
        }
    }
}
