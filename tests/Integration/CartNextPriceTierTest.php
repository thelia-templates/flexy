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

use FlexyBundle\DTO\CartItemDto;
use FlexyBundle\Service\CartNextPriceTier;
use Symfony\UX\TwigComponent\ComponentRendererInterface;
use Thelia\Core\Security\SecurityContext;
use Thelia\Domain\Cart\DTO\PricedCartLine;
use Thelia\Domain\Cart\Service\CartLineSupplementProviderInterface;
use Thelia\Domain\Catalog\Product\ProductTaxedPriceResolver;
use Thelia\Domain\Pricing\PriceVisibility\PriceTierPublisher;
use Thelia\Domain\Taxation\TaxEngine\TaxType\FixAmountTaxType;
use Thelia\Model\Cart as CartModel;
use Thelia\Model\CartItem as CartItemModel;
use Thelia\Model\CartQuery;
use Thelia\Model\Country;
use Thelia\Model\Currency;
use Thelia\Model\CurrencyQuery;
use Thelia\Model\Customer;
use Thelia\Model\CustomerGroupQuery;
use Thelia\Model\PriceList;
use Thelia\Model\PriceListAssignment;
use Thelia\Model\PriceListItem;
use Thelia\Model\Product;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\TaxRule;
use Thelia\Model\TaxRuleCountry;
use Thelia\Test\IntegrationTestCase;
use Thelia\Test\Trait\RecordsSqlQueries;

/**
 * Under a line whose sale element has quantity tiers, the cart says how many more units bring the next
 * tier and at what unit price: tiers 5 -> 90 and 10 -> 85 give "2 more for 90" at 3 units, "3 more for 85" at 7,
 * nothing from 10 on, nothing for a sale element without tiers, a gift, a pack or a subscription line.
 */
final class CartNextPriceTierTest extends IntegrationTestCase
{
    use RecordsSqlQueries;

    private CartModel $cart;
    private Currency $currency;

    protected function setUp(): void
    {
        parent::setUp();

        $factory = $this->createFixtureFactory();
        $this->currency = CurrencyQuery::create()->findOneByByDefault(1) ?? $factory->currency(['byDefault' => 1]);
        $this->cart = $factory->cart(null, ['currency' => $this->currency]);
        static::getContainer()->get('request_stack')->getMainRequest()->getSession()
            ->setSessionCart(CartQuery::create()->findPk($this->cart->getId()));
    }

    public function testBeforeTheFirstTierTheFirstTierIsAnnounced(): void
    {
        $this->line($this->productWithTiers(), 3);

        $item = $this->cartItems()[0];

        self::assertSame(2, $item->nextTierMissing);
        self::assertSame(90.0, $item->nextTierPrice);
        self::assertStringContainsString('From 5: €108.00', $this->text($item));
        self::assertStringContainsString('each (2 more)', $this->text($item));
    }

    public function testBetweenTwoTiersTheSecondOneIsAnnounced(): void
    {
        $this->line($this->productWithTiers(), 7);

        $item = $this->cartItems()[0];

        self::assertSame(3, $item->nextTierMissing);
        self::assertSame(85.0, $item->nextTierPrice);
    }

    public function testAtTheLastTierNothingIsAnnounced(): void
    {
        $product = $this->productWithTiers();
        $this->line($product, 10);

        self::assertSame(0, $this->cartItems()[0]->nextTierMissing);
        self::assertStringNotContainsString('data-cart-item-next-tier', $this->html($this->cartItems()[0]));

        $this->cart->getCartItems()->getFirst()->setQuantity(12.0)->save($this->getPropelConnection());

        self::assertSame(0, $this->cartItems()[0]->nextTierMissing);
    }

    public function testOneUnitMissingSaysTheTierItReachesAndNotAStockWarning(): void
    {
        $this->line($this->productWithTiers(), 4);

        self::assertSame(1, $this->cartItems()[0]->nextTierMissing);
        self::assertStringContainsString('From 5: €108.00', $this->text($this->cartItems()[0]));
        self::assertStringContainsString('each (1 more)', $this->text($this->cartItems()[0]));
        self::assertStringNotContainsString('Only one more', $this->text($this->cartItems()[0]));
    }

    public function testASaleElementWithoutTiersAnnouncesNothing(): void
    {
        $factory = $this->createFixtureFactory();
        $product = $factory->product($factory->category(), $factory->taxRule(), $this->currency, ['basePrice' => 100.0, 'baseQuantity' => 100]);
        $this->line($product, 3);

        $item = $this->cartItems()[0];

        self::assertSame(0, $item->nextTierMissing);
        self::assertStringNotContainsString('data-cart-item-next-tier', $this->html($item));
    }

    public function testAGiftAnnouncesNothing(): void
    {
        $this->line($this->productWithTiers(), 3, ['isOffered' => 1]);

        self::assertSame(0, $this->cartItems()[0]->nextTierMissing);
    }

