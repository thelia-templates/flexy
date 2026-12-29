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
use FlexyBundle\Service\CartItemCount;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Translation\LocaleAwareInterface;
use Symfony\UX\LiveComponent\LiveResponder;
use Symfony\UX\TwigComponent\ComponentFactory;
use Symfony\UX\TwigComponent\ComponentRendererInterface;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Domain\Cart\CartFacade;
use Thelia\Domain\Catalog\Quantity\QuantityRule;
use Thelia\Domain\Catalog\Quantity\UnitCode;
use Thelia\Domain\Localization\Service\LangService;
use Thelia\Model\Cart as CartModel;
use Thelia\Model\CartItemQuery;
use Thelia\Model\CartQuery;
use Thelia\Model\Lang;
use Thelia\Model\LangQuery;
use Thelia\Model\ProductSaleElements;
use Thelia\Test\IntegrationTestCase;

/**
 * A line of 1.25 kg, sold by the quarter from half a kilogram, read off the session's cart: it
 * keeps its decimals and its rule, its field is a decimal field written the way the page writes
 * numbers, and its "minus" from half a kilogram takes the line out of the cart, as a "minus" on
 * a line of one always did. Runs on an installed shop whose core has quantity rules.
 */
final class CartMeasureLineTest extends IntegrationTestCase
{
    protected function setUp(): void
    {
        if (!class_exists(QuantityRule::class)) {
            self::markTestSkipped('This core has no quantity rules.');
        }

        parent::setUp();
    }

    public function testTheLineKeepsItsDecimalsAndItsRule(): void
    {
        $this->putInSession($this->cartWithAWeight(1.25));

        $item = $this->component()->items[0];

        self::assertSame(1.25, $item->quantity);
        self::assertSame(7.5, $item->stock);
        self::assertSame(2, $item->rule()->decimals);
        self::assertSame(0.25, $item->rule()->step);
        self::assertSame('kg', $item->rule()->unitCode);
    }

    public function testTheFieldOfTheLineTakesADecimalWrittenTheWayThePageWritesIt(): void
    {
        $this->putInSession($this->cartWithAWeight(1.25));
        $this->speak('fr_FR');

        // The tag as a whole: its data-action holds "->", which a [^>]* would stop at.
        self::assertSame(1, preg_match('/<input\s(?:"[^"]*"|[^>"])*>/', $this->renderLine(), $input));
        $input = $input[0];

        self::assertStringContainsString('type="text" inputmode="decimal"', $input);
        self::assertStringContainsString('value="1,25"', $input, 'the line shows its quantity with its two decimals, in French');
        self::assertStringContainsString('data-live-base-quantity-param="1.25"', $input, 'the component reads it back with a point');
        self::assertStringContainsString('data-field-value="1,25"', $input, 'and shown again so once the component wrote its number back in the field');
        self::assertStringContainsString('change->Organisms--CartItem--quantity#normalize change->Organisms--CartItem--quantity#settle change->live#action ', $input, 'the comma becomes a point before the component reads it');
    }

    public function testTheFieldOfTheLineIsFollowedByItsUnit(): void
    {
        $this->putInSession($this->cartWithAWeight(1.25));

        $line = $this->renderLine();

        self::assertSame(1, preg_match('#<span class="CartItem-quantityUnit" id="([^"]+)">kg</span>#', $line, $unit), 'the quantity of the line is written with its unit');
        self::assertStringContainsString('aria-describedby="'.$unit[1].'"', $line, 'and the field is read out with it');
    }

    public function testAShortStockIsToldAsAQuantityWithItsUnit(): void
    {
        $this->putInSession($this->cartWithAWeight(1.25, 0.75));
        $this->speak('fr_FR');
        $translator = static::getContainer()->get('translator');
        \assert($translator instanceof LocaleAwareInterface);
        $previous = $translator->getLocale();
        $translator->setLocale('fr_FR');

        try {
            self::assertStringContainsString("Lexie\u{00A0}: il n&#039;en reste que 0,75 kg en stock.", $this->renderLine(), 'three quarters of a kilogram, not "0,75 exemplaires" nor "only one"');
        } finally {
            $translator->setLocale($previous);
        }
    }

