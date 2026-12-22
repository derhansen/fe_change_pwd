<?php

declare(strict_types=1);

namespace Derhansen\FeChangePwd\Tests\Unit\Service;

/*
 * This file is part of the Extension "fe_change_pwd" for TYPO3 CMS.
 *
 * For the full copyright and license information, please read the
 * LICENSE.txt file that was distributed with this source code.
 */

use Derhansen\FeChangePwd\Service\FrontendUserService;
use Derhansen\FeChangePwd\Service\SettingsService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\UserAspect;
use TYPO3\CMS\Core\Crypto\HashService;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Session\UserSessionManager;
use TYPO3\CMS\Extbase\Mvc\ExtbaseRequestParameters;
use TYPO3\CMS\Frontend\Authentication\FrontendUserAuthentication;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

class FrontendUserServiceTest extends UnitTestCase
{
    public static function mustChangePasswordReturnsExpectedResultDataProvider(): array
    {
        return [
            'no frontend user' => [
                [],
                false,
            ],
            'must change password' => [
                [
                    'must_change_password' => 1,
                    'password_expiry_date' => 0,
                ],
                true,
            ],
            'password expired' => [
                [
                    'must_change_password' => 0,
                    'password_expiry_date' => 1538194307,
                ],
                true,
            ],
            'password not expired and no password change required' => [
                [
                    'must_change_password' => 0,
                    'password_expiry_date' => 0,
                ],
                false,
            ],
        ];
    }

    #[DataProvider('mustChangePasswordReturnsExpectedResultDataProvider')]
    #[Test]
    public function mustChangePasswordReturnsExpectedResult(array $feUserRecord, bool $expected): void
    {
        $userSessionManager = $this->getMockBuilder(UserSessionManager::class)
            ->disableOriginalConstructor()
            ->getMock();

        $feUser = new FrontendUserAuthentication();
        $feUser->initializeUserSessionManager($userSessionManager);

        $mockSettingsService = $this->createMock(SettingsService::class);
        $mockContext = $this->createMock(Context::class);
        $hashService = new HashService();

        $service = new FrontendUserService($mockSettingsService, $mockContext, $hashService);
        $serverRequest = (new ServerRequest())->withAttribute('extbase', new ExtbaseRequestParameters());
        $serverRequest = $serverRequest->withAttribute('frontend.user', $feUser);
        self::assertEquals($expected, $service->mustChangePassword($serverRequest, $feUserRecord));
    }

    public static function getChangeHmacReturnsExpectedHmacDataProvider(): array
    {
        return [
            'frontend user record' => [
                [
                    'uid' => 1,
                    'tstamp' => 1700000000,
                ],
                'fe_user_1_1700000000',
            ],
            'user simulated by frontend preview without tstamp' => [
                [
                    'uid' => PHP_INT_MAX,
                    'usergroup' => '1',
                    'is_online' => 1700000000,
                ],
                'fe_user_' . PHP_INT_MAX . '_0',
            ],
        ];
    }

    #[DataProvider('getChangeHmacReturnsExpectedHmacDataProvider')]
    #[Test]
    public function getChangeHmacReturnsExpectedHmac(array $feUserRecord, string $expectedHmacInput): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = 'fe-change-pwd-test-key';

        $feUser = new FrontendUserAuthentication();
        $feUser->user = $feUserRecord;

        $settingsService = self::createStub(SettingsService::class);
        $context = self::createStub(Context::class);
        $context->method('getAspect')->willReturn(new UserAspect($feUser));
        $hashService = new HashService();

        $service = new FrontendUserService($settingsService, $context, $hashService);
        $serverRequest = (new ServerRequest())->withAttribute('frontend.user', $feUser);
        self::assertSame(
            $hashService->hmac($expectedHmacInput, 'fe_change_pwd'),
            $service->getChangeHmac($serverRequest)
        );
    }
}
