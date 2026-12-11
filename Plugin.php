<?php

namespace Kanboard\Plugin\StreetDeal;

use Kanboard\Core\Plugin\Base;
use Kanboard\Model\UserModel;
use Kanboard\Plugin\StreetDeal\Api\StreetDealProcedure;
use Kanboard\Plugin\StreetDeal\Model\AgentFilter;
use Kanboard\Plugin\StreetDeal\Model\ForfeitingUserModel;
use Kanboard\Plugin\StreetDeal\Model\RateLimiter;
use Pimple\Exception\FrozenServiceException;

class Plugin extends Base
{
    public function initialize(): void
    {
        // Kanboard's plugin loader migrates Schema/ before calling initialize().
        $this->container['streetDealRateLimiter'] = static fn ($container) => new RateLimiter($container);
        $this->container['streetDealAgentFilter'] = static fn ($container) => new AgentFilter($container);
        $this->registerLanPartyGame();
        // D16. Kanboard fires no event on disable, so swap the stock user model for one that forfeits open runs
        // at once. Another plugin's user model, or one already resolved, is kept; the lazy sweep still covers it.
        if (!isset($this->container['streetDealForfeitsOnDisable'])) {
            $this->container['streetDealForfeitsOnDisable'] = true;
            try {
                $this->container->extend('userModel', static fn ($users, $container) => get_class($users) === UserModel::class
                    ? new ForfeitingUserModel($container)
                    : $users);
            } catch (FrozenServiceException) {
            }
        }
        if (isset($this->container['api'])) {
            $this->api->getProcedureHandler()->withObject(new StreetDealProcedure($this->container));
        }
        $this->template->hook->attach('template:header:dropdown', 'StreetDeal:header/dropdown');
        $this->template->hook->attach('template:dashboard:sidebar', 'StreetDeal:dashboard/sidebar');
        // Harbor's launcher and command palette list the game from this entry.
        $this->hook->on('kit:apps', static fn (): array => [[
            'id' => 'streetdeal.desk',
            'label' => 'Street Deal',
            'icon' => 'line-chart',
            'route' => ['StreetDealDeskController', 'index', 'plugin' => 'StreetDeal'],
            'keywords' => ['game', 'trading'],
        ]]);

        $this->route
            ->addRoute('street-deal', 'StreetDealDeskController', 'index', 'StreetDeal')
            ->addRoute('street-deal/run/new', 'StreetDealRunController', 'create', 'StreetDeal')
            ->addRoute('street-deal/run/state', 'StreetDealRunController', 'state', 'StreetDeal')
            ->addRoute('street-deal/run/act', 'StreetDealRunController', 'act', 'StreetDeal')
            ->addRoute('street-deal/lanparty/backfill', 'StreetDealLanPartyController', 'backfill', 'StreetDeal')
            ->addRoute('street-deal/scores', 'StreetDealScoreController', 'board', 'StreetDeal');
    }

    public function onStartup(): void
    {
        // Kanboard can initialize Street Deal before LAN Party.
        $this->registerLanPartyGame();
    }

    private function registerLanPartyGame(): void
    {
        // LAN Party 0.4.0 introduced scoring for launch-out games.
        if (!isset($this->container['lanpartyScores'])) {
            return;
        }

        $entry = ['plugin' => 'StreetDeal', 'path' => __DIR__.'/Games/streetdeal'];
        $games = $this->container['lanpartyGames'] ?? [];
        if (!in_array($entry, $games, true)) {
            $games[] = $entry;
            $this->container['lanpartyGames'] = $games;
        }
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
        return '1.2.0';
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
