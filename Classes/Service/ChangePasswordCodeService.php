<?php

declare(strict_types=1);

/*
 * This file is part of the Extension "fe_change_pwd" for TYPO3 CMS.
 *
 * For the full copyright and license information, please read the
 * LICENSE.txt file that was distributed with this source code.
 */

namespace Derhansen\FeChangePwd\Service;

use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use TYPO3\CMS\Core\RateLimiter\Storage\CachingFrameworkStorage;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Service to limit the usage of change password codes
 */
class ChangePasswordCodeService
{
    /**
     * Limits the attempts to enter a change password code. Since the hash of the code is part of the key,
     * the limit applies to the current code only.
     */
    public function getAttemptLimiter(int $userUid, string $codeHash): LimiterInterface
    {
        return $this->createLimiter('attempt', $userUid . '-' . $codeHash, '1 day');
    }

    /**
     * Limits how often a user can request a new change password code
     */
    public function getRequestLimiter(int $userUid): LimiterInterface
    {
        return $this->createLimiter('request', (string)$userUid, '15 minutes');
    }

    protected function createLimiter(string $type, string $key, string $interval): LimiterInterface
    {
        $config = [
            'id' => 'fe-change-pwd-code-' . $type,
            'policy' => 'sliding_window',
            'limit' => 5,
            'interval' => $interval,
        ];
        return (new RateLimiterFactory($config, GeneralUtility::makeInstance(CachingFrameworkStorage::class)))->create($key);
    }
}