    public function testAPackLineAnnouncesNothing(): void
    {
        $line = $this->line($this->productWithTiers(), 3);
        // Written under the column: a composition that does not match a pack would be refused by the model.
        $this->writeColumn($line, 'bundle_composition', "'[]'");

        self::assertSame(0, $this->cartItems()[0]->nextTierMissing);
    }

    public function testASubscriptionLineAnnouncesNothing(): void
    {
        $line = $this->line($this->productWithTiers(), 3);

        if (!method_exists($line, 'getSubscriptionPlanId')) {
            self::markTestSkipped('This core has no subscriptions.');
        }

        $this->writeColumn($line, 'subscription_plan_id', '1');

        self::assertSame(0, $this->cartItems()[0]->nextTierMissing);
    }

    public function testTheMentionIsRecalculatedWhenTheQuantityChanges(): void
    {
        $line = $this->line($this->productWithTiers(), 3);
        $component = $this->cartComponent();

        self::assertSame(2, $component->items[0]->nextTierMissing);

        $line->setQuantity(7.0)->save($this->getPropelConnection());
        $component->refreshBeforeRender();

        self::assertSame(3, $component->items[0]->nextTierMissing);
        self::assertSame(85.0, $component->items[0]->nextTierPrice);
    }

    public function testATierThatRaisesThePriceIsNeverAnnounced(): void
    {
        $product = $this->productWithTiers([5 => '90.000000', 10 => '95.000000', 20 => '80.000000']);
        $this->line($product, 6, ['price' => '90.000000', 'promoPrice' => '90.000000']);

        $item = $this->cartItems()[0];

        self::assertSame(14, $item->nextTierMissing);
        self::assertSame(80.0, $item->nextTierPrice);
    }

    public function testBeforeTheFirstOfTiersThatRiseAgainTheFirstIsAnnounced(): void
    {
        $product = $this->productWithTiers([5 => '90.000000', 10 => '95.000000', 20 => '80.000000']);
        $this->line($product, 3);

        $item = $this->cartItems()[0];

        self::assertSame(2, $item->nextTierMissing);
        self::assertSame(90.0, $item->nextTierPrice);
    }

    public function testNothingIsAnnouncedWhenOnlyHigherPricesRemain(): void
    {
        $product = $this->productWithTiers([5 => '90.000000', 10 => '95.000000']);
        $this->line($product, 6, ['price' => '90.000000', 'promoPrice' => '90.000000']);

        self::assertSame(0, $this->cartItems()[0]->nextTierMissing);
    }

    public function testTheTiersOfAFiveProductCartAreReadTogether(): void
    {
        for ($index = 0; $index < 5; ++$index) {
            $this->line($this->productWithTiers(), 3);
        }

        $this->getService('services_resetter')->reset();
        $statements = $this->recordSqlQueries(function (): void {
            $this->cartComponent();
        });
        $tierReads = array_filter($statements, static fn (string $statement): bool => str_contains($statement, 'FROM `price_list_item`'));

        self::assertCount(1, $tierReads);
    }

    public function testEachProductAnnouncesItsOwnNextTier(): void
    {
        $first = $this->productWithTiers();
        $second = $this->productWithTiers();
        $this->line($first, 3);
        $this->line($second, 7);

        $items = $this->cartItems();

        self::assertSame([2, 3], [$items[0]->nextTierMissing, $items[1]->nextTierMissing]);
    }

    public function testALineCarryingWhatAModuleAddsAnnouncesNothing(): void
    {
        $plain = $this->line($this->productWithTiers(), 3);
        $engraved = $this->line($this->productWithTiers(), 3, ['price' => '105.000000', 'promoPrice' => '105.000000']);
        $provider = new class((int) $engraved->getId()) implements CartLineSupplementProviderInterface {
            public function __construct(private readonly int $lineId)
            {
            }

            public function supplementsOf(array $lines, Currency $currency, ?Customer $customer): array
            {
                return array_map(
                    static fn (PricedCartLine $line): float => 5.0,
                    array_filter($lines, fn (PricedCartLine $line): bool => (int) $line->line->getId() === $this->lineId),
                );
            }
        };
        $container = static::getContainer();

        $announced = (new CartNextPriceTier(
            $container->get(PriceTierPublisher::class),
            $container->get(SecurityContext::class),
            $container->get('request_stack'),
            $container->get(ProductTaxedPriceResolver::class),
            [$provider],
        ))->forLines([$plain, $engraved]);

        self::assertSame([(int) $plain->getId()], array_keys($announced));
        self::assertSame(108.0, $announced[(int) $plain->getId()]['taxedPrice']);
    }

    public function testAFixedAmountOfTaxIsAnnouncedInTheCurrencyOfTheCart(): void
    {
        $factory = $this->createFixtureFactory();
        $this->currency = $factory->currency(['code' => 'ZZD', 'symbol' => 'Z', 'rate' => 2.0, 'byDefault' => 0]);
        static::getContainer()->get('request_stack')->getMainRequest()->getSession()->setCurrency($this->currency);
        $taxRule = $factory->taxRule(['isDefault' => false]);
        $tax = $factory->tax(['type' => FixAmountTaxType::class, 'requirements' => ['amount' => '3'], 'title' => 'Eco-participation']);
        (new TaxRuleCountry())->setTaxRuleId($taxRule->getId())->setCountryId(Country::getDefaultCountry()->getId())->setTaxId($tax->getId())->setPosition(1)->save($this->getPropelConnection());
        $this->line($this->productWithTiers(taxRule: $taxRule), 3);

        self::assertSame(96.0, $this->cartItems()[0]->nextTierTaxedPrice, '90 and 3 of the default currency at the rate of 2.');
    }

