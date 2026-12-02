<?php

declare(strict_types=1);

namespace Shopware\App\SDK\Authentication;

use Lcobucci\Clock\SystemClock;
use Lcobucci\JWT\Validation\RequiredConstraintsViolated;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Shopware\App\SDK\AppConfiguration;
use Shopware\App\SDK\Context\AclToken\AclToken;
use Shopware\App\SDK\Exception\ShopNotFoundException;
use Shopware\App\SDK\Exception\SignatureInvalidException;
use Shopware\App\SDK\Exception\SignatureNotFoundException;
use Shopware\App\SDK\Shop\ShopInterface;

class DualSignatureRequestVerifier
{
    private const INFLIGHT_ALLOWANCE = 60; // 1 minute

    private const SHOPWARE_SHOP_SIGNATURE_PREVIOUS_HEADER = 'shopware-shop-signature-previous';

    private readonly ClockInterface $clock;

    public function __construct(
        private readonly RequestVerifier $primaryVerifier = new RequestVerifier(),
        ?ClockInterface $clock = null,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly AclTokenVerifier $aclTokenVerifier = new AclTokenVerifier()
    ) {
        $this->clock = $clock ?? new SystemClock(new \DateTimeZone('UTC'));
    }

    /**
     * @throws SignatureInvalidException
     * @throws SignatureNotFoundException
     */
    public function authenticatePostRequest(RequestInterface $request, ShopInterface $shop): void
    {
        try {
            $this->primaryVerifier->authenticatePostRequest($request, $shop->getShopSecret());
        } catch (SignatureInvalidException $exception) {
            $this->authenticateWithPreviousSecret($request, $shop, $exception, function (RequestInterface $request, string $secret): void {
                $this->primaryVerifier->authenticatePostRequest($request, $secret);
            });
        }
    }

    /**
     * @throws SignatureInvalidException
     * @throws SignatureNotFoundException
     */
    public function authenticateGetRequest(RequestInterface $request, ShopInterface $shop): void
    {
        try {
            $this->primaryVerifier->authenticateGetRequest($request, $shop->getShopSecret());
        } catch (SignatureInvalidException $exception) {
            $this->authenticateWithPreviousSecret($request, $shop, $exception, function (RequestInterface $request, string $secret): void {
                $this->primaryVerifier->authenticateGetRequest($request, $secret);
            });
        }
    }

    /**
     * @throws SignatureInvalidException
     * @throws SignatureNotFoundException
     * @throws RequiredConstraintsViolated thrown by JWT validation on the signed storefront URL
     */
    public function authenticateStorefrontRequest(RequestInterface $request, string $shopId, ShopInterface $shop): void
    {
        try {
            $this->primaryVerifier->authenticateStorefrontRequest($request, $shopId, $shop->getShopSecret());
        } catch (RequiredConstraintsViolated $exception) {
            $this->authenticateWithPreviousSecret($request, $shop, $exception, function (RequestInterface $request, string $secret) use ($shopId): void {
                $this->primaryVerifier->authenticateStorefrontRequest($request, $shopId, $secret);
            });
        }
    }

    /**
     * @param non-empty-string $token
     * @throws RequiredConstraintsViolated thrown by JWT validation of the Administration ACL token
     * @throws ShopNotFoundException
     * @throws \Lcobucci\JWT\Exception when the token is not a well-formed JWT
     */
    public function authenticateAclToken(RequestInterface $request, string $token, ShopInterface $shop, string $appName): AclToken
    {
        try {
            return $this->aclTokenVerifier->verify($token, $shop->getShopSecret(), $shop->getShopId(), $appName);
        } catch (RequiredConstraintsViolated $exception) {
            return $this->authenticateWithPreviousSecret($request, $shop, $exception, function (RequestInterface $request, string $secret) use ($token, $shop, $appName): AclToken {
                return $this->aclTokenVerifier->verify($token, $secret, $shop->getShopId(), $appName);
            });
        }
    }

    /**
     * Authenticate with the previous secret during the rotation window. Past the allowance the request is
     * rejected; but if the rotated-out secret still matches, we log how late it arrived so the allowance —
     * a heuristic — can be tuned against real traffic.
     *
     * @template T
     * @param callable(RequestInterface, string): T $authenticator
     * @return T
     * @throws SignatureInvalidException
     * @throws RequiredConstraintsViolated when the rethrown $exception originates from JWT validation
     */
    private function authenticateWithPreviousSecret(
        RequestInterface $request,
        ShopInterface $shop,
        SignatureInvalidException|RequiredConstraintsViolated $exception,
        callable $authenticator
    ): mixed {
        $rotatedAt = $shop->getSecretsRotatedAt();
        $previousSecret = $shop->getPreviousShopSecret();

        if ($previousSecret === null || $rotatedAt === null) {
            throw $exception;
        }

        $allowanceEnd = $rotatedAt->modify(sprintf('+%d seconds', self::INFLIGHT_ALLOWANCE));
        $now = $this->clock->now();

        if ($now >= $allowanceEnd) {
            // The HMAC is cheap, so we still check: a match is a valid request that arrived late. Log how far
            // past the window it is (to tune the allowance), then reject. A non-match throws and stays silent.
            $authenticator($request, $previousSecret);

            $this->logger->info('Request signed with the rotated-out secret arrived after the in-flight allowance', [
                'shop-id' => $shop->getShopId(),
                'secrets-rotated-at' => $rotatedAt->format(\DateTimeInterface::ATOM),
                'inflight-allowance-seconds' => self::INFLIGHT_ALLOWANCE,
                'seconds-after-rotation' => $now->getTimestamp() - $rotatedAt->getTimestamp(),
                'shopware-version' => self::incomingShopwareVersion($request),
            ]);

            throw $exception;
        }

        return $authenticator($request, $previousSecret);
    }

