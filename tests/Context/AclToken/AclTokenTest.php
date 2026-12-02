<?php

declare(strict_types=1);

namespace Shopware\App\SDK\Tests\Context\AclToken;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\App\SDK\Context\AclToken\AclToken;

#[CoversClass(AclToken::class)]
class AclTokenTest extends TestCase
{
    public function testConstruct(): void
    {
        $expiresAt = new \DateTimeImmutable('2026-06-15T12:05:00+00:00');

        $aclToken = new AclToken(
            'shop-id',
            'https://shop.example.com',
            'MyApp',
            '1.0.0',
            'user-id',
            'integration-id',
            ['product:read'],
            $expiresAt
        );

        static::assertSame('shop-id', $aclToken->shopId);
        static::assertSame('https://shop.example.com', $aclToken->shopUrl);
        static::assertSame('MyApp', $aclToken->appName);
        static::assertSame('1.0.0', $aclToken->appVersion);
        static::assertSame('user-id', $aclToken->userId);
        static::assertSame('integration-id', $aclToken->integrationId);
        static::assertSame(['product:read'], $aclToken->permissions);
        static::assertSame($expiresAt, $aclToken->expiresAt);
    }

    public function testHasPermission(): void
    {
        $aclToken = $this->createAclToken(['product:read', 'order:read']);

        static::assertTrue($aclToken->hasPermission('product:read'));
        static::assertTrue($aclToken->hasPermission('order:read'));
        static::assertFalse($aclToken->hasPermission('product:write'));
        static::assertFalse($aclToken->hasPermission('product'));
    }

    public function testHasPermissionWithoutPermissions(): void
    {
        static::assertFalse($this->createAclToken([])->hasPermission('product:read'));
    }

    /**
     * @param list<string> $permissions
     */
    private function createAclToken(array $permissions): AclToken
    {
        return new AclToken(
            'shop-id',
            'https://shop.example.com',
            'MyApp',
            '1.0.0',
            'user-id',
            'integration-id',
            $permissions,
            new \DateTimeImmutable('2026-06-15T12:05:00+00:00')
        );
    }
}
