<?php

declare(strict_types=1);

namespace Shopware\App\SDK\Tests\Authentication;

use Lcobucci\Clock\FrozenClock;
use Lcobucci\JWT\Exception as JwtException;
use Lcobucci\JWT\Validation\RequiredConstraintsViolated;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\App\SDK\Authentication\AclTokenVerifier;
use Shopware\App\SDK\Context\AclToken\AclToken;
use Shopware\App\SDK\Exception\ShopNotFoundException;
use Shopware\App\SDK\Tests\Authentication\_fixtures\AclTokenFactory;

#[CoversClass(AclTokenVerifier::class)]
class AclTokenVerifierTest extends TestCase
{
    public function testVerifyValidToken(): void
    {
        $aclToken = $this->verify(AclTokenFactory::create());

        static::assertSame('shop-1', $aclToken->shopId);
        static::assertSame('https://shop.example.com', $aclToken->shopUrl);
        static::assertSame('MyApp', $aclToken->appName);
        static::assertSame('1.0.0', $aclToken->appVersion);
        static::assertSame('user-1', $aclToken->userId);
        static::assertSame('integration-1', $aclToken->integrationId);
        static::assertSame(['product:read', 'order:read'], $aclToken->permissions);
        static::assertSame(AclTokenFactory::NOW + 300, $aclToken->expiresAt->getTimestamp());
    }

    public function testVerifyAcceptsFractionalTimestamps(): void
    {
        $aclToken = $this->verify(AclTokenFactory::create([
            'iat' => AclTokenFactory::NOW - 0.5,
            'nbf' => AclTokenFactory::NOW - 0.5,
            'exp' => AclTokenFactory::NOW + 300.25,
        ]));

        static::assertSame('user-1', $aclToken->userId);
        static::assertSame(AclTokenFactory::NOW + 300, $aclToken->expiresAt->getTimestamp());
    }

    public function testVerifyAcceptsAudienceList(): void
    {
        $aclToken = $this->verify(AclTokenFactory::create(['aud' => ['app:MyApp']]));

        static::assertSame('MyApp', $aclToken->appName);
    }

    public function testVerifyAcceptsEmptyPermissions(): void
    {
        $aclToken = $this->verify(AclTokenFactory::create(['permissions' => []]));

        static::assertSame([], $aclToken->permissions);
    }

    #[DataProvider('invalidTokenProvider')]
    public function testVerifyRejectsInvalidToken(string $token): void
    {
        $this->expectException(RequiredConstraintsViolated::class);

        $this->verify($token);
    }

    public function testVerifyRejectsExpiredTokenAtExpirationTime(): void
    {
        $this->expectException(RequiredConstraintsViolated::class);

        $this->verify(AclTokenFactory::create(['exp' => AclTokenFactory::NOW]));
    }

    public function testVerifyAcceptsTokenAtNotBeforeTime(): void
    {
        $aclToken = $this->verify(AclTokenFactory::create(['nbf' => AclTokenFactory::NOW, 'iat' => AclTokenFactory::NOW]));

        static::assertSame('user-1', $aclToken->userId);
    }

    public function testVerifyAppNameMismatchNamesTheClaim(): void
    {
        $this->expectException(RequiredConstraintsViolated::class);
        $this->expectExceptionMessage('The claim "appName" is missing or invalid');

        $this->verify(AclTokenFactory::create(['appName' => 'OtherApp']));
    }

    public function testVerifyRejectsUnsignedToken(): void
    {
        $this->expectException(JwtException::class);

        $this->verify(AclTokenFactory::create([], '', 'none'));
    }

    public function testVerifyMalformedToken(): void
    {
        $this->expectException(JwtException::class);

        $this->verify('not-a-jwt');
    }

    public function testVerifyWithEmptySecret(): void
    {
        $this->expectException(ShopNotFoundException::class);

        (new AclTokenVerifier())->verify(AclTokenFactory::create(), '', 'shop-1', 'MyApp');
    }

    public function testVerifyWithEmptyShopId(): void
    {
        $this->expectException(ShopNotFoundException::class);

        (new AclTokenVerifier())->verify(AclTokenFactory::create(), AclTokenFactory::SECRET, '', 'MyApp');
    }

