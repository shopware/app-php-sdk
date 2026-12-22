<?php

declare(strict_types=1);

namespace Shopware\App\SDK\Tests\Shop;

use Lcobucci\Clock\FrozenClock;
use Lcobucci\JWT\Validation\RequiredConstraintsViolated;
use Nyholm\Psr7\Request;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamInterface;
use Shopware\App\SDK\Authentication\AclTokenVerifier;
use Shopware\App\SDK\Authentication\DualSignatureRequestVerifier;
use Shopware\App\SDK\Context\AclToken\AclToken;
use Shopware\App\SDK\Exception\MissingShopParameterException;
use Shopware\App\SDK\Exception\ShopNotFoundException;
use Shopware\App\SDK\Exception\SignatureInvalidException;
use Shopware\App\SDK\Exception\SignatureNotFoundException;
use Shopware\App\SDK\Shop\ShopResolver;
use PHPUnit\Framework\TestCase;
use Shopware\App\SDK\Test\MockShop;
use Shopware\App\SDK\Test\MockShopRepository;
use Shopware\App\SDK\Tests\Authentication\_fixtures\AclTokenFactory;

#[CoversClass(ShopResolver::class)]
class ShopResolverTest extends TestCase
{
    private MockShopRepository $shopRepository;
    private ShopResolver $shopResolver;

    protected function setUp(): void
    {
        $this->shopRepository = new MockShopRepository();
        $this->shopResolver = new ShopResolver($this->shopRepository, $this->createMock(DualSignatureRequestVerifier::class));
    }

    public function testResolveSourceInvalidJSON(): void
    {
        static::expectException(MissingShopParameterException::class);
        $this->shopResolver->resolveShop($this->createJsonRequest('{"source": "invalid"}'));
    }

    public function testResolveSourceNotExisting(): void
    {
        static::expectException(ShopNotFoundException::class);
        static::expectExceptionMessage('Shop with id "1" not found');
        $this->shopResolver->resolveShop($this->createJsonRequest('{"source": {"shopId": "1"}}'));
    }

    public function testResolveSource(): void
    {
        $this->shopRepository->createShop(new MockShop('1', 'test.de', 'asd'));
        $shop = $this->shopResolver->resolveShop($this->createJsonRequest('{"source": {"shopId": "1"}}'));
        static::assertSame('1', $shop->getShopId());
    }

    public function testResolveQueryStringInvalid(): void
    {
        static::expectException(MissingShopParameterException::class);
        $this->shopResolver->resolveShop($this->createGetRequest('foo=1'));
    }

    public function testResolveQueryStringNotExisting(): void
    {
        static::expectException(ShopNotFoundException::class);
        static::expectExceptionMessage('Shop with id "1" not found');
        $this->shopResolver->resolveShop($this->createGetRequest('shop-id=1'));
    }

    public function testResolveQueryString(): void
    {
        $this->shopRepository->createShop(new MockShop('1', 'test.de', 'asd'));
        $shop = $this->shopResolver->resolveShop($this->createGetRequest('shop-id=1'));
        static::assertSame('1', $shop->getShopId());
    }

    public function testResolveFromSourceRequestIsAuthenticated(): void
    {
        $this->shopRepository->createShop(new MockShop('1', 'test.de', 'asd'));

        $request = $this->createJsonRequest('{"source": {"shopId": "1"}}');

        $verifier = static::createMock(DualSignatureRequestVerifier::class);
        $verifier
            ->expects(static::once())
            ->method('authenticatePostRequest')
            ->with($request);

        $resolver = new ShopResolver($this->shopRepository, $verifier);
        $resolver->resolveShop($request);
    }

    public function testResolveFromQueryStringRequestIsAuthenticated(): void
    {
        $this->shopRepository->createShop(new MockShop('1', 'test.de', 'asd'));

        $request = $this->createGetRequest('shop-id=1');

        $verifier = static::createMock(DualSignatureRequestVerifier::class);
        $verifier
            ->expects(static::once())
            ->method('authenticateGetRequest')
            ->with($request);

        $resolver = new ShopResolver($this->shopRepository, $verifier);
        $resolver->resolveShop($request);
    }

