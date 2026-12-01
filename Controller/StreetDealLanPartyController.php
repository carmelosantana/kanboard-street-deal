<?php

declare(strict_types=1);

namespace Kanboard\Plugin\StreetDeal\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\StreetDeal\Model\LanPartyMirror;

final class StreetDealLanPartyController extends BaseController
{
    public function backfill(): void
    {
        if (!$this->userSession->isAdmin() || !$this->request->isPost()) {
            throw new AccessForbiddenException();
        }
        $this->checkReusableCSRFParam();

        $result = (new LanPartyMirror($this->container))->backfill();
        $this->flash->success(t(
            'Copied %d scores to LAN Party; %d skipped; %d left.',
            $result['copied'],
            $result['skipped'],
            $result['left'],
        ));
        $this->response->redirect($this->helper->url->to('StreetDealDeskController', 'index', ['plugin' => 'StreetDeal']));
    }
}
