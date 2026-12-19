<?php

declare(strict_types=1);

namespace Shopware\App\SDK\Shop;

use Lcobucci\JWT\Exception as JwtException;
use Psr\Http\Message\RequestInterface;
use Shopware\App\SDK\Authentication\AclTokenVerifier;
use Shopware\App\SDK\Authentication\DualSignatureRequestVerifier;
use Shopware\App\SDK\Context\AclToken\AclTokenAction;
use Shopware\App\SDK\Exception\MissingShopParameterException;
use Shopware\App\SDK\Exception\ShopNotFoundException;
use Shopware\App\SDK\Exception\SignatureInvalidException;
use Shopware\App\SDK\Exception\SignatureNotFoundException;
use Shopware\App\SDK\Framework\RequestBodyParser;

/**
 * Resolve and verify a request to a shop
 */
class ShopResolver
{
    private const SHOPWARE_APP_SHOP_ID = 'shopware-app-shop-id';

    private const SHOPWARE_ACL_TOKEN_HEADER = 'x-shopware-auth';

    /**
     * @param ShopRepositoryInterface<ShopInterface> $shopRepository
     */
    public function __construct(private readonly ShopRepositoryInterface $shopRepository, private readonly DualSignatureRequestVerifier $requestVerifier = new DualSignatureRequestVerifier())
    {
    }

    public function resolveShop(RequestInterface $request): ShopInterface
    {
        if ($request->getHeaderLine(self::SHOPWARE_APP_SHOP_ID) !== '') {
            return $this->resolveFromAppShopIdHeader($request);
        }

        // some requests (e.g. flow action) return a comma separated list of content-types, so contains check, no equals check
        if (str_contains($request->getHeaderLine('Content-Type'), 'application/json')) {
            return $this->resolveFromSource($request);
        }

        return $this->resolveFromQueryString($request);
    }

    /**
     * Resolve the shop and the verified Administration ACL token of a request sent by an app iframe
     *
     * @throws SignatureNotFoundException
     * @throws SignatureInvalidException
     * @throws ShopNotFoundException
     */
    public function resolveAclToken(RequestInterface $request, string $appName): AclTokenAction
    {
        $token = $request->getHeaderLine(self::SHOPWARE_ACL_TOKEN_HEADER);

        if ($token === '') {
            throw new SignatureNotFoundException($request);
        }

        try {
            $shopId = AclTokenVerifier::getUnverifiedShopId($token);
            $shop = $this->shopRepository->getShopFromId($shopId);

            if ($shop === null) {
                throw new ShopNotFoundException($shopId);
            }

            return new AclTokenAction($shop, $this->requestVerifier->authenticateAclToken($request, $token, $shop, $appName));
        } catch (JwtException $exception) {
            throw new SignatureInvalidException($request, $exception);
        }
    }

    /**
     * @throws ShopNotFoundException
     * @throws SignatureInvalidException
     * @throws \JsonException
     */
    private function resolveFromSource(RequestInterface $request): ShopInterface
    {
        $body = RequestBodyParser::parse($request);

        if (!is_array($body) || !isset($body['source']) || !isset($body['source']['shopId']) || !is_string($body['source']['shopId'])) {
            throw new MissingShopParameterException();
        }

        $shop = $this->shopRepository->getShopFromId($body['source']['shopId']);

        if ($shop === null) {
            throw new ShopNotFoundException($body['source']['shopId']);
        }

        $this->requestVerifier->authenticatePostRequest($request, $shop);

        return $shop;
    }

    /**
     * @throws SignatureInvalidException
     * @throws MissingShopParameterException
     */
    private function resolveFromQueryString(RequestInterface $request): ShopInterface
    {
        \parse_str($request->getUri()->getQuery(), $query);

        if (!isset($query['shop-id']) || !\is_string($query['shop-id'])) {
            throw new MissingShopParameterException();
        }

        $shop = $this->shopRepository->getShopFromId($query['shop-id']);

        if ($shop === null) {
            throw new ShopNotFoundException($query['shop-id']);
        }

        $this->requestVerifier->authenticateGetRequest($request, $shop);

        return $shop;
    }

    private function resolveFromAppShopIdHeader(RequestInterface $request): ShopInterface
    {
        $shopId = $request->getHeaderLine(self::SHOPWARE_APP_SHOP_ID);
        $shop = $this->shopRepository->getShopFromId($shopId);

        if ($shop === null) {
            throw new ShopNotFoundException($shopId);
        }

        if ($shop->getShopSecret() === '' || $shop->getShopId() === '') {
            throw new ShopNotFoundException($shop->getShopId());
        }

        $this->requestVerifier->authenticateStorefrontRequest($request, $shop->getShopId(), $shop);

        return $shop;
    }
}