    public function testResolveSourceUsesTheParsedBody(): void
    {
        $this->shopRepository->createShop(new MockShop('1', 'test.de', 'asd'));

        // an empty body stream cannot be decoded, so resolving the shop proves the parsed body was used
        $request = (new ServerRequest('POST', 'https://example.com', ['Content-Type' => 'application/json'], ''))
            ->withParsedBody(['source' => ['shopId' => '1']]);

        $shop = $this->shopResolver->resolveShop($request);

        static::assertSame('1', $shop->getShopId());
    }

    public function testRequestRewindIsCalled(): void
    {
        $this->shopRepository->createShop(new MockShop('1', 'test.de', 'asd'));

        $body = static::createMock(StreamInterface::class);
        $body
            ->expects(static::once())
            ->method('rewind');

        $body
            ->expects(static::once())
            ->method('getContents')
            ->willReturn('{"source": {"shopId": "1"}}');

        $request = $this->createJsonRequest('');
        $request = $request->withBody($body);

        $this->shopResolver->resolveShop($request);
    }

    /**
     * @dataProvider missingSourceParametersProvider
     */
    public function testMissingSourceParameters(string $body): void
    {
        $request = $this->createJsonRequest($body);

        $resolver = new ShopResolver($this->shopRepository, static::createMock(DualSignatureRequestVerifier::class));

        static::expectException(MissingShopParameterException::class);
        $resolver->resolveShop($request);
    }

    public function testMissingShopStorefront(): void
    {
        $resolver = new ShopResolver($this->shopRepository, static::createMock(DualSignatureRequestVerifier::class));

        $request = $this->createGetRequest('shop-id=1');
        $request = $request->withHeader('shopware-app-shop-id', 'test');

        $this->expectException(ShopNotFoundException::class);

        $resolver->resolveShop($request);
    }

    public function testResolveWithStorefront(): void
    {
        $this->shopRepository->createShop(new MockShop('1', 'test.de', 'asd'));

        $requestVerifier = static::createMock(DualSignatureRequestVerifier::class);
        $requestVerifier
            ->expects(static::once())
            ->method('authenticateStorefrontRequest');

        $resolver = new ShopResolver($this->shopRepository, $requestVerifier);

        $request = $this->createGetRequest('shop-id=1');
        $request = $request->withHeader('shopware-app-shop-id', '1');

        $resolver->resolveShop($request);
    }

    public function testResolveWithStorefrontThrowsWhenSecretIsEmpty(): void
    {
        $this->shopRepository->createShop(new MockShop('1', 'test.de', ''));

        $request = $this->createGetRequest('shop-id=1');
        $request = $request->withHeader('shopware-app-shop-id', '1');

        $this->expectException(ShopNotFoundException::class);

        $this->shopResolver->resolveShop($request);
    }

    public function testResolveAclToken(): void
    {
        $shop = new MockShop(AclTokenFactory::SHOP_ID, 'test.de', AclTokenFactory::SECRET);
        $this->shopRepository->createShop($shop);

        $request = $this->createAclTokenRequest(AclTokenFactory::create());

        $action = $this->createAclTokenResolver()->resolveAclToken($request, AclTokenFactory::APP_NAME);

        static::assertSame($shop, $action->shop);
        static::assertSame('user-1', $action->aclToken->userId);
        static::assertSame(['product:read', 'order:read'], $action->aclToken->permissions);
    }

    public function testResolveAclTokenIsAuthenticated(): void
    {
        $shop = new MockShop(AclTokenFactory::SHOP_ID, 'test.de', AclTokenFactory::SECRET);
        $this->shopRepository->createShop($shop);

        $token = AclTokenFactory::create();
        $request = $this->createAclTokenRequest($token);
        $aclToken = new AclToken('shop-1', 'test.de', 'MyApp', '1.0.0', 'user-1', 'integration-1', [], new \DateTimeImmutable());

        $verifier = static::createMock(DualSignatureRequestVerifier::class);
        $verifier
            ->expects(static::once())
            ->method('authenticateAclToken')
            ->with($request, $token, $shop, 'MyApp')
            ->willReturn($aclToken);

        $action = (new ShopResolver($this->shopRepository, $verifier))->resolveAclToken($request, 'MyApp');

        static::assertSame($shop, $action->shop);
        static::assertSame($aclToken, $action->aclToken);
    }

