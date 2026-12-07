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

use FlexyBundle\Components\Organisms\Cart\Base as Cart;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\UX\TwigComponent\ComponentFactory;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Domain\Catalog\Quantity\QuantityConstraints;
use Thelia\Domain\Catalog\Quantity\QuantityRuleMode;
use Thelia\Model\Cart as CartModel;
use Thelia\Model\CartItemQuery;
use Thelia\Model\CartQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Customer;
use Thelia\Model\Product;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\QuantityRule as QuantityRuleModel;
use Thelia\Model\QuantityRuleAssignment;
use Thelia\Model\QuantityRuleItem;
use Thelia\Test\IntegrationTestCase;
use Twig\Environment;

/**
 * A line of the cart is bound by the rule of the customer the cart belongs to, and the quantity the cart page offers after a
 * refusal is one the cart takes: within the stock, and below the line when the shopper lowered it. Runs on an installed shop.
 */
final class CartQuantitySuggestionTest extends IntegrationTestCase
{
    public function testALineIsBoundByTheRuleOfTheCustomerOfTheCart(): void
    {
        $product = $this->productSoldBy(new QuantityConstraints(), 100);
        $wholesale = $this->createFixtureFactory()->customer($this->createFixtureFactory()->customerTitle());
        $this->assign($this->saleElementOf($product), new QuantityConstraints(minQuantity: 24.0), $wholesale);

        $component = $this->cartOf($wholesale, $product, 24.0);

        self::assertSame(24.0, $component->items[0]->rule()->smallestQuantity());
    }

    public function testASuggestionAboveTheStockIsBroughtDownToTheLargestQuantityTheStockHolds(): void
    {
        $product = $this->productSoldBy(new QuantityConstraints(step: 6.0), 15);
        $component = $this->cartOf(null, $product, 6.0);

        $component->applySuggestion(0, 13.0);

        self::assertSame('quantity', $component->refusal);
        self::assertSame(12.0, $component->refusalSuggestion);
    }

    public function testALoweredLineIsOfferedTheStepBelowRatherThanTheQuantityItHolds(): void
    {
        $product = $this->productSoldBy(new QuantityConstraints(step: 6.0), 100);
        $component = $this->cartOf(null, $product, 12.0);

        $component->applySuggestion(0, 7.0);

        self::assertSame('quantity', $component->refusal);
        self::assertSame(6.0, $component->refusalSuggestion);
    }

    public function testAQuantityAboveTheMaximumIsOfferedTheMaximum(): void
    {
        $product = $this->productSoldBy(new QuantityConstraints(maxQuantity: 10.0), 100);
        $component = $this->cartOf(null, $product, 2.0);

        $component->applySuggestion(0, 30.0);

        self::assertSame('quantity', $component->refusal);
        self::assertSame(10.0, $component->refusalSuggestion);
    }

    public function testAQuantityTypedAboveTheMaximumIsRefusedAndOfferedTheMaximum(): void
    {
        $product = $this->productSoldBy(new QuantityConstraints(maxQuantity: 10.0), 100);
        $component = $this->cartOf(null, $product, 2.0);

        $component->plus(0, 30.0);

        self::assertSame('quantity', $component->refusal);
        self::assertSame(10.0, $component->refusalSuggestion);
        self::assertSame(2.0, (float) CartItemQuery::create()->findPk($component->items[0]->id)?->getQuantity());
    }

    public function testAQuantityTypedAboveTheStockIsRefusedAndOfferedWhatTheStockHolds(): void
    {
        $product = $this->productSoldBy(new QuantityConstraints(step: 6.0), 15);
        $component = $this->cartOf(null, $product, 6.0);

        $component->plus(0, 30.0);

        self::assertNotNull($component->refusal);
        self::assertSame(12.0, $component->refusalSuggestion);
    }

    public function testAQuantityTheCartRoundsIsTold(): void
    {
        $product = $this->productSoldBy(new QuantityConstraints(minQuantity: 24.0, step: 6.0), 100);
        $component = $this->cartOf(null, $product, 24.0);
        $mode = ConfigQuery::read(QuantityRuleMode::CONFIG_KEY, QuantityRuleMode::Refuse->value);
        ConfigQuery::write(QuantityRuleMode::CONFIG_KEY, QuantityRuleMode::RoundUp->value);

        try {
            $component->plus(0, 25.0);
        } finally {
            ConfigQuery::write(QuantityRuleMode::CONFIG_KEY, $mode);
        }

        self::assertNull($component->refusal);
        self::assertSame(['id' => $component->items[0]->id, 'product' => $component->items[0]->title, 'requested' => '25', 'quantity' => '30'], $component->adjustment);
    }

