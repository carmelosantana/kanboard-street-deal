<?php

namespace Kanboard\Plugin\StreetDeal;

use Kanboard\Core\Plugin\Base;
use Kanboard\Plugin\StreetDeal\Api\StreetDealProcedure;
use Kanboard\Plugin\StreetDeal\Model\AgentFilter;
use Kanboard\Plugin\StreetDeal\Model\ForfeitingUserModel;
use Kanboard\Plugin\StreetDeal\Model\RateLimiter;

class Plugin extends Base
{
    public function initialize(): void
    {
        // Kanboard's plugin loader migrates Schema/ before calling initialize().
        $this->container['streetDealRateLimiter'] = static fn ($container) => new RateLimiter($container);
        $this->container['streetDealAgentFilter'] = static fn ($container) => new AgentFilter($container);
        // D16. Kanboard fires no event on disable, so wrap the user model to forfeit open runs at once.
        if (!isset($this->container['streetDealForfeitsOnDisable'])) {
            $this->container['streetDealForfeitsOnDisable'] = true;
            $this->container->extend('userModel', static fn ($users, $container) => new ForfeitingUserModel($container));
        }
        if (isset($this->container['api'])) {
            $this->api->getProcedureHandler()->withObject(new StreetDealProcedure($this->container));
        }
        $this->template->hook->attach('template:header:dropdown', 'StreetDeal:header/dropdown');
        $this->template->hook->attach('template:dashboard:sidebar', 'StreetDeal:dashboard/sidebar');

        $this->route
            ->addRoute('street-deal', 'DeskController', 'index', 'StreetDeal')
            ->addRoute('street-deal/run/new', 'RunController', 'create', 'StreetDeal')
            ->addRoute('street-deal/run/state', 'RunController', 'state', 'StreetDeal')
            ->addRoute('street-deal/run/act', 'RunController', 'act', 'StreetDeal')
            ->addRoute('street-deal/scores', 'ScoreController', 'board', 'StreetDeal');
    }

    public function getPluginName(): string
    {
        return 'StreetDeal';
    }

    public function getPluginDescription(): string
    {
        return 'A 30-day street trading game for Kanboard.';
    }

    public function getPluginVersion(): string
    {
        return '1.0.1';
    }

    public function getPluginAuthor(): string
    {
        return 'Carmelo Santana';
    }

    public function getPluginLicense(): string
    {
        return 'MIT';
    }

    public function getPluginHomepage(): string
    {
        return 'https://github.com/carmelosantana/kanboard-street-deal';
    }

    public function getCompatibleVersion(): string
    {
        return '>=1.2.47';
    }
}
