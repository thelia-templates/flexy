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

use FlexyBundle\Components\Organisms\Cart\Base as CartComponent;
use FlexyBundle\Service\CartStockService;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\UX\LiveComponent\LiveResponder;
use Thelia\Api\Service\DataAccess\AttributeAccessService;
use Thelia\Core\Event\Payment\ManageStockOnCreationEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Form\FormServiceInterface;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Domain\Cart\CartFacade;
use Thelia\Domain\Catalog\Bundle\BundleCompositionService;
use Thelia\Domain\Localization\Service\LangService;
use Thelia\Domain\SaleUnit\SaleUnitContext;
use Thelia\Model\Cart;
use Thelia\Model\CartItem;
use Thelia\Model\CartItemQuery;
use Thelia\Model\CartQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Product;
use Thelia\Test\ActionIntegrationTestCase;
use Thelia\Tests\Integration\Domain\Catalog\Bundle\BuildsBundles;
use Thelia\Tests\Support\Order\PlacesBundleOrders;

/**
 * A cart whose unpaid order took the last units: the core lends them back to that cart and to no other, and the
 * theme answers what the core answers, on the cart page and before the payment.
 */
final class UnpaidOrderCartStockTest extends ActionIntegrationTestCase
{
    use BuildsBundles;
    use PlacesBundleOrders;

    /** @var list<array{0: string, 1: callable}> */
    private array $registeredListeners = [];

    protected function setUp(): void
    {
        parent::setUp();

        ConfigQuery::write('check-available-stock', '1');
        ConfigQuery::write('allow_negative_stock', '0');
        ConfigQuery::resetCache();

        $eventName = TheliaEvents::getModuleEvent(TheliaEvents::MODULE_PAYMENT_MANAGE_STOCK, 'Cheque');
        $listener = static fn (ManageStockOnCreationEvent $event) => $event->setManageStock(true);
        $this->dispatcher->addListener($eventName, $listener, 512);
        $this->registeredListeners[] = [$eventName, $listener];
    }

    protected function tearDown(): void
    {
        foreach ($this->registeredListeners as [$eventName, $listener]) {
            $this->dispatcher->removeListener($eventName, $listener);
        }

        ConfigQuery::resetCache();

        parent::tearDown();
    }

    public function testTheLastUnitTakenByTheUnpaidOrderOfTheCartIsNotAShortage(): void
    {
        [$cart] = $this->orderedCart($this->product(1), 1.0);

        self::assertFalse($this->stockService()->hasInsufficientStock($cart));
        self::assertFalse($this->cartPage()->itemHasNoStockMessage);
    }

    public function testTheUnitsOfTheUnpaidOrderAreLentOnce(): void
    {
        [$cart, $line] = $this->orderedCart($this->product(1), 1.0);
        $line->setQuantity(2.0)->save();

        self::assertTrue($this->stockService()->hasInsufficientStock($this->reloaded($cart)));
    }

    public function testTheUnitTakenByTheUnpaidOrderStaysMissingToAnotherCart(): void
    {
        $product = $this->product(1);
        $this->orderedCart($product, 1.0);
        [$customer, $currency] = $this->aBuyer();
        $other = $this->aCart($customer, $currency);
        $this->addSimpleLine($other, $product);
        $this->enter($other);

        self::assertTrue($this->stockService()->hasInsufficientStock($other));
        self::assertTrue($this->cartPage()->itemHasNoStockMessage);
    }

    public function testAPackWhoseComponentTheUnpaidOrderTookIsNotShownAsGone(): void
    {
        [$cart] = $this->orderedCartWithAPack($this->product(1));
        $page = $this->cartPage();

        self::assertSame(1, $page->items[0]->stock);
        self::assertFalse($page->itemHasNoStockMessage);
        self::assertFalse($this->stockService()->hasInsufficientStock($cart));
    }

