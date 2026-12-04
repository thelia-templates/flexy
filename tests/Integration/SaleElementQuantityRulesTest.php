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

namespace FlexyBundle\Tests\Integration;

use FlexyBundle\DTO\QuantityRuleDTO;
use FlexyBundle\Service\SaleElementQuantityRules;
use Propel\Runtime\Propel;
use Thelia\Core\Security\SecurityContext;
use Thelia\Domain\Catalog\Quantity\PackagingCode;
use Thelia\Domain\Catalog\Quantity\QuantityConstraints;
use Thelia\Domain\Catalog\Quantity\QuantityRule;
use Thelia\Domain\Catalog\Quantity\QuantityRuleResolver;
use Thelia\Domain\Customer\Service\CustomerGroupResolver;
use Thelia\Domain\Pricing\CatalogActivityProbe;
use Thelia\Model\Customer;
use Thelia\Model\Map\ProductSaleElementsTableMap;
use Thelia\Model\Map\ProductTableMap;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Model\QuantityRule as QuantityRuleModel;
use Thelia\Model\QuantityRuleAssignment;
use Thelia\Model\QuantityRuleItem;
use Thelia\Test\IntegrationTestCase;

final class SaleElementQuantityRulesTest extends IntegrationTestCase
{
    protected function setUp(): void
    {
        if (!class_exists(QuantityRule::class)) {
            self::markTestSkipped('This core has no quantity rules.');
        }

        parent::setUp();
    }

    public function testEachSaleElementOfTheProductComesWithItsRule(): void
    {
        $factory = $this->createFixtureFactory();
        $product = $factory->product($factory->category(), $factory->taxRule(), $factory->currency());
        $lot = $factory->productSaleElement($product, ['minQuantity' => 2, 'quantityStep' => 6]);
        $weight = $factory->productSaleElement($product, ['quantityStep' => 0.25, 'quantityDecimals' => 2, 'unitQuantity' => 0.75, 'referenceUnitQuantity' => 1, 'unitCode' => 'kg']);
        $plain = $factory->productSaleElement($product);

        $rules = (new SaleElementQuantityRules())->ofProduct((int) $product->getId());

        foreach ([$lot, $weight, $plain] as $saleElement) {
            self::assertArrayHasKey((int) $saleElement->getId(), $rules);
        }

        self::assertSame(6.0, QuantityRuleDTO::fromArray($rules[(int) $lot->getId()])->smallestQuantity());
        self::assertSame(
            ['minQuantity' => 1.0, 'quantityStep' => 0.25, 'quantityDecimals' => 2, 'unitQuantity' => 0.75, 'referenceUnitQuantity' => 1.0, 'unitCode' => 'kg', 'maxQuantity' => null, 'packagingQuantity' => null, 'packagingCode' => null, 'packagingLabel' => null],
            $rules[(int) $weight->getId()],
        );
        self::assertEquals(new QuantityRuleDTO(), QuantityRuleDTO::fromArray($rules[(int) $plain->getId()]));
    }

    public function testASaleElementWithoutConstraintsOfItsOwnSellsByTheDefaultsOfItsProduct(): void
    {
        $saleElement = $this->saleElementInheriting(new QuantityConstraints(minQuantity: 12.0, step: 6.0));

        $rule = QuantityRuleDTO::fromArray($this->reader()->ofMany([$saleElement], null)[(int) $saleElement->getId()]);

        self::assertSame(12.0, $rule->smallestQuantity());
        self::assertSame('6', $rule->inputStep());
    }

    public function testTheMaximumAndThePackagingReachTheTheme(): void
    {
        $saleElement = $this->saleElementInheriting(new QuantityConstraints(step: 6.0, maxQuantity: 48.0, packagingQuantity: 12.0, packagingCode: PackagingCode::CARTON));

        $rule = QuantityRuleDTO::fromArray($this->reader()->ofMany([$saleElement], null)[(int) $saleElement->getId()]);

        self::assertSame(48.0, $rule->largestQuantity());
        self::assertSame(12.0, $rule->packagingQuantity);
        self::assertSame('carton', $rule->packagingCode);
        self::assertNotNull($rule->packagingName());
        self::assertFalse($rule->entersPackages(), 'six is sold: half a carton is no whole number of cartons');
    }

    public function testTheRuleOfTheCustomerReplacesTheCatalogForThemOnly(): void
    {
        $saleElement = $this->saleElementInheriting(new QuantityConstraints());
        $customer = $this->createFixtureFactory()->customer($this->createFixtureFactory()->customerTitle());
        $this->assignToCustomer($saleElement, new QuantityConstraints(minQuantity: 100.0), $customer);

        $forTheCustomer = QuantityRuleDTO::fromArray($this->reader()->ofMany([$saleElement], $customer)[(int) $saleElement->getId()]);
        $forAnybody = QuantityRuleDTO::fromArray($this->reader()->ofMany([$saleElement], null)[(int) $saleElement->getId()]);

        self::assertSame(100.0, $forTheCustomer->smallestQuantity());
        self::assertSame(1.0, $forAnybody->smallestQuantity());
    }