    public function testTheRefusalOfALineIsToldAboveThatLine(): void
    {
        $first = $this->productSoldBy(new QuantityConstraints(), 100);
        $second = $this->productSoldBy(new QuantityConstraints(step: 6.0), 100);
        $factory = $this->createFixtureFactory();
        $cart = $factory->cart(null);
        $factory->cartItem($cart, $first, null, ['quantity' => 1.0]);
        $factory->cartItem($cart, $second, null, ['quantity' => 6.0]);
        $this->putInSession($cart);

        $components = static::getContainer()->get('ux.twig_component.component_factory');
        \assert($components instanceof ComponentFactory);
        $component = $components->create('Organisms:Cart:Base', [])->getComponent();
        \assert($component instanceof Cart);
        $refused = array_search($this->saleElementOf($second)->getId(), array_map(static fn ($line): int => $line->productSaleElementsId, $component->items), true);
        self::assertSame(1, $refused);

        $component->applySuggestion($refused, 7.0);
        self::assertSame('quantity', $component->refusal);
        self::assertSame($component->items[$refused]->id, $component->refusalItemId);

        $twig = static::getContainer()->get('twig');
        \assert($twig instanceof Environment);
        $twig->addGlobal('lang_code', 'en');
        $html = $twig->createTemplate("{{ component('Organisms:Cart:Base', props) }}")->render(['props' => [
            'refusal' => $component->refusal,
            'refusalProduct' => $component->refusalProduct,
            'refusalSuggestion' => $component->refusalSuggestion,
            'refusalItemId' => $component->refusalItemId,
        ]]);

        $alert = strpos($html, 'SnackBar--error');
        $firstLine = strpos($html, 'class="CartItem ');
        $secondLine = false === $firstLine ? false : strpos($html, 'class="CartItem ', $firstLine + 1);
        self::assertNotFalse($alert);
        self::assertNotFalse($secondLine);
        self::assertGreaterThan($firstLine, $alert, 'the alert is not above the cart');
        self::assertLessThan($secondLine, $alert, 'the alert is above the line refused');
    }

    public function testTheQuantityTheCartSetIsToldAboveItsLineAndToScreenReaders(): void
    {
        $factory = $this->createFixtureFactory();
        $first = $this->productSoldBy(new QuantityConstraints(), 100);
        $second = $factory->product($factory->category(), $factory->taxRule(), $factory->currency(), ['baseQuantity' => 100, 'basePrice' => 10.0, 'title' => 'Mallet <b>heavy</b>']);
        $cart = $factory->cart(null);
        $factory->cartItem($cart, $first, null, ['quantity' => 1.0]);
        $adjusted = $factory->cartItem($cart, $second, null, ['quantity' => 30.0]);
        $this->putInSession($cart);

        $twig = static::getContainer()->get('twig');
        \assert($twig instanceof Environment);
        $twig->addGlobal('lang_code', 'en');
        $html = $twig->createTemplate("{{ component('Organisms:Cart:Base', props) }}")->render(['props' => [
            'adjustment' => ['id' => $adjusted->getId(), 'product' => 'Mallet <b>heavy</b>', 'requested' => '25', 'quantity' => '30'],
        ]]);

        $region = strpos($html, 'id="cart-line-status-'.$adjusted->getId().'"');
        $notice = strpos($html, 'was set to 30 instead of 25');
        $firstLine = strpos($html, 'class="CartItem ');
        $secondLine = false === $firstLine ? false : strpos($html, 'class="CartItem ', $firstLine + 1);
        self::assertNotFalse($region);
        self::assertNotFalse($notice);
        self::assertNotFalse($secondLine);
        self::assertGreaterThan($firstLine, $notice, 'the notice is not above the cart');
        self::assertLessThan($secondLine, $notice, 'the notice is above the line the cart set');
        self::assertGreaterThan($region, $notice, 'the notice is told inside the region of its line');
        self::assertStringContainsString('role="status"', substr($html, $region - 40, 80));
        self::assertStringContainsString('Mallet &lt;b&gt;heavy&lt;/b&gt;', $html);
        self::assertStringNotContainsString('Mallet <b>heavy</b>', $html);
        self::assertSame(2, substr_count($html, 'role="status" class="empty:absolute" id="cart-line-status-'), 'every line keeps its region, empty at rest');
    }

    private function productSoldBy(QuantityConstraints $constraints, int $stock): Product
    {
        $factory = $this->createFixtureFactory();
        $product = $factory->product($factory->category(), $factory->taxRule(), $factory->currency(), ['baseQuantity' => $stock, 'basePrice' => 10.0]);
        $constraints->applyToProduct($product);
        $product->save();

        $saleElement = $this->saleElementOf($product);
        $saleElement->setMinQuantity(null)->setQuantityStep(null)->save();

        return $product;
    }

    private function saleElementOf(Product $product): ProductSaleElements
    {
        $saleElement = $product->getProductSaleElementss()->getFirst();
        \assert($saleElement instanceof ProductSaleElements);

        return $saleElement;
    }

    private function assign(ProductSaleElements $saleElement, QuantityConstraints $constraints, Customer $customer): void
    {
        $rule = (new QuantityRuleModel())->setCode('flexy-cart-rule-'.$saleElement->getId())->setPriority(100)->setActive(1);
        $rule->save();
        $item = (new QuantityRuleItem())->setProductSaleElementsId($saleElement->getId())->setQuantityRuleId($rule->getId());
        $constraints->applyToQuantityRuleItem($item);
        $item->save();
        (new QuantityRuleAssignment())->setQuantityRuleId($rule->getId())->setCustomerId($customer->getId())->save();
    }

    private function cartOf(?Customer $customer, Product $product, float $quantity): Cart
    {
        $factory = $this->createFixtureFactory();
        $cart = $factory->cart($customer);
        $factory->cartItem($cart, $product, null, ['quantity' => $quantity]);
        $this->putInSession($cart);

        $components = static::getContainer()->get('ux.twig_component.component_factory');
        \assert($components instanceof ComponentFactory);
        $component = $components->create('Organisms:Cart:Base', [])->getComponent();
        \assert($component instanceof Cart);

        return $component;
    }

    private function putInSession(CartModel $cart): void
    {
        $stack = static::getContainer()->get('request_stack');
        \assert($stack instanceof RequestStack);
        $session = $stack->getCurrentRequest()?->getSession();
        \assert($session instanceof Session);
        $customer = $cart->getCustomer();

        if (null !== $customer) {
            $session->setCustomerUser($customer);
        }

        $session->setSessionCart(CartQuery::create()->findPk($cart->getId()));
    }
}