    public function testResolveAclTokenMissingHeader(): void
    {
        $this->expectException(SignatureNotFoundException::class);

        $this->createAclTokenResolver()->resolveAclToken($this->createGetRequest(''), AclTokenFactory::APP_NAME);
    }

    public function testResolveAclTokenUnknownShop(): void
    {
        $this->expectException(ShopNotFoundException::class);
        $this->expectExceptionMessage('Shop with id "shop-1" not found');

        $this->createAclTokenResolver()->resolveAclToken($this->createAclTokenRequest(AclTokenFactory::create()), AclTokenFactory::APP_NAME);
    }

    public function testResolveAclTokenMalformedToken(): void
    {
        $this->expectException(SignatureInvalidException::class);

        $this->createAclTokenResolver()->resolveAclToken($this->createAclTokenRequest('not-a-jwt'), AclTokenFactory::APP_NAME);
    }

    public function testResolveAclTokenWithoutIssuer(): void
    {
        $this->expectException(SignatureInvalidException::class);

        $this->createAclTokenResolver()->resolveAclToken($this->createAclTokenRequest(AclTokenFactory::create(['iss' => null])), AclTokenFactory::APP_NAME);
    }

    public function testResolveAclTokenWrongSecret(): void
    {
        $this->shopRepository->createShop(new MockShop(AclTokenFactory::SHOP_ID, 'test.de', AclTokenFactory::SECRET));

        $request = $this->createAclTokenRequest(AclTokenFactory::create([], 'another-secret-0123456789abcdef0123456789abcdef0123456789'));

        try {
            $this->createAclTokenResolver()->resolveAclToken($request, AclTokenFactory::APP_NAME);
            static::fail('Expected SignatureInvalidException');
        } catch (SignatureInvalidException $exception) {
            static::assertSame($request, $exception->getRequest());
            static::assertInstanceOf(RequiredConstraintsViolated::class, $exception->getPrevious());
        }
    }

    public function testResolveAclTokenForOtherApp(): void
    {
        $this->shopRepository->createShop(new MockShop(AclTokenFactory::SHOP_ID, 'test.de', AclTokenFactory::SECRET));

        $this->expectException(SignatureInvalidException::class);

        $this->createAclTokenResolver()->resolveAclToken($this->createAclTokenRequest(AclTokenFactory::create()), 'OtherApp');
    }

    public function testResolveAclTokenThrowsWhenSecretIsEmpty(): void
    {
        $this->shopRepository->createShop(new MockShop(AclTokenFactory::SHOP_ID, 'test.de', ''));

        $this->expectException(ShopNotFoundException::class);

        $this->createAclTokenResolver()->resolveAclToken($this->createAclTokenRequest(AclTokenFactory::create()), AclTokenFactory::APP_NAME);
    }

    /**
     * @return iterable<array{0: string}>
     */
    public static function missingSourceParametersProvider(): iterable
    {
        yield['[]'];
        yield ['{}'];
        yield ['{"source": {}}'];
        yield ['{"source": {"shopId": 1}}'];
    }

    private function createAclTokenRequest(string $token): RequestInterface
    {
        return $this->createGetRequest('')->withHeader('x-shopware-auth', $token);
    }

    private function createAclTokenResolver(): ShopResolver
    {
        $clock = new FrozenClock(new \DateTimeImmutable(sprintf('@%d', AclTokenFactory::NOW)));

        return new ShopResolver(
            $this->shopRepository,
            new DualSignatureRequestVerifier(aclTokenVerifier: new AclTokenVerifier($clock))
        );
    }

    private function createJsonRequest(string $body): RequestInterface
    {
        return new Request('POST', 'https://example.com', ['Content-Type' => 'application/json'], $body);
    }

    private function createGetRequest(string $query): RequestInterface
    {
        return new Request('GET', 'https://example.com?' . $query);
    }
}
