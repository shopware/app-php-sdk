<?php

declare(strict_types=1);

namespace Shopware\App\SDK\Tests\Authentication\_fixtures;

class AclTokenFactory
{
    public const SECRET = 'acl-token-secret-0123456789abcdef0123456789abcdef0123456789abcdef';

    public const SHOP_ID = 'shop-1';

    public const APP_NAME = 'MyApp';

    public const NOW = 1781524800;

    /**
     * @param array<string, mixed> $claims Claims replacing the defaults, null removes a claim
     */
    public static function create(array $claims = [], string $secret = self::SECRET, string $algorithm = 'HS256'): string
    {
        $claims = \array_filter(\array_merge([
            'iss' => self::SHOP_ID,
            'aud' => 'app:' . self::APP_NAME,
            'sub' => 'user-1',
            'iat' => self::NOW,
            'nbf' => self::NOW,
            'exp' => self::NOW + 300,
            'jti' => 'jti-1',
            'shopId' => self::SHOP_ID,
            'shopUrl' => 'https://shop.example.com',
            'appName' => self::APP_NAME,
            'appVersion' => '1.0.0',
            'integrationId' => 'integration-1',
            'permissions' => ['product:read', 'order:read'],
        ], $claims), static fn (mixed $claim): bool => $claim !== null);

        $signingInput = self::encode(['typ' => 'JWT', 'alg' => $algorithm]) . '.' . self::encode($claims);
        $signature = match ($algorithm) {
            'HS256' => \hash_hmac('sha256', $signingInput, $secret, true),
            'HS384' => \hash_hmac('sha384', $signingInput, $secret, true),
            default => '',
        };

        return $signingInput . '.' . self::base64Url($signature);
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function encode(array $data): string
    {
        return self::base64Url(\json_encode($data, JSON_THROW_ON_ERROR));
    }

    private static function base64Url(string $data): string
    {
        return \rtrim(\strtr(\base64_encode($data), '+/', '-_'), '=');
    }
}
