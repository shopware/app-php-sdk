<?php

declare(strict_types=1);

namespace Shopware\App\SDK\Context\AclToken;

use Shopware\App\SDK\Shop\ShopInterface;

class AclTokenAction
{
    public function __construct(
        public readonly ShopInterface $shop,
        public readonly AclToken $aclToken,
    ) {
    }
}