    /**
     * The Shopware version that sent the request — the `sw-version` header on webhook (POST) requests,
     * or the `sw-version` query parameter on signed GET requests. Null when absent.
     */
    private static function incomingShopwareVersion(RequestInterface $request): ?string
    {
        $header = $request->getHeaderLine('sw-version');
        if ($header !== '') {
            return $header;
        }

        \parse_str($request->getUri()->getQuery(), $query);
        $version = $query['sw-version'] ?? null;

        return \is_string($version) && $version !== '' ? $version : null;
    }

    /**
     * Authenticate registration confirmation request
     *
     * For NEW shops: verifies only with the current secret (standard header)
     * For OLD shops (re-registration): verifies with pending secret (standard header) AND optionally current secret (previous header) if double signature is enforced
     *
     * @throws SignatureInvalidException
     * @throws SignatureNotFoundException
     */
    public function authenticateRegistrationConfirmation(RequestInterface $request, ShopInterface $shop, AppConfiguration $appConfiguration): void
    {
        $pendingSecret = $shop->getPendingShopSecret();
        // Missing registration step, during registration confirmation the pending secret must be set.
        if ($pendingSecret === null) {
            throw new SignatureInvalidException($request, verificationStage: 'missing-pending-secret');
        }

        // New registration: that is not yet confirmed from shop, verify with secret shared during registration handshake is sufficient.
        $this->verifyLeg('pending-secret', fn () => $this->primaryVerifier->authenticatePostRequest($request, $pendingSecret));

        if (! $shop->isRegistrationConfirmed()) {
            return;
        }

        // OLD SHOP RE-REGISTRATION: If double signature is enforced, also verify with OLD current secret (the secret that the shop is actively using).
        if ($this->shouldEnforceDoubleSignatureForRegisterConfirm($appConfiguration, $shop, $request)) {
            $this->verifyLeg('previous-signature', fn () => $this->primaryVerifier->authenticatePostRequest($request, $shop->getShopSecret(), self::SHOPWARE_SHOP_SIGNATURE_PREVIOUS_HEADER));
        }
    }

    /**
     * Authenticate registration request
     *
     * For NEW shops: verifies only with the app secret
     * For OLD shops (re-registration): verifies with app secret AND current shop secret
     *
     * @throws SignatureInvalidException
     * @throws SignatureNotFoundException
     */
    public function authenticateRegistrationRequest(
        RequestInterface $request,
        AppConfiguration $appConfiguration,
        ?ShopInterface $shop = null
    ): void {
        // Always verify app signature first
        $this->verifyLeg('app-signature', fn () => $this->primaryVerifier->authenticateRegistrationRequest($request, $appConfiguration->getAppSecret()));

        // If there's a confirmed registration and double signature is enforced, also verify with shop's current secret
        if ($shop?->isRegistrationConfirmed() === true && $this->shouldEnforceDoubleSignatureForRegister($appConfiguration, $shop, $request)) {
            $this->verifyLeg('shop-signature', fn () => $this->primaryVerifier->authenticateRegistrationRequestWithShopSignature($request, $shop->getShopSecret()));
        }
    }

    /**
     * Run one verification leg; on failure, re-tag the exception with the leg that produced it (a non-secret
     * label for the registration log), keeping the original as `previous`.
     *
     * @param callable(): void $leg
     */
    private function verifyLeg(string $stage, callable $leg): void
    {
        try {
            $leg();
        } catch (SignatureInvalidException|SignatureNotFoundException $e) {
            throw $e instanceof SignatureNotFoundException
                ? new SignatureNotFoundException($e->getRequest(), $e, $stage)
                : new SignatureInvalidException($e->getRequest(), $e, $stage);
        }
    }

    /**
     * @deprecated tag:v6.0.0 - Will be removed. Double signature verification will always be enforced.
     *
     * 1. If the shop has previously verified with a double signature, it must always do so
     * 2. If the shop is sending a double signature, then we should also verify it
     * 3. If the app is configured to enforce double signature, then we should force it
     */
    private function shouldEnforceDoubleSignature(
        AppConfiguration $config,
        ShopInterface $shop,
        RequestInterface $request,
        string $header
    ): bool {
        return $shop->hasVerifiedWithDoubleSignature()
            || $request->hasHeader($header)
            || $config->enforceDoubleSignature();
    }

    private function shouldEnforceDoubleSignatureForRegister(AppConfiguration $config, ShopInterface $shop, RequestInterface $request): bool
    {
        return $this->shouldEnforceDoubleSignature($config, $shop, $request, RequestVerifier::SHOPWARE_SHOP_SIGNATURE_HEADER);
    }

    private function shouldEnforceDoubleSignatureForRegisterConfirm(AppConfiguration $config, ShopInterface $shop, RequestInterface $request): bool
    {
        return $this->shouldEnforceDoubleSignature($config, $shop, $request, self::SHOPWARE_SHOP_SIGNATURE_PREVIOUS_HEADER);
    }

}