    public function testGetUnverifiedShopId(): void
    {
        $token = AclTokenFactory::create(['iss' => 'unknown-shop'], 'a-secret-that-the-verifier-does-not-know-0123456789');

        static::assertSame('unknown-shop', AclTokenVerifier::getUnverifiedShopId($token));
    }

    public function testGetUnverifiedShopIdWithoutIssuer(): void
    {
        $this->expectException(RequiredConstraintsViolated::class);

        AclTokenVerifier::getUnverifiedShopId(AclTokenFactory::create(['iss' => null]));
    }

    public function testGetUnverifiedShopIdMalformedToken(): void
    {
        $this->expectException(JwtException::class);

        AclTokenVerifier::getUnverifiedShopId('not-a-jwt');
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function invalidTokenProvider(): iterable
    {
        yield 'wrong secret' => [AclTokenFactory::create([], 'another-secret-0123456789abcdef0123456789abcdef0123456789')];
        yield 'algorithm HS384' => [AclTokenFactory::create([], AclTokenFactory::SECRET, 'HS384')];
        yield 'wrong issuer' => [AclTokenFactory::create(['iss' => 'shop-2'])];
        yield 'missing issuer' => [AclTokenFactory::create(['iss' => null])];
        yield 'wrong audience' => [AclTokenFactory::create(['aud' => 'app:OtherApp'])];
        yield 'audience without app prefix' => [AclTokenFactory::create(['aud' => 'MyApp'])];
        yield 'audience list without the app' => [AclTokenFactory::create(['aud' => ['app:OtherApp']])];
        yield 'missing audience' => [AclTokenFactory::create(['aud' => null])];
        yield 'expired' => [AclTokenFactory::create(['exp' => AclTokenFactory::NOW - 1])];
        yield 'missing expiration' => [AclTokenFactory::create(['exp' => null])];
        yield 'not yet valid' => [AclTokenFactory::create(['nbf' => AclTokenFactory::NOW + 60])];
        yield 'missing not before' => [AclTokenFactory::create(['nbf' => null])];
        yield 'issued in the future' => [AclTokenFactory::create(['iat' => AclTokenFactory::NOW + 60])];
        yield 'missing issued at' => [AclTokenFactory::create(['iat' => null])];
        yield 'app name mismatch' => [AclTokenFactory::create(['appName' => 'OtherApp'])];
        yield 'missing app name' => [AclTokenFactory::create(['appName' => null])];
        yield 'shop id claim mismatch' => [AclTokenFactory::create(['shopId' => 'shop-2'])];
        yield 'missing shop id claim' => [AclTokenFactory::create(['shopId' => null])];
        yield 'empty subject' => [AclTokenFactory::create(['sub' => ''])];
        yield 'missing subject' => [AclTokenFactory::create(['sub' => null])];
        yield 'numeric subject' => [AclTokenFactory::create(['sub' => 1])];
        yield 'missing permissions' => [AclTokenFactory::create(['permissions' => null])];
        yield 'permissions as string' => [AclTokenFactory::create(['permissions' => 'product:read'])];
        yield 'permissions as object' => [AclTokenFactory::create(['permissions' => ['product' => 'product:read']])];
        yield 'permissions with non-string' => [AclTokenFactory::create(['permissions' => ['product:read', 1]])];
        yield 'missing shop url' => [AclTokenFactory::create(['shopUrl' => null])];
        yield 'missing app version' => [AclTokenFactory::create(['appVersion' => null])];
        yield 'numeric app version' => [AclTokenFactory::create(['appVersion' => 1])];
        yield 'missing integration id' => [AclTokenFactory::create(['integrationId' => null])];
    }

    private function verify(string $token): AclToken
    {
        $verifier = new AclTokenVerifier(new FrozenClock(new \DateTimeImmutable('@' . AclTokenFactory::NOW)));

        return $verifier->verify($token, AclTokenFactory::SECRET, AclTokenFactory::SHOP_ID, AclTokenFactory::APP_NAME);
    }
}