    public function testAQuotedLineAnnouncesNothing(): void
    {
        $line = $this->line($this->productWithTiers(), 3);

        if (!method_exists($line, 'getQuoteItemId')) {
            self::markTestSkipped('This core has no quotes.');
        }

        // The quoted line keeps the price agreed on: the cart never prices it on a tier.
        $this->writeColumn($line, 'quote_item_id', '1');

        self::assertSame(0, $this->cartItems()[0]->nextTierMissing);
    }

    public function testTwoLinesOfTheSameCombinationCountTheirUnitsTogether(): void
    {
        $product = $this->productWithTiers();
        // The cart charges both lines the tier from 5 units: they hold 6 together.
        $this->line($product, 3, ['price' => '90.000000', 'promoPrice' => '90.000000']);
        $this->line($product, 3, ['price' => '90.000000', 'promoPrice' => '90.000000']);

        $items = $this->cartItems();

        self::assertSame([4, 4], [$items[0]->nextTierMissing, $items[1]->nextTierMissing]);
        self::assertStringContainsString('From 10:', $this->text($items[0]), 'the mention names the quantity the tier starts from, not the line plus the units missing');
    }

    public function testAGiftOfTheSameCombinationDoesNotCountTowardsTheTier(): void
    {
        $product = $this->productWithTiers();
        $this->line($product, 3, ['isOffered' => 1]);
        $this->line($product, 3);

        $items = $this->cartItems();

        self::assertSame([0, 2], [$items[0]->nextTierMissing, $items[1]->nextTierMissing]);
    }

    private function writeColumn(CartItemModel $line, string $column, string $sqlValue): void
    {
        $connection = $this->getPropelConnection();
        $connection->exec('SET FOREIGN_KEY_CHECKS = 0');
        $connection->exec(\sprintf('UPDATE cart_item SET %s = %s WHERE id = %d', $column, $sqlValue, $line->getId()));
        $connection->exec('SET FOREIGN_KEY_CHECKS = 1');
    }

    /**
     * @param array<int, string> $tiers price by minimum quantity
     */
    private function productWithTiers(array $tiers = [5 => '90.000000', 10 => '85.000000'], ?TaxRule $taxRule = null): Product
    {
        $factory = $this->createFixtureFactory();
        $product = $factory->product($factory->category(), $taxRule ?? $factory->taxRule(), $this->currency, ['basePrice' => 100.0, 'baseQuantity' => 100]);
        $pse = $product->getProductSaleElementss()->getFirst();
        \assert($pse instanceof ProductSaleElements);

        $list = (new PriceList())
            ->setCode('TIERS-'.bin2hex(random_bytes(3)))
            ->setCurrencyId($this->currency->getId())
            ->setPriority(100)
            ->setExclusive(0)
            ->setActive(1);
        $list->save($this->getPropelConnection());

        foreach ($tiers as $minimum => $price) {
            (new PriceListItem())
                ->setPriceListId($list->getId())
                ->setProductSaleElementsId($pse->getId())
                ->setMinQuantity($minimum)
                ->setPrice($price)
                ->save($this->getPropelConnection());
        }

        $group = CustomerGroupQuery::create()->findOneByIsDefault(1);
        (new PriceListAssignment())->setPriceListId($list->getId())->setCustomerGroupId($group->getId())->save($this->getPropelConnection());

        return $product;
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function line(Product $product, float $quantity, array $overrides = []): CartItemModel
    {
        return $this->createFixtureFactory()->cartItem($this->cart, $product, null, $overrides + ['quantity' => $quantity, 'price' => '100.000000', 'promoPrice' => '100.000000']);
    }

    /**
     * @return list<CartItemDto>
     */
    private function cartItems(): array
    {
        $this->getService('services_resetter')->reset();

        return $this->cartComponent()->items;
    }

    private function cartComponent(): \FlexyBundle\Components\Organisms\Cart\Base
    {
        $component = static::getContainer()->get('ux.twig_component.component_factory')->create('Organisms:Cart:Base', [])->getComponent();
        \assert($component instanceof \FlexyBundle\Components\Organisms\Cart\Base);

        return $component;
    }

    private function html(CartItemDto $item): string
    {
        static::getContainer()->get('twig')->addGlobal('lang_code', 'en');
        $renderer = static::getContainer()->get('ux.twig_component.component_renderer');
        \assert($renderer instanceof ComponentRendererInterface);

        return $renderer->createAndRender('Organisms:CartItem:Base', ['cartItem' => $item, 'index' => 0]);
    }

    private function text(CartItemDto $item): string
    {
        return preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($this->html($item)))) ?? '';
    }
}
