<?php

declare(strict_types=1);

namespace Kanboard\Plugin\StreetDeal\Test\Controller;

require_once __DIR__.'/../EndpointHarness.php';

use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Plugin\StreetDeal\Test\EndpointHarness;

final class StreetDealDeskControllerTest extends EndpointHarness
{
    // Kills dropping the reusable CSRF token or embedding client code inline.
    public function testSignedInDeskRouteRendersTheShell(): void
    {
        $this->container['request'] = new Request($this->container, [
            'REQUEST_METHOD' => 'GET',
            'PHP_SELF' => '/kanboard/index.php',
        ]);
        $response = $this->getMockBuilder(Response::class)
            ->setConstructorArgs([$this->container])
            ->onlyMethods(['html'])
            ->getMock();
        $response->expects($this->once())->method('html')->willReturnCallback(function (string $body): void {
            self::assertStringContainsString('id="street-deal"', $body);
            self::assertSame(1, preg_match('/data-csrf-token="([^"]+)"/', $body, $matches));
            self::assertTrue($this->container['token']->validateReusableCSRFToken($matches[1]));
            self::assertStringContainsString('/kanboard/plugins/StreetDeal/Assets/js/streetdeal.js', $body);
            self::assertStringContainsString('data-module-url="/kanboard/street-deal"', $body);
            self::assertDoesNotMatchRegularExpression('/<script\b(?![^>]*\bsrc=)/i', $body);
        });
        $this->container['response'] = $response;
        $this->dispatchDesk();
    }

    // Kills returning HTML to a browser importing the .mjs view on a server without that MIME mapping.
    public function testDeskServesTheViewAsJavaScript(): void
    {
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'GET'], ['asset' => 'view']);
        $response = $this->getMockBuilder(Response::class)
            ->setConstructorArgs([$this->container])
            ->onlyMethods(['js', 'send'])
            ->getMock();
        $response->expects($this->once())->method('js')->with(file_get_contents(__DIR__.'/../../Assets/js/view.mjs'));
        $this->container['response'] = $response;
        $this->dispatchDesk();
    }

    // Kills rendering the shell to a session without a signed-in user.
    public function testDeskRequiresASignedInUser(): void
    {
        session_remove('user');
        $this->expectException(AccessForbiddenException::class);
        $this->dispatchDesk();
    }

    // Kills removing either navigation hook or wiring it to a different route.
    public function testHeaderAndDashboardHooksLinkToTheDesk(): void
    {
        $template = $this->container['template'];
        $expected = $template->url->href('StreetDealDeskController', 'index', ['plugin' => 'StreetDeal']);
        foreach (['template:header:dropdown', 'template:dashboard:sidebar'] as $hook) {
            $html = $template->hook->render($hook);
            self::assertStringContainsString('href="'.$expected.'"', $html, $hook);
            self::assertStringContainsString('>Street Deal</a>', $html, $hook);
        }
    }

    private function dispatchDesk(): void
    {
        $route = $this->container['route']->findRoute('street-deal');
        self::assertSame('StreetDeal', $route['plugin']);
        $class = 'Kanboard\\Plugin\\StreetDeal\\Controller\\'.$route['controller'];
        (new $class($this->container))->{$route['action']}();
    }
}
