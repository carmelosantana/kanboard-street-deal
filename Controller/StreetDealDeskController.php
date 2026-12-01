<?php

declare(strict_types=1);

namespace Kanboard\Plugin\StreetDeal\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\StreetDeal\Engine\Pack;
use Kanboard\Plugin\StreetDeal\Model\LanPartyMirror;

final class StreetDealDeskController extends BaseController
{
    public function index(): void
    {
        if ($this->userSession->getId() <= 0) {
            throw new AccessForbiddenException();
        }

        // Some Kanboard hosts only map .js to a JavaScript MIME type.
        if ($this->request->getMethod() === 'GET' && $this->request->getStringParam('asset') === 'view') {
            $this->response->js(file_get_contents(__DIR__.'/../Assets/js/view.mjs'));
            return;
        }

        $pack = Pack::load('city');
        $this->response->html($this->helper->layout->app('StreetDeal:desk/index', [
            'title' => 'Street Deal',
            'lanPartyPending' => $this->userSession->isAdmin() ? (new LanPartyMirror($this->container))->pendingCount() : 0,
            'csrfToken' => $this->token->getReusableCSRFToken(),
            'city' => [
                'days' => $pack->days,
                'currency' => $pack->currency,
                'goods' => $pack->goods,
                'places' => $pack->places,
                'home' => $pack->home,
                'debtRate' => $pack->debtRate,
            ],
        ]));
    }
}
