<?php

declare(strict_types=1);

namespace Shopware\App\SDK\Authentication;

use Lcobucci\Clock\SystemClock;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\JwtFacade;
use Lcobucci\JWT\Signer\Hmac\Sha256;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Token\DataSet;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\Token\RegisteredClaims;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Validation\Constraint\IssuedBy;
use Lcobucci\JWT\Validation\Constraint\PermittedFor;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Constraint\StrictValidAt;
use Lcobucci\JWT\Validation\ConstraintViolation;
use Lcobucci\JWT\Validation\RequiredConstraintsViolated;
use Psr\Clock\ClockInterface;
use Shopware\App\SDK\Context\AclToken\AclToken;
use Shopware\App\SDK\Exception\ShopNotFoundException;

class AclTokenVerifier
{
    public function __construct(
        private readonly ClockInterface $clock = new SystemClock(new \DateTimeZone('UTC')),
    ) {
    }

    /**
     * @param non-empty-string $token
     * @throws \Lcobucci\JWT\Exception when the token is not a well-formed JWT
     * @throws RequiredConstraintsViolated when the issuer claim is not a string
     */
    public static function getUnverifiedShopId(string $token): string
    {
        $jwt = (new Parser(new JoseEncoder()))->parse($token);
        \assert($jwt instanceof UnencryptedToken);

        return self::stringClaim($jwt->claims(), RegisteredClaims::ISSUER);
    }

    /**
     * @param non-empty-string $token
     * @throws RequiredConstraintsViolated when the signature, the constraints or the claims are not valid
     * @throws ShopNotFoundException when the shop id or the secret is empty
     * @throws \Lcobucci\JWT\Exception when the token is not a well-formed JWT
     */
    public function verify(string $token, string $secret, string $shopId, string $appName): AclToken
    {
        if ($secret === '' || $shopId === '') {
            throw new ShopNotFoundException($shopId);
        }

        $claims = (new JwtFacade())->parse(
            $token,
            new SignedWith(new Sha256(), InMemory::plainText($secret)),
            new StrictValidAt($this->clock),
            new IssuedBy($shopId),
            new PermittedFor('app:' . $appName),
        )->claims();

        foreach (['shopId' => $shopId, 'appName' => $appName] as $name => $expected) {
            if (self::stringClaim($claims, $name) !== $expected) {
                throw self::invalidClaim($name);
            }
        }

        $userId = self::stringClaim($claims, RegisteredClaims::SUBJECT);
        $permissions = $claims->get('permissions');

        if ($userId === '') {
            throw self::invalidClaim(RegisteredClaims::SUBJECT);
        }

        if (!\is_array($permissions) || !\array_is_list($permissions) || \array_filter($permissions, '\is_string') !== $permissions) {
            throw self::invalidClaim('permissions');
        }

        $expiresAt = $claims->get(RegisteredClaims::EXPIRATION_TIME);
        \assert($expiresAt instanceof \DateTimeImmutable);

        /** @var list<string> $permissions */
        return new AclToken(
            $shopId,
            self::stringClaim($claims, 'shopUrl'),
            $appName,
            self::stringClaim($claims, 'appVersion'),
            $userId,
            self::stringClaim($claims, 'integrationId'),
            $permissions,
            $expiresAt,
        );
    }

    /**
     * @param non-empty-string $name
     * @throws RequiredConstraintsViolated
     */
    private static function stringClaim(DataSet $claims, string $name): string
    {
        $value = $claims->get($name);

        if (!\is_string($value)) {
            throw self::invalidClaim($name);
        }

        return $value;
    }

    private static function invalidClaim(string $name): RequiredConstraintsViolated
    {
        return RequiredConstraintsViolated::fromViolations(
            new ConstraintViolation(\sprintf('The claim "%s" is missing or invalid', $name))
        );
    }
}
