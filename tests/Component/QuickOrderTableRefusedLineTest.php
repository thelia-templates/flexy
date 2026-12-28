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
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\UX\LiveComponent\LiveResponder;
use Symfony\UX\TwigComponent\ComponentAttributes;
use Symfony\UX\TwigComponent\ComponentFactory;
use Symfony\UX\TwigComponent\ComponentRendererInterface;
use Symfony\UX\TwigComponent\MountedComponent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Domain\Cart\Exception\NotEnoughStockException;
use Thelia\Model\Cart;
use Thelia\Model\CartItem;
use Thelia\Model\CartItemQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\ProductSaleElements;
use Thelia\Test\FixtureFactory;
use Thelia\Test\IntegrationTestCase;
use Twig\Environment;
use Twig\Runtime\EscaperRuntime;

/**
 * The lines the stock does not cover when the quick order is added stay in the table with what the shop answered,
 * and the ones the cart took leave it.
 *
 * Boots the host kernel on the test database `bin/test-prepare` creates.
 */
final class QuickOrderTableRefusedLineTest extends IntegrationTestCase
{
    private const string NAME = 'Organisms:QuickOrderTable:Base';

    private FixtureFactory $factory;

    private Cart $cart;

    private Session $session;

    protected function setUp(): void
    {
        parent::setUp();

        ConfigQuery::write('check-available-stock', '1');
        $this->factory = $this->createFixtureFactory();
        $customer = $this->factory->customer($this->factory->customerTitle());
        $session = $this->getService(RequestStack::class)->getMainRequest()?->getSession();
        self::assertInstanceOf(Session::class, $session);
        $session->setCustomerUser($customer);
        $this->cart = $this->factory->cart($customer);
        $session->setSessionCart($this->cart);
        $this->session = $session;
    }

    public function testARefusedLineStaysWithItsStatusAndIsSentAgainAlone(): void
    {
        $taken = $this->saleElements('Taken');
        $short = $this->saleElements('Short');
        $soldOut = $this->saleElements('Sold out');
        $table = $this->checkedTable([$taken, $short, $soldOut]);
        // Another buyer takes the units between the check and the addition.
        $short->setQuantity(1)->save();
        $soldOut->setQuantity(0)->save();

        $table->addToCart();

        self::assertNull($table->error);
        self::assertSame([(string) $short->getRef(), (string) $soldOut->getRef()], array_column($table->rows, 'reference'));
        self::assertSame(['quantity_refused', 1.0], [$table->lineOf(0)['status'] ?? null, $table->lineOf(0)['availableQuantity'] ?? null]);
        self::assertSame('unavailable', $table->lineOf(1)['status'] ?? null);
        self::assertSame([1, 2, 0], [$table->addedCount, $table->refusedCount, $table->readyCount()]);

        $text = (new Crawler($this->render($table)))->text();
        self::assertStringContainsString('1 line(s) added to your cart.', $text);
        self::assertStringContainsString('2 line(s) could not be added: they stay in the table, with the reason.', $text);
        self::assertStringContainsString('Quantity not available', $text);

        // Sent again as it is, then corrected: the line the cart already holds is never added twice.
        $table->addToCart();
        self::assertSame([(int) $taken->getId() => 2.0], $this->cartLines());

        $table->rows[0]['quantity'] = 1;
        $table->check();
        $table->addToCart();
        self::assertSame([(int) $taken->getId() => 2.0, (int) $short->getId() => 1.0], $this->cartLines());
    }

    /** Two sale elements may share a reference: the one the cart took leaves, whatever is said of the other. */
    public function testOfTwoRowsOfOneReferenceOnlyTheRefusedOneStays(): void
    {
        $taken = $this->saleElements('Shared');
        $short = $this->factory->productSaleElement($taken->getProduct(), ['ref' => $taken->getRef(), 'quantity' => 10]);
        $this->factory->productPrice($short, $this->factory->currency());
        $table = $this->checkedTable([$taken, $short]);
        $short->setQuantity(1)->save();

        $table->addToCart();

        self::assertSame([(int) $short->getId()], array_map(static fn (array $row): int => (int) $row['productSaleElementsId'], $table->rows));
        self::assertSame('quantity_refused', $table->lineOf(0)['status'] ?? null);
        self::assertSame([(int) $taken->getId() => 2.0], $this->cartLines());
    }

    /** A core that refuses the whole table for one line out of stock throws: the buyer is told, and keeps the rows. */
    public function testATableTheCoreRefusesForItsStockKeepsItsRowsAndSaysWhy(): void
    {
        $table = $this->checkedTable([$this->saleElements('Any')]);
        $rows = $table->rows;
        $dispatcher = $this->getService('event_dispatcher');
        $refuse = static fn (): never => throw new NotEnoughStockException('Not enough stock');
        // Thrown where every core lets it through: while the cart of the buyer is read again.
        $this->session->setSessionCart(null);
        $dispatcher->addListener(TheliaEvents::CART_RESTORE_CURRENT, $refuse, 512);

        try {
            $table->addToCart();
        } finally {
            $dispatcher->removeListener(TheliaEvents::CART_RESTORE_CURRENT, $refuse);
        }

        self::assertSame(['out_of_stock', $rows, 0], [$table->error, $table->rows, $table->addedCount]);
        self::assertStringContainsString('the stock no longer covers one of the lines', (new Crawler($this->render($table)))->text());
    }

    private function saleElements(string $title): ProductSaleElements
    {
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), $this->factory->currency(), ['title' => $title, 'baseQuantity' => 10]);

        return $product->getProductSaleElementss()->getFirst()
            ?? throw new \LogicException('The product has no sale element.');
    }

    /**
     * @param list<ProductSaleElements> $saleElements two units asked of each
     */
    private function checkedTable(array $saleElements): QuickOrderTable
    {
        $componentFactory = $this->getService('ux.twig_component.component_factory');
        self::assertInstanceOf(ComponentFactory::class, $componentFactory);
        $table = $componentFactory->get(self::NAME);
        self::assertInstanceOf(QuickOrderTable::class, $table);
        $table->setLiveResponder(new LiveResponder());
        $table->rows = array_map(
            static fn (ProductSaleElements $one): array => ['key' => (string) $one->getId(), 'reference' => (string) $one->getRef(), 'quantity' => 2, 'productSaleElementsId' => (int) $one->getId()],
            $saleElements,
        );
        $table->check();
        self::assertSame(\count($saleElements), $table->readyCount(), 'every row is ready before the addition');

        return $table;
    }

    /**
     * @return array<int, float> quantity by sale element id
     */
    private function cartLines(): array
    {
        $lines = [];

        /** @var CartItem $item */
        foreach (CartItemQuery::create()->filterByCartId($this->cart->getId())->orderById()->find() as $item) {
            $lines[(int) $item->getProductSaleElementsId()] = ($lines[(int) $item->getProductSaleElementsId()] ?? 0.0) + (float) $item->getQuantity();
        }

        return $lines;
    }

    private function render(QuickOrderTable $table): string
    {
        $twig = $this->getService('twig');
        self::assertInstanceOf(Environment::class, $twig);
        // Part of the context the Thelia parser hands a page template, which a component rendered alone does not get.
        $twig->addGlobal('lang_code', 'en');
        $renderer = $this->getService('ux.twig_component.component_renderer');
        self::assertInstanceOf(ComponentRendererInterface::class, $renderer);

        return $renderer->render(new MountedComponent(self::NAME, $table, new ComponentAttributes(['id' => 'quick-order'], $twig->getRuntime(EscaperRuntime::class))));
    }
}
