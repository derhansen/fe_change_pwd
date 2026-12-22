<?php

declare(strict_types=1);

namespace Derhansen\FeChangePwd\Tests\Unit\Middleware;

/*
 * This file is part of the Extension "fe_change_pwd" for TYPO3 CMS.
 *
 * For the full copyright and license information, please read the
 * LICENSE.txt file that was distributed with this source code.
 */

use Derhansen\FeChangePwd\Middleware\ForcePasswordChangeRedirect;
use Derhansen\FeChangePwd\Service\FrontendUserService;
use Derhansen\FeChangePwd\Service\PageAccessService;
use Derhansen\FeChangePwd\Service\SettingsService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\Uri;
use TYPO3\CMS\Core\Routing\RouterInterface;
use TYPO3\CMS\Core\Session\UserSession;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Frontend\Authentication\FrontendUserAuthentication;
use TYPO3\CMS\Frontend\Page\PageInformation;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

class ForcePasswordChangeRedirectTest extends UnitTestCase
{
    public static function processRedirectsUnlessUserLogsInDataProvider(): array
    {
        return [
            'GET request with existing session' => ['GET', [], [], false, 307],
            'GET request with existing session and felogin action parameter' => [
                'GET',
                ['tx_felogin_login' => ['action' => 'login']],
                [],
                false,
                307,
            ],
            'POST request with existing session and login data' => [
                'POST',
                ['tx_felogin_login' => ['action' => 'login']],
                ['logintype' => 'login'],
                false,
                307,
            ],
            'GET request with new session' => ['GET', [], [], true, 307],
            'POST request with new session' => ['POST', [], ['logintype' => 'login'], true, 200],
        ];
    }

    #[DataProvider('processRedirectsUnlessUserLogsInDataProvider')]
    #[Test]
    public function processRedirectsUnlessUserLogsIn(
        string $method,
        array $queryParams,
        array $parsedBody,
        bool $isNewSession,
        int $expectedStatusCode
    ): void {
        $frontendUser = self::createStub(FrontendUserAuthentication::class);
        $frontendUser->user = ['uid' => 1];
        $frontendUser->method('getSession')->willReturn(
            UserSession::createFromRecord('session-id', ['ses_userid' => 1], $isNewSession)
        );

        $pageInformation = new PageInformation();
        $pageInformation->setId(5);
        $pageInformation->setLocalRootLine([['fe_group' => '1', 'extendToSubpages' => 0]]);

        $router = self::createStub(RouterInterface::class);
        $router->method('generateUri')->willReturn(new Uri('https://example.com/change-password'));
        $site = self::createStub(Site::class);
        $site->method('getRouter')->willReturn($router);

        $request = (new ServerRequest('https://example.com/protected', $method))
            ->withQueryParams($queryParams)
            ->withParsedBody($parsedBody)
            ->withAttribute('frontend.page.information', $pageInformation)
            ->withAttribute('frontend.user', $frontendUser)
            ->withAttribute('site', $site);

        $frontendUserService = self::createStub(FrontendUserService::class);
        $frontendUserService->method('mustChangePassword')->willReturn(true);
        $settingsService = self::createStub(SettingsService::class);
        $settingsService->method('getSiteSettings')->willReturn([
            'changePasswordPid' => 99,
            'redirect' => ['allAccessProtectedPages' => true],
        ]);
        $eventDispatcher = self::createStub(EventDispatcherInterface::class);
        $eventDispatcher->method('dispatch')->willReturnArgument(0);
        $handler = self::createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn(new Response());

        $subject = new ForcePasswordChangeRedirect(
            new PageAccessService(),
            $frontendUserService,
            $settingsService,
            $eventDispatcher
        );

        self::assertSame($expectedStatusCode, $subject->process($request, $handler)->getStatusCode());
    }
}
