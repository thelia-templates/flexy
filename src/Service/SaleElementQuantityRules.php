<?php

declare(strict_types=1);

/*
 * This file is part of the Thelia package.
 * http://www.thelia.net
 *
 * (c) OpenStudio <info@thelia.net>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FlexyBundle\Service;

use FlexyBundle\DTO\QuantityRuleDTO;
use Thelia\Core\Security\SecurityContext;
use Thelia\Domain\Catalog\Quantity\InvalidQuantityRuleException;
use Thelia\Domain\Catalog\Quantity\QuantityRule;
use Thelia\Domain\Catalog\Quantity\QuantityRuleResolver;
use Thelia\Model\Customer;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsQuery;

/**
 * @phpstan-type QuantityRuleArray array{minQuantity: float, quantityStep: float, quantityDecimals: int, unitQuantity: float|null, referenceUnitQuantity: float|null, unitCode: string|null, maxQuantity: float|null, packagingQuantity: float|null, packagingCode: string|null, packagingLabel: string|null}
 */
final readonly class SaleElementQuantityRules
{
    public function __construct(
        private ?SecurityContext $securityContext = null,
        private ?QuantityRuleResolver $quantityRuleResolver = null,
    ) {
    }

    /**
     * @return array<int, QuantityRuleArray> by sale element id
     */
    public function ofProduct(int $productId): array
    {
        if ($productId <= 0 || !class_exists(QuantityRule::class)) {
            return [];
        }

        return $this->ofMany(ProductSaleElementsQuery::create()->filterByProductId($productId)->find(), $this->sessionCustomer());
    }

    /**
     * @param list<int> $saleElementIds
     *
     * @return array<int, QuantityRuleArray> by sale element id
     */
    public function ofSaleElements(array $saleElementIds): array
    {
        if ([] === $saleElementIds || !class_exists(QuantityRule::class)) {
            return [];
        }

        return $this->ofMany(ProductSaleElementsQuery::create()->filterById($saleElementIds)->find(), $this->sessionCustomer());
    }

    /**
     * @param iterable<ProductSaleElements> $saleElements
     *
     * @return array<int, QuantityRuleArray> by sale element id
     */
    public function ofMany(iterable $saleElements, ?Customer $customer): array
    {
        if (!class_exists(QuantityRule::class)) {
            return [];
        }

        $byId = [];

        foreach ($saleElements as $saleElement) {
            $byId[(int) $saleElement->getId()] = $saleElement;
        }

        if ([] === $byId) {
            return [];
        }

        $resolved = $this->resolved($byId, $customer);
        $rules = [];

        foreach ($byId as $id => $saleElement) {
            $rule = $resolved[$id] ?? $this->catalogRuleOf($saleElement);

            if (null !== $rule) {
                $rules[$id] = self::toArray($rule);
            }
        }

        return $rules;
    }

    /**
     * @return QuantityRuleArray|null
     */
    public function ofSaleElement(ProductSaleElements $saleElement, ?Customer $customer = null): ?array
    {
        return $this->ofMany([$saleElement], $customer ?? $this->sessionCustomer())[(int) $saleElement->getId()] ?? null;
    }

    /**
     * @param array<int, ProductSaleElements> $byId
     *
     * @return array<int, QuantityRule>
     */
    private function resolved(array $byId, ?Customer $customer): array
    {
        if (null === $this->quantityRuleResolver) {
            return [];
        }

        try {
            return $this->quantityRuleResolver->rulesFor($byId, $customer);
        } catch (InvalidQuantityRuleException) {
            $rules = [];

            foreach ($byId as $id => $saleElement) {
                try {
                    $rules[$id] = $this->quantityRuleResolver->ruleFor($saleElement, $customer);
                } catch (InvalidQuantityRuleException) {
                }
            }

            return $rules;
        }
    }

    private function catalogRuleOf(ProductSaleElements $saleElement): ?QuantityRule
    {
        try {
            return method_exists(QuantityRule::class, 'ofCatalog')
                ? QuantityRule::ofCatalog($saleElement)
                : QuantityRule::fromProductSaleElements($saleElement);
        } catch (InvalidQuantityRuleException) {
            return null;
        }
    }

    /**
     * @return QuantityRuleArray
     */
    private static function toArray(QuantityRule $rule): array
    {
        $packagingCode = property_exists($rule, 'packagingCode') ? $rule->packagingCode : null;

        return (new QuantityRuleDTO(
            minQuantity: $rule->minQuantity,
            step: $rule->step,
            decimals: $rule->decimals,
            unitQuantity: $rule->unitQuantity,
            referenceUnitQuantity: $rule->referenceUnitQuantity,
            unitCode: $rule->unitCode?->value,
            maxQuantity: property_exists($rule, 'maxQuantity') ? $rule->maxQuantity : null,
            packagingQuantity: property_exists($rule, 'packagingQuantity') ? $rule->packagingQuantity : null,
            packagingCode: $packagingCode?->value,
            packagingLabel: $packagingCode?->label(),
        ))->toArray();
    }

    private function sessionCustomer(): ?Customer
    {
        $customer = $this->securityContext?->getCustomerUser();

        return $customer instanceof Customer ? $customer : null;
    }
}
