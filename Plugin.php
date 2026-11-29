<?php

namespace Kanboard\Plugin\StreetDeal;

use Kanboard\Core\Plugin\Base;

class Plugin extends Base
{
    public function initialize(): void
    {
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
        return '0.1.0';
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
