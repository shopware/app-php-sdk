<?php

declare(strict_types=1);

namespace Shopware\App\SDK\Context\SalesChannelContext;

use Shopware\App\SDK\Context\ArrayStruct;
use Shopware\App\SDK\Context\Trait\CustomFieldsAware;

class Country extends ArrayStruct
{
    use CustomFieldsAware;

    public function getId(): string
    {
        \assert(is_string($this->data['id']));
        return $this->data['id'];
    }

    public function getName(): string
    {
        \assert(is_string($this->data['name']));
        return $this->data['name'];
    }

    /**
     * @deprecated tag:v6.0.0 - Will return null instead of an empty string when the country has no ISO code
     */
    public function getIso(): string
    {
        $iso = $this->data['iso'] ?? '';
        \assert(is_string($iso));
        return $iso;
    }

    /**
     * @deprecated tag:v6.0.0 - Will return null instead of an empty string when the country has no ISO3 code
     */
    public function getIso3(): string
    {
        $iso = $this->data['iso3'] ?? '';
        \assert(is_string($iso));
        return $iso;
    }

    public function getCustomerTax(): TaxInfo
    {
        \assert(is_array($this->data['customerTax']));
        return new TaxInfo($this->data['customerTax']);
    }

    public function getCompanyTax(): TaxInfo
    {
        \assert(is_array($this->data['companyTax']));
        return new TaxInfo($this->data['companyTax']);
    }
}