    public function testAPackTheUnpaidOrderTookTheLastOfStaysGoneForAnotherCart(): void
    {
        [$cart, $line] = $this->orderedCartWithAPack($this->product(1));
        [$customer, $currency] = $this->aBuyer();
        $other = $this->aCart($customer, $currency);
        (new CartItem())
            ->setCartId($other->getId())
            ->setProductId($line->getProductId())
            ->setProductSaleElementsId($line->getProductSaleElementsId())
            ->setQuantity(1)
            ->setPrice($line->getPrice())
            ->setPromoPrice($line->getPromoPrice())
            ->setPromo($line->getPromo())
            ->setIsOffered(0)
            ->setBundleComposition($line->getBundleComposition())
            ->save();
        $this->enter($other);

        self::assertTrue($this->stockService()->hasInsufficientStock($other));
        self::assertTrue($this->cartPage()->itemHasNoStockMessage);
    }

    public function testARemovedLineOfTheUnpaidOrderCanBePutBack(): void
    {
        [$cart, $line] = $this->orderedCart($this->product(1), 1.0);

        $this->removeAndPutBack($line);

        self::assertSame(1, CartItemQuery::create()->filterByCartId($cart->getId())->count());
    }

    public function testARemovedPackOfTheUnpaidOrderCanBePutBack(): void
    {
        [$cart, $line] = $this->orderedCartWithAPack($this->product(1));

        $this->removeAndPutBack($line);

        self::assertSame(1, CartItemQuery::create()->filterByCartId($cart->getId())->count());
    }

    public function testTheUnitsAreLentOnTheSaleUnitTheOrderTookThemFrom(): void
    {
        $product = $this->product(0);
        $saleUnit = $this->factory->saleUnit();
        $this->factory->saleUnitProductSaleElements($saleUnit, $product->getDefaultSaleElements(), 1.0);
        $context = $this->getService(SaleUnitContext::class);
        $context->setSaleUnit($saleUnit);

        try {
            [$cart] = $this->orderedCart($product, 1.0, (int) $saleUnit->getId());
            self::assertFalse($this->stockService()->hasInsufficientStock($cart));
        } finally {
            $context->reset();
        }

        // Moved to the national counter, which the order took nothing from.
        $cart->setSaleUnitId(null)->save();

        self::assertTrue($this->stockService()->hasInsufficientStock($this->reloaded($cart)));
    }

    public function testALoweredLineCanBeRaisedBackToWhatTheOrderTookPlusTheStockLeft(): void
    {
        [$cart, $line] = $this->orderedCart($this->product(3), 2.0);
        $line->setQuantity(1.0)->save();

        $this->assertRaisedUpTo($cart, $line, 3.0);
    }

    public function testALoweredPackCanBeRaisedBackToWhatTheOrderTookPlusTheStockLeft(): void
    {
        [$cart, $line] = $this->orderedCartWithAPack($this->product(3), 2.0);
        $line->setQuantity(1.0)->save();

        $this->assertRaisedUpTo($cart, $line, 3.0);
    }

    public function testALoweredLineOfASaleUnitCanBeRaisedBackOnItsOwnStock(): void
    {
        $product = $this->product(0);
        $saleUnit = $this->factory->saleUnit();
        $this->factory->saleUnitProductSaleElements($saleUnit, $product->getDefaultSaleElements(), 3.0);
        $context = $this->getService(SaleUnitContext::class);
        $context->setSaleUnit($saleUnit);

        try {
            [$cart, $line] = $this->orderedCart($product, 2.0, (int) $saleUnit->getId());
            $line->setQuantity(1.0)->save();

            $this->assertRaisedUpTo($cart, $line, 3.0);
        } finally {
            $context->reset();
        }
    }

    public function testAnotherCartIsOnlyOfferedTheStockLeft(): void
    {
        $product = $this->product(3);
        $this->orderedCart($product, 2.0);
        [$customer, $currency] = $this->aBuyer();
        $other = $this->aCart($customer, $currency);
        $this->addSimpleLine($other, $product);
        $this->enter($other);

        self::assertSame(1, $this->cartPage()->items[0]->stock);
    }

