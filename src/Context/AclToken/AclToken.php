<?php

declare(strict_types=1);

namespace Shopware\App\SDK\Context\AclToken;

class AclToken
{
    /**
     * @param string $userId The id of the Administration user
     * @param string $integrationId The id of the integration of the app
     * @param list<string> $permissions The ACL privileges of the app that the user has, e.g. product:read
     * @param \DateTimeImmutable $expiresAt The time the token expires
     */
    public function __construct(
        public readonly string $shopId,
        public readonly string $shopUrl,
        public readonly string $appName,
        public readonly string $appVersion,
        public readonly string $userId,
        public readonly string $integrationId,
        public readonly array $permissions,
        public readonly \DateTimeImmutable $expiresAt,
    ) {
    }

    public function hasPermission(string $permission): bool
    {
        return \in_array($permission, $this->permissions, true);
    }
}
