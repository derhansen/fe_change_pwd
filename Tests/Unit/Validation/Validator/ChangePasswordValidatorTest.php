<?php

/*
 * This file is part of the Extension "fe_change_pwd" for TYPO3 CMS.
 *
 * For the full copyright and license information, please read the
 * LICENSE.txt file that was distributed with this source code.
 */

namespace Derhansen\FeChangePwd\Tests\Unit\Validation\Validator;

use Derhansen\FeChangePwd\Domain\Model\Dto\ChangePassword;
use Derhansen\FeChangePwd\Service\ChangePasswordCodeService;
use Derhansen\FeChangePwd\Service\FrontendUserService;
use Derhansen\FeChangePwd\Service\LocalizationService;
use Derhansen\FeChangePwd\Service\SettingsService;
use Derhansen\FeChangePwd\Validation\Validator\ChangePasswordValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Crypto\HashService;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\RateLimiter\Storage\CachingFrameworkStorage;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Frontend\Authentication\FrontendUserAuthentication;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

/**
 * Class ChangePasswordValidatorTest
 */
class ChangePasswordValidatorTest extends UnitTestCase
{
    protected ChangePasswordValidator $validator;

    public function initialize(): void
    {
        $this->validator = $this->getAccessibleMock(
            ChangePasswordValidator::class,
            ['translateErrorMessage'],
            [],
            '',
            false
        );
        $this->validator->setRequest(new ServerRequest());
    }

    #[Test]
    public function noCurrentPasswordGivenTest(): void
    {
        $this->initialize();

        $changePassword = new ChangePassword();
        $changePassword->setCurrentPassword('');

        $settings = [
            'requireCurrentPassword' => [
                'enabled' => 1,
            ],
        ];

        $mockSettingsService = $this->getMockBuilder(SettingsService::class)
            ->disableOriginalConstructor()
            ->getMock();
        $mockSettingsService->expects(self::once())->method('getTypoScriptSettings')->willReturn($settings);
        $this->validator->_set('settingsService', $mockSettingsService);

        $mockLocalizationService = $this->getMockBuilder(LocalizationService::class)
            ->disableOriginalConstructor()
            ->getMock();
        $mockLocalizationService->expects(self::any())->method('translate')->willReturn('');
        $this->validator->_set('localizationService', $mockLocalizationService);

        self::assertEquals(1570880411, $this->validator->validate($changePassword)->getErrors()[0]->getCode());
    }

    #[Test]
    public function currentPasswordValidationSkipped(): void
    {
        $this->initialize();

        $changePassword = new ChangePassword();
        $changePassword->setCurrentPassword('123456');
        $changePassword->setSkipCurrentPasswordCheck(true);

        $settings = [
            'requireCurrentPassword' => [
                'enabled' => 1,
            ],
        ];

        $mockSettingsService = $this->getMockBuilder(SettingsService::class)
            ->disableOriginalConstructor()
            ->getMock();
        $mockSettingsService->expects(self::once())->method('getTypoScriptSettings')->willReturn($settings);
        $this->validator->_set('settingsService', $mockSettingsService);

        $mockLocalizationService = $this->getMockBuilder(LocalizationService::class)
            ->disableOriginalConstructor()
            ->getMock();
        $mockLocalizationService->expects(self::any())->method('translate')->willReturn('');
        $this->validator->_set('localizationService', $mockLocalizationService);

        self::assertEquals(1537701950, $this->validator->validate($changePassword)->getErrors()[0]->getCode());
    }

    public static function changePasswordCodeIsEvaluatedDataProvider(): array
    {
        // Error 1537701950 (empty passwords) is thrown after the code has successfully been evaluated
        return [
            'valid code' => [['123456'], 60, 1537701950],
            'invalid code' => [['000000'], 60, 1701451180],
            'expired code' => [['123456'], -60, 1701451180],
            'empty code' => [[''], 60, 1701451678],
            'valid code after 4 failed attempts' => [[...array_fill(0, 4, '000000'), '123456'], 60, 1537701950],
            'valid code after 5 failed attempts' => [[...array_fill(0, 5, '000000'), '123456'], 60, 1701451180],
            'valid code is not limited' => [array_fill(0, 10, '123456'), 60, 1537701950],
        ];
    }

    #[DataProvider('changePasswordCodeIsEvaluatedDataProvider')]
    #[Test]
    public function changePasswordCodeIsEvaluated(array $codes, int $validForSeconds, int $expectedErrorCode): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = 'fe-change-pwd-test-key';
        $this->initialize();

        $hashService = new HashService();
        $frontendUser = self::createStub(FrontendUserAuthentication::class);
        $frontendUser->user = [
            'uid' => 1,
            'change_password_code_hash' => $hashService->hmac('123456', FrontendUserService::class),
            'change_password_code_expiry_date' => time() + $validForSeconds,
        ];
        $this->validator->setRequest((new ServerRequest())->withAttribute('frontend.user', $frontendUser));

        $settingsService = self::createStub(SettingsService::class);
        $settingsService->method('getTypoScriptSettings')->willReturn([
            'requireChangePasswordCode' => ['enabled' => 1],
        ]);
        $localizationService = self::createStub(LocalizationService::class);
        $localizationService->method('translate')->willReturn('');

        $cacheEntries = [];
        $cache = self::createStub(FrontendInterface::class);
        $cache->method('get')->willReturnCallback(
            static function (string $identifier) use (&$cacheEntries) {
                return $cacheEntries[$identifier] ?? false;
            }
        );
        $cache->method('set')->willReturnCallback(
            static function (string $identifier, $data) use (&$cacheEntries): void {
                $cacheEntries[$identifier] = $data;
            }
        );
        $cache->method('remove')->willReturnCallback(
            static function (string $identifier) use (&$cacheEntries): bool {
                unset($cacheEntries[$identifier]);
                return true;
            }
        );
        $cacheManager = self::createStub(CacheManager::class);
        $cacheManager->method('getCache')->willReturn($cache);

        $this->validator->_set('settingsService', $settingsService);
        $this->validator->_set('localizationService', $localizationService);
        $this->validator->_set('hashService', $hashService);
        $this->validator->_set('changePasswordCodeService', new ChangePasswordCodeService());

        $errors = [];
        foreach ($codes as $code) {
            GeneralUtility::addInstance(CachingFrameworkStorage::class, new CachingFrameworkStorage($cacheManager));
            $changePassword = new ChangePassword();
            $changePassword->setChangePasswordCode($code);
            $errors = $this->validator->validate($changePassword)->getErrors();
        }
        GeneralUtility::purgeInstances();

        self::assertCount(1, $errors);
        self::assertSame($expectedErrorCode, $errors[0]->getCode());
    }
}
