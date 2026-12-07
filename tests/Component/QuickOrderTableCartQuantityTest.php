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

namespace FlexyBundle\Tests\Component;

use FlexyBundle\Components\Organisms\QuickOrderTable\Base as QuickOrderTable;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\UX\TwigComponent\ComponentFactory;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Domain\QuickOrder\DTO\QuickOrderLine;
use Thelia\Model\Cart;
use Thelia\Model\CartItemQuery;
use Thelia\Model\ProductSaleElements;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;

/**
 * A quick order counts what the cart already holds: a row the maximum of its combination refuses with the cart is told
 * before the add, offered what is left to add, and a row the cart turns down stays in the table, with its reason, while
 * the others are added.
 *
 * Boots the host kernel on the test database `bin/test-prepare` creates.
 */
final class QuickOrderTableCartQuantityTest extends IntegrationTestCase
{
    private const string NAME = 'Organisms:QuickOrderTable:Base';

    protected function setUp(): void
    {
        parent::setUp();

        if (!method_exists(QuickOrderLine::class, 'refusedByTheRules')) {
            self::markTestSkipped('The core published does not count the cart in a quick order yet.');
        }
    }

    public function testARowOverTheMaximumWithTheCartIsRefusedAndOfferedWhatIsLeft(): void
    {
        $factory = $this->createFixtureFactory();
        $upToTen = $this->saleElements($factory, 10);
        $cart = $this->signIn($factory);
        $factory->cartItem($cart, $upToTen->getProduct(), $upToTen, ['quantity' => 6.0]);

        $table = $this->table();
        $table->rows = [['key' => 'a', 'reference' => (string) $upToTen->getRef(), 'quantity' => 6, 'productSaleElementsId' => null]];
        $table->check();

        self::assertSame('quantity_refused', $table->lineOf(0)['status'] ?? null);
        self::assertSame(4.0, $table->suggestionOf(0));
    }

    public function testARowTheCartTurnsDownStaysWithItsReasonAndTheOthersAreAdded(): void
    {
        $factory = $this->createFixtureFactory();
        $upToTen = $this->saleElements($factory, 10);
        $plain = $this->saleElements($factory, null);
        $cart = $this->signIn($factory);

        $table = $this->table();
        $table->rows = [
            ['key' => 'a', 'reference' => (string) $upToTen->getRef(), 'quantity' => 6, 'productSaleElementsId' => null],
            ['key' => 'b', 'reference' => mb_strtolower((string) $upToTen->getRef()), 'quantity' => 6, 'productSaleElementsId' => null],
            ['key' => 'c', 'reference' => (string) $plain->getRef(), 'quantity' => 1, 'productSaleElementsId' => null],
        ];
        $table->check();
        self::assertSame(3, $table->readyCount(), 'each row alone fits');

        $table->addToCart();

        self::assertSame([mb_strtolower((string) $upToTen->getRef())], array_column($table->rows, 'reference'), 'only the refused row stays');
        self::assertSame('quantity_refused', $table->lineOf(0)['status'] ?? null);
        self::assertNotNull($table->lineOf(0)['refusalReason'] ?? null);
        self::assertSame(2, CartItemQuery::create()->filterByCartId($cart->getId())->count());
    }

    private function signIn(FixtureFactory $factory): Cart
    {
        $customer = $factory->customer($factory->customerTitle());
        $session = $this->getService(RequestStack::class)->getMainRequest()?->getSession();
        self::assertInstanceOf(Session::class, $session);
        $session->setCustomerUser($customer);
        $cart = $factory->cart($customer);
        $session->setSessionCart($cart);

        return $cart;
    }

    private function saleElements(FixtureFactory $factory, ?int $maximum): ProductSaleElements
    {
        $product = $factory->product($factory->category(), $factory->taxRule(), $factory->currency(), ['baseQuantity' => 50]);
        $saleElements = $product->getProductSaleElementss()->getFirst()
            ?? throw new \LogicException('The product has no sale element.');

        if (null !== $maximum) {
            $saleElements->setMaxQuantity((string) $maximum)->save($this->getPropelConnection());
        }

        return $saleElements;
    }

    private function table(): QuickOrderTable
    {
        $factory = $this->getService('ux.twig_component.component_factory');
        self::assertInstanceOf(ComponentFactory::class, $factory);
        $table = $factory->get(self::NAME);
        self::assertInstanceOf(QuickOrderTable::class, $table);

        return $table;
    }
}