    public function testAShortageSharedByAPackAndItsComponentIsFoundBeforeThePayment(): void
    {
        $component = $this->product(4);
        [$cart, $line] = $this->orderedCartWithAPack($component);
        $line->setQuantity(2.0)->save();
        $this->addSimpleLine($cart, $component, 2.0);
        self::assertFalse($this->stockService()->hasInsufficientStock($this->reloaded($cart)), 'Control: the order and the stock left cover the four units.');

        // Somebody else buys one of the three units left.
        $component->getDefaultSaleElements()->reload();
        $component->getDefaultSaleElements()->setQuantity(2.0)->save();

        self::assertTrue($this->stockService()->hasInsufficientStock($this->reloaded($cart)));
    }

    /**
     * @return array{0: Cart, 1: CartItem}
     */
    private function orderedCart(Product $product, float $quantity, ?int $saleUnitId = null): array
    {
        [$customer, $currency, $lang] = $this->aBuyer();
        $cart = $this->aCart($customer, $currency);
        $cart->setSaleUnitId($saleUnitId)->save();
        $line = $this->addSimpleLine($cart, $product, $quantity);
        $this->placeOrder($cart, $customer, $currency, $lang);
        $this->enter($cart);

        return [$cart, $line];
    }

    /**
     * @return array{0: Cart, 1: CartItem}
     */
    private function orderedCartWithAPack(Product $component, float $quantity = 1.0): array
    {
        $service = $this->getService(BundleCompositionService::class);
        $bundle = $this->bundleProduct($this->factory, $service);
        $item = $service->addItem((int) $bundle->getId(), $this->saleElementsIdOf($component), '1');
        [$customer, $currency, $lang] = $this->aBuyer();
        $cart = $this->aCart($customer, $currency);
        $line = $this->addBundleLine($cart, $bundle, [(int) $item->getId() => '1'], $quantity);
        $stock = $this->stockOfProduct($component);
        $this->placeOrder($cart, $customer, $currency, $lang);
        self::assertSame($stock - $quantity, $this->stockOfProduct($component), 'Control: the order took the units.');
        $this->enter($cart);

        return [$cart, $line];
    }

    private function product(int $stock): Product
    {
        return $this->factory->product($this->factory->category(), $this->factory->taxRule(), $this->factory->currency(), ['baseQuantity' => $stock]);
    }

    private function reloaded(Cart $cart): Cart
    {
        CartItemQuery::create()->filterByCartId($cart->getId())->find();
        $cart->clearCartItems();

        return CartQuery::create()->findPk($cart->getId()) ?? self::fail('The cart is gone.');
    }

    /** Puts the cart and its customer in the session, as the buyer back on the shop. */
    private function enter(Cart $cart): void
    {
        $stack = static::getContainer()->get('request_stack');
        \assert($stack instanceof RequestStack);
        $session = $stack->getCurrentRequest()?->getSession();
        \assert($session instanceof Session);

        if (null !== $customer = $cart->getCustomer()) {
            $session->setCustomerUser($customer);
        }

        $session->setSessionCart($cart);
        $cart->clearCartItems();
    }

    private function assertRaisedUpTo(Cart $cart, CartItem $line, float $quantity): void
    {
        $cart->clearCartItems();
        $page = $this->cartPage();
        self::assertSame((int) $quantity, $page->items[0]->stock);

        $page->plus(0, $quantity);

        self::assertSame($quantity, (float) CartItemQuery::create()->findPk($line->getId())?->getQuantity());
    }

    private function removeAndPutBack(CartItem $line): void
    {
        $page = $this->cartPage();
        $page->remove(0);
        self::assertNotNull($page->pendingDelete, 'Control: the line was removed.');
        self::assertSame(0, CartItemQuery::create()->filterByCartId($line->getCartId())->count());

        $page->restoreCartItem((int) $line->getProductSaleElementsId(), (int) $line->getProductId());
    }

    private function stockService(): CartStockService
    {
        return $this->getService(CartStockService::class);
    }

    private function cartPage(): CartComponent
    {
        $component = new CartComponent(
            $this->getService(CartFacade::class),
            $this->getService(FormServiceInterface::class),
            $this->stockService(),
            $this->getService(AttributeAccessService::class),
            $this->getService(LangService::class),
        );
        $component->setLiveResponder(new LiveResponder());
        $component->mount();

        return $component;
    }
}