    public function testAShortStockOfBagsSoldByThePieceIsCountedInBags(): void
    {
        $this->putInSession($this->cartWithAWeight(7.0, 6.0, new QuantityRule(unitQuantity: 1.0, referenceUnitQuantity: 1.0, unitCode: UnitCode::KILOGRAM)));
        $this->speak('fr_FR');
        $translator = static::getContainer()->get('translator');
        \assert($translator instanceof LocaleAwareInterface);
        $previous = $translator->getLocale();
        $translator->setLocale('fr_FR');

        try {
            $line = $this->renderLine();
            self::assertStringContainsString("Lexie\u{00A0}: il ne reste que 6 exemplaires en stock.", $line, 'six bags of a kilogram, sold by the piece');
            self::assertStringNotContainsString('CartItem-quantityUnit', $line, 'a number of bags has no unit');
            self::assertStringNotContainsString('6 kg', $line, 'neither "6 kg exemplaires" nor "6 kg en stock"');
        } finally {
            $translator->setLocale($previous);
        }
    }

    public function testAMinusFromTheSmallestQuantityTakesTheLineOut(): void
    {
        $cart = $this->cartWithAWeight(0.5);
        $this->putInSession($cart);
        $component = $this->component();
        $component->setLiveResponder(new LiveResponder());

        $component->minus(0);

        self::assertSame(0, CartItemQuery::create()->filterByCartId($cart->getId())->count(), 'half a kilogram less a quarter is under the minimum: the line goes');
        self::assertSame(0.5, $component->pendingDelete['quantity'] ?? null, 'and the undo puts back half a kilogram');
    }

    public function testTheCartButtonCountsTheLinesOnceOneIsSoldByMeasure(): void
    {
        $cart = $this->cartWithAWeight(1.25);
        $factory = $this->createFixtureFactory();
        $factory->cartItem($cart, $factory->product($factory->category(), $factory->taxRule(), $factory->currency()), null, ['quantity' => 2.0]);
        $count = new CartItemCount($this->getService(CartFacade::class));

        self::assertSame(2, $count->of($cart), '1.25 kg and two pieces are two lines, not 3.25 items');
        self::assertSame(0, $count->of(null));
    }

    private function cartWithAWeight(float $quantity, float $stock = 7.5, ?QuantityRule $rule = null): CartModel
    {
        $factory = $this->createFixtureFactory();
        $currency = $factory->currency();
        $product = $factory->product($factory->category(), $factory->taxRule(), $currency, ['ref' => 'WEIGHT-'.uniqid(), 'title' => 'Lexie', 'locale' => Lang::getDefaultLanguage()->getLocale(), 'basePrice' => 14.82, 'baseQuantity' => 10]);
        $saleElement = $product->getProductSaleElementss()->getFirst();
        \assert($saleElement instanceof ProductSaleElements);
        ($rule ?? new QuantityRule(minQuantity: 0.5, step: 0.25, decimals: 2, unitCode: UnitCode::KILOGRAM))->applyTo($saleElement);
        $saleElement->setQuantity($stock)->save();

        $cart = $factory->cart(null, ['currency' => $currency]);
        $factory->cartItem($cart, $product, $saleElement, ['quantity' => $quantity]);

        return $cart;
    }

    private function renderLine(): string
    {
        $component = $this->component();
        // Assigned by the page parser only: a component rendered on its own has to be given it.
        static::getContainer()->get('twig')->addGlobal('lang_code', 'fr');
        $renderer = static::getContainer()->get('ux.twig_component.component_renderer');
        \assert($renderer instanceof ComponentRendererInterface);

        return $renderer->createAndRender('Organisms:CartItem:Base', ['cartItem' => $component->items[0], 'index' => 0]);
    }

    private function speak(string $locale): void
    {
        $lang = LangQuery::create()->filterByLocale($locale)->findOne();

        if (!$lang instanceof Lang) {
            self::markTestSkipped('The shop has no '.$locale.' language.');
        }

        // As the kernel does: the session and the request, which the filters of the page read.
        $langService = static::getContainer()->get(LangService::class);
        \assert($langService instanceof LangService);
        $langService->setLang($lang);
    }

    private function putInSession(CartModel $cart): void
    {
        $this->session()->setSessionCart(CartQuery::create()->findPk($cart->getId()));
    }

    private function session(): Session
    {
        $stack = static::getContainer()->get('request_stack');
        \assert($stack instanceof RequestStack);
        $session = $stack->getCurrentRequest()?->getSession();
        \assert($session instanceof Session);

        return $session;
    }

    private function component(): Cart
    {
        $factory = static::getContainer()->get('ux.twig_component.component_factory');
        \assert($factory instanceof ComponentFactory);
        $component = $factory->create('Organisms:Cart:Base', [])->getComponent();
        \assert($component instanceof Cart);

        return $component;
    }
}