    public function testTheSessionCustomerIsTheOneTheSheetReadsFor(): void
    {
        $saleElement = $this->saleElementInheriting(new QuantityConstraints());
        $customer = $this->createFixtureFactory()->customer($this->createFixtureFactory()->customerTitle());
        $this->assignToCustomer($saleElement, new QuantityConstraints(minQuantity: 100.0), $customer);

        $securityContext = $this->createStub(SecurityContext::class);
        $securityContext->method('getCustomerUser')->willReturn($customer);

        $rules = (new SaleElementQuantityRules($securityContext, $this->getService(QuantityRuleResolver::class)))->ofSaleElements([(int) $saleElement->getId()]);

        self::assertSame(100.0, QuantityRuleDTO::fromArray($rules[(int) $saleElement->getId()])->smallestQuantity());
    }

    public function testTheRulesOfManyLinesAreReadTogether(): void
    {
        $customer = $this->createFixtureFactory()->customer($this->createFixtureFactory()->customerTitle());
        $saleElements = [];

        for ($line = 0; $line < 4; ++$line) {
            $saleElements[] = $this->saleElementInheriting(new QuantityConstraints());
        }

        $this->assignToCustomer($saleElements[0], new QuantityConstraints(minQuantity: 100.0), $customer);

        self::assertSame(
            $this->queriesToRead([$saleElements[0]->getId()], $customer),
            $this->queriesToRead(array_map(static fn (ProductSaleElements $saleElement): int => (int) $saleElement->getId(), $saleElements), $customer),
            'Four lines of four products cost what one line costs.',
        );
    }

    public function testAProductThatDoesNotExistHasNoRule(): void
    {
        $reader = new SaleElementQuantityRules();

        self::assertSame([], $reader->ofProduct(0));
        self::assertSame([], $reader->ofProduct(\PHP_INT_MAX));
    }

    /**
     * @param list<int> $saleElementIds
     */
    private function queriesToRead(array $saleElementIds, Customer $customer): int
    {
        $wasPooling = Propel::isInstancePoolingEnabled();
        Propel::enableInstancePooling();
        ProductTableMap::clearInstancePool();
        ProductSaleElementsTableMap::clearInstancePool();
        $this->forget();
        $this->getService(CatalogActivityProbe::class)->read();
        $this->getService(CustomerGroupResolver::class)->groupIdOf($customer);
        $saleElements = ProductSaleElementsQuery::create()->filterById($saleElementIds)->find();
        $connection = Propel::getConnection('TheliaMain');
        $connection->useDebug(true);

        try {
            $before = $connection->getQueryCount();
            $this->reader()->ofMany($saleElements, $customer);

            return $connection->getQueryCount() - $before;
        } finally {
            $connection->useDebug(false);

            if (!$wasPooling) {
                Propel::disableInstancePooling();
            }
        }
    }

    private function reader(): SaleElementQuantityRules
    {
        return new SaleElementQuantityRules(null, $this->getService(QuantityRuleResolver::class));
    }

    private function saleElementInheriting(QuantityConstraints $productConstraints): ProductSaleElements
    {
        $factory = $this->createFixtureFactory();
        $product = $factory->product($factory->category(), $factory->taxRule(), $factory->currency());
        $productConstraints->applyToProduct($product);
        $product->save();
        $saleElement = $product->getDefaultSaleElements();
        (new QuantityConstraints())->applyToProductSaleElements($saleElement);
        $saleElement->save();
        $this->forget();

        return $saleElement;
    }

    private function assignToCustomer(ProductSaleElements $saleElement, QuantityConstraints $constraints, Customer $customer): void
    {
        $rule = (new QuantityRuleModel())->setCode('flexy-'.$saleElement->getId())->setPriority(100)->setActive(1);
        $rule->save();
        $item = (new QuantityRuleItem())->setProductSaleElementsId($saleElement->getId())->setQuantityRuleId($rule->getId());
        $constraints->applyToQuantityRuleItem($item);
        $item->save();
        (new QuantityRuleAssignment())->setQuantityRuleId($rule->getId())->setCustomerId($customer->getId())->save();
        $this->forget();
    }

    private function forget(): void
    {
        $this->getService(QuantityRuleResolver::class)->reset();
        $this->getService(CatalogActivityProbe::class)->reset();
        $this->getService(CustomerGroupResolver::class)->reset();
    }
}
