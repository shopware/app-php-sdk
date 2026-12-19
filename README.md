# Shopware APP SDK for PHP

[![codecov](https://codecov.io/gh/shopware/app-php-sdk/branch/main/graph/badge.svg?token=3J0I167SBI)](https://codecov.io/gh/shopware/app-php-sdk)
[![PHPUnit](https://github.com/shopware/app-php-sdk/actions/workflows/phpunit.yml/badge.svg)](https://github.com/shopware/app-php-sdk/actions/workflows/phpunit.yml)
[![PHPStan](https://github.com/shopware/app-php-sdk/actions/workflows/phpstan.yml/badge.svg)](https://github.com/shopware/app-php-sdk/actions/workflows/phpstan.yml)
[![PHP CS Fixer](https://github.com/shopware/app-php-sdk/actions/workflows/php-cs-fixer.yml/badge.svg)](https://github.com/shopware/app-php-sdk/actions/workflows/php-cs-fixer.yml)
[![Mutation testing badge](https://img.shields.io/endpoint?style=flat&url=https%3A%2F%2Fbadge-api.stryker-mutator.io%2Fgithub.com%2Fshopware%2Fapp-php-sdk%2Fmain)](https://dashboard.stryker-mutator.io/reports/github.com/shopware/app-php-sdk/main)

This SDK is independent of any Framework. It uses PSR Request/Response/HttpClient to be usable cross framework.

## Features

- Registration flow
- Lifecycle handling (app activated, deactivated, uninstalled)
- Convert actions (Webhook, ActionButton, Payment, ...) into structs
- Verification of the Administration ACL token sent by app iframes
- Framework agnostic (PSR Request/Response/HttpClient/Repository)
- Events

## Administration ACL token

An app iframe in the Administration can request a signed, short-lived token with `sw.context.getAclToken()` of the Meteor Admin SDK and send it to its backend in the `x-shopware-auth` header. The backend verifies the token locally with the shop secret, no call to the shop is needed. The token is a snapshot of the permissions the Administration user has for the app, not a login.

```php
use Shopware\App\SDK\Exception\ShopNotFoundException;
use Shopware\App\SDK\Exception\SignatureInvalidException;
use Shopware\App\SDK\Exception\SignatureNotFoundException;

try {
    $action = $shopResolver->resolveAclToken($request, 'MyApp');
} catch (SignatureNotFoundException|SignatureInvalidException|ShopNotFoundException) {
    // respond with 401
}

$shop = $action->shop;

if (!$action->aclToken->hasPermission('product:read')) {
    // respond with 403
}

$userId = $action->aclToken->userId;
```

`resolveAclToken()` reads the header, loads the shop of the token and verifies it, also against the previous shop secret during a secret rotation. A raw token can be verified with `AclTokenVerifier::verify($token, $shop->getShopSecret(), $shop->getShopId(), 'MyApp')`.

## Symfony Bundle

If you are using Symfony, you can use the [Symfony Bundle](https://github.com/shopware/AppBundle) to integrate the SDK. To get started with it, refer to the below documentation.

## Documentation

- [Getting Started](https://developer.shopware.com/docs/guides/plugins/apps/app-sdks/php/01-getting_started)
- [Lifecycle](https://developer.shopware.com/docs/guides/plugins/apps/app-sdks/php/02-lifecycle)
- [Context](https://developer.shopware.com/docs/guides/plugins/apps/app-sdks/php/03-context)
- [Signing](https://developer.shopware.com/docs/guides/plugins/apps/app-sdks/php/04-signing)
- [HTTP Client](https://developer.shopware.com/docs/guides/plugins/apps/app-sdks/php/05-http-client)
- [Events](https://developer.shopware.com/docs/guides/plugins/apps/app-sdks/php/06-events)

## Example

Checkout the [example project](./examples) for a simple working example.
