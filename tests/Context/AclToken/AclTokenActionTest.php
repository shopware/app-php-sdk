<?php

declare(strict_types=1);

namespace Shopware\App\SDK\Tests\Context\AclToken;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\App\SDK\Context\AclToken\AclToken;
use Shopware\App\SDK\Context\AclToken\AclTokenAction;
use Shopware\App\SDK\Test\MockShop;

#[CoversClass(AclTokenAction::class)]
class AclTokenActionTest extends TestCase
{
    public function testConstruct(): void
    {
        $shop = new MockShop('shop-id', 'https://example.com', 'shop-secret');
        $aclToken = new AclToken(
            'shop-id',
            'https://example.com',
            'MyApp',
            '1.0.0',
            'user-id',
            'integration-id',
            [],
            new \DateTimeImmutable('2026-06-15T12:05:00+00:00')
        );

        $action = new AclTokenAction($shop, $aclToken);

        static::assertSame($shop, $action->shop);
        static::assertSame($aclToken, $action->aclToken);
    }
}
