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

namespace FlexyBundle\Tests\Component\Pricing;

use Symfony\Component\DomCrawler\Crawler;
use Thelia\Model\Category;
use Thelia\Model\Currency;
use Thelia\Model\Product;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Integration\Domain\Pricing\PriceList\PriceListFixtures;

/**
 * What the sheet prints so that the price follows the quantity typed: the price of the sheet with
 * the controller that swaps it, and the table of tiers with, for each row, the amount to show and
 * the mention of the row in force. The choice of the row itself is made in the browser by
 * `assets/controllers/price_tiers_controller.js`, from these data.
 *
 * Shop of the scenario: product Q catalog 100, list for the default group: 5 -> 90, 10 -> 85
 * (without taxes; the shop prints them with a 20 % tax: 120, 108 and 102).
 * Product N has no tier. The price list applies to the default group, which covers the visitor.
 */
final class QuantityTierPriceTest extends WebIntegrationTestCase
{
    use PriceListFixtures;

    private FixtureFactory $factory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->factory = new FixtureFactory($this->getPropelConnection());
        $category = $this->factory->category();
        $category->setLocale('en_US')->setTitle('Quantity tiers category')->save($this->getPropelConnection());
        $taxRule = $this->factory->taxRule();
        $currency = Currency::getDefaultCurrency();

        $tiered = $this->product($category, $taxRule, $currency, 'Q');
        $this->product($category, $taxRule, $currency, 'N');
        $raised = $this->product($category, $taxRule, $currency, 'R');

        $list = $this->priceList('QTY', priority: 10);
        $this->assignToGroup($list, \Thelia\Model\CustomerGroupQuery::create()->filterByIsDefault(true)->findOne() ?? throw new \LogicException('No default customer group.'));
        $this->priceListItem($list, $tiered->getDefaultSaleElements(), '90.000000', 5);
        $this->priceListItem($list, $tiered->getDefaultSaleElements(), '85.000000', 10);
        $this->priceListItem($list, $raised->getDefaultSaleElements(), '110.000000', 5);
        $this->priceListItem($list, $raised->getDefaultSaleElements(), '80.000000', 10);

        $this->forgetRequestMemos();
    }

    public function testThePriceOfTheSheetIsHandedToTheControllerThatFollowsTheQuantityField(): void
    {
        $price = $this->sheet('q')->filter('.PriceBlock.PseSelector-price');
        $controller = (string) $price->attr('data-controller');
        $quantityField = (string) $this->sheet('q')->filter('.PseSelector-addToCart input')->attr('name');

        self::assertSame('price-tiers', $controller);
        self::assertSame($quantityField, $price->attr('data-price-tiers-quantity-field-value'));
        self::assertSame('€120.00', $this->normalized($price->attr('data-price-tiers-base-amount-value') ?? ''));
        self::assertCount(1, $price->filter('[data-price-tiers-target="amount"]'));
        self::assertSame('€120.00', $this->normalized($price->filter('[data-price-tiers-target="amount"]')->text()));
    }

    public function testEachRowOfTheTableCarriesItsMinimumItsAmountAndTheControllerTheLabelOfTheRowInForce(): void
    {
        $sheet = $this->sheet('q');
        $rows = $sheet->filter('[data-testid="price-tiers"] li');

        self::assertSame(['5', '10'], $rows->each(static fn (Crawler $row): string => (string) $row->attr('data-min-quantity')));
        self::assertSame(['€108.00', '€102.00'], $rows->each(fn (Crawler $row): string => $this->normalized($row->attr('data-amount') ?? '')));
        self::assertSame(['108', '102'], $rows->each(static fn (Crawler $row): string => (string) (float) $row->attr('data-amount-number')), 'The number the controller compares with the struck price.');
        self::assertSame(['false', 'false'], $rows->each(static fn (Crawler $row): string => (string) $row->attr('data-active')));
        self::assertCount(2, $sheet->filter('[data-price-tiers-target="tier"]'));
        self::assertSame('Your price', $sheet->filter('.PriceBlock.PseSelector-price')->attr('data-price-tiers-active-label-value'));
    }

    public function testEachRowSaysWhatItSavesAgainstOneUnitInWholePercent(): void
    {
        $savings = $this->sheet('q')->filter('[data-testid="price-tiers"] li')->each(
            fn (Crawler $row): string => $row->filter('[data-testid="price-tier-saving"]')->count() ? $this->normalized($row->filter('[data-testid="price-tier-saving"]')->text()) : '',
        );

        // 108 and 102 against 120: 10 % and 15 %.
        self::assertSame(['−10%', '−15%'], $savings);
    }

    public function testATierThatDoesNotLowerThePriceShowsNoSaving(): void
    {
        $this->assertPageRenders('/flexy-quantity-tier-r.html');
        $rows = $this->client->getCrawler()->filter('[data-testid="price-tiers"] li');

        self::assertCount(2, $rows);
        self::assertCount(0, $rows->eq(0)->filter('[data-testid="price-tier-saving"]'), 'A tier that raises the price carries no badge.');
        self::assertCount(1, $rows->eq(1)->filter('[data-testid="price-tier-saving"]'));
    }

    public function testThePriceBlockCarriesAPoliteStatusRegionForTheAmountThatFollowsTheQuantity(): void
    {
        $price = $this->sheet('q')->filter('.PriceBlock.PseSelector-price');
        $status = $price->filter('[data-testid="price-tiers-status"]');

        self::assertCount(1, $status);
        self::assertSame('status', $status->attr('role'));
        self::assertSame('polite', $status->attr('aria-live'));
        self::assertSame('', trim($status->text()), 'Nothing is told before the buyer types.');
        self::assertSame('Your price: {price}', $price->attr('data-price-tiers-announcement-value'));
    }

    public function testASheetWithoutTierHasNeitherTableNorController(): void
    {
        $sheet = $this->sheet('n');

        self::assertCount(0, $sheet->filter('[data-testid="price-tiers"]'));
        self::assertCount(0, $sheet->filter('.PseSelector-price [data-controller]'));
        self::assertStringContainsString('120.00', $sheet->filter('.PseSelector-price')->text());
    }

    private function sheet(string $letter): Crawler
    {
        $this->assertPageRenders('/flexy-quantity-tier-'.$letter.'.html');

        return $this->client->getCrawler();
    }

    private function product(Category $category, \Thelia\Model\TaxRule $taxRule, Currency $currency, string $letter): Product
    {
        $product = $this->factory->product($category, $taxRule, $currency, ['ref' => 'QT-'.$letter, 'basePrice' => 100.0, 'baseQuantity' => 50]);
        $product->setLocale('en_US')->setTitle('Quantity tier product '.$letter)->save($this->getPropelConnection());
        $product->setRewrittenUrl('en_US', 'flexy-quantity-tier-'.strtolower($letter).'.html');

        return $product;
    }

    private function normalized(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', str_replace("\u{a0}", ' ', $text)));
    }
}
