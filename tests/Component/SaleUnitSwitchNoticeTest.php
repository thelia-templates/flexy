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

use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\Cart\CartSaleUnitSwitchedEvent;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;

/**
 * After the cart moved to another sale unit the core leaves a summary in the flash bag; the next page tells
 * the visitor what it changed, once, in the language of the page, with the titles of the products.
 * Boots the host kernel on the test database `bin/test-prepare` creates.
 */
final class SaleUnitSwitchNoticeTest extends WebIntegrationTestCase
{
    private const string NOTICE = 'main [role="status"]';

    private ?EventSubscriberInterface $seeding = null;

    protected function tearDown(): void
    {
        if (null !== $this->seeding) {
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->seeding);
        }

        parent::tearDown();
    }

    public function testThePageAfterTheSwitchListsEverythingThatChanged(): void
    {
        $products = $this->products();
        $this->seed($this->summary($products));

        $notice = $this->page('/checkout/cart')->filter(self::NOTICE);

        self::assertCount(1, $notice);
        self::assertCount(1, $notice->filter('.SnackBar.bg-informative-lightest'), 'rendered as the status messages of the theme');
        $text = preg_replace('/\s+/', ' ', $notice->text());
        self::assertStringContainsString('Your cart was updated for the sale unit you switched to.', $text);
        self::assertStringContainsString('These products are not sold there and were removed from your cart: Coffee <b>beans</b>', $text);
        self::assertStringContainsString('These quantities were reduced to what is available there: Wine case: 12 → 6', $text);
        self::assertStringContainsString('These products are now at the price of that sale unit: Green tea', $text);
        self::assertStringContainsString('These discount codes do not apply there and were removed: SPRING10', $text);
        self::assertCount(0, $notice->filter('b'), 'a title comes out as text');
    }

    public function testTheNoticeIsToldOnce(): void
    {
        $this->seed($this->summary($this->products()));

        self::assertCount(1, $this->page('/checkout/cart')->filter(self::NOTICE));
        self::assertCount(0, $this->page('/checkout/cart')->filter(self::NOTICE), 'the second page shows nothing');
    }

    public function testNothingIsToldWhenTheBagIsEmpty(): void
    {
        self::assertCount(0, $this->page('/checkout/cart')->filter(self::NOTICE));
        self::assertCount(0, $this->page('/')->filter(self::NOTICE));
    }

    public function testAProductWithoutATitleInTheLanguageIsToldByItsReference(): void
    {
        $products = $this->products();
        $summary = $this->summary($products);
        $summary['removed'][0]['product_id'] = 0;
        $summary['removed'][0]['ref'] = 'REF-GONE';
        $this->seed($summary);

        self::assertStringContainsString('REF-GONE', $this->page('/checkout/cart')->filter(self::NOTICE)->text());
    }

    public function testOnlyTheCodesAreToldWhenNoLineChanged(): void
    {
        $this->seed(['previous_sale_unit_id' => 1, 'sale_unit_id' => 2, 'removed' => [], 'reduced' => [], 'repriced' => [], 'removed_coupons' => ['ONLYCODE']]);

        $text = preg_replace('/\s+/', ' ', $this->page('/checkout/cart')->filter(self::NOTICE)->text());

        self::assertStringContainsString('ONLYCODE', $text);
        self::assertStringNotContainsString('removed from your cart', $text);
        self::assertStringNotContainsString('reduced', $text);
    }

    public function testAVisitorWithoutASessionGetsNoneFromTheNotice(): void
    {
        $this->page('/');

        self::assertSame([], array_map(static fn ($cookie): string => $cookie->getName(), $this->client->getResponse()->headers->getCookies()), 'reading the flash bag opens no session');
    }

    public function testTheNoticeIsTranslated(): void
    {
        $translator = $this->getService('translator');

        foreach ([
            'Your cart was updated for the sale unit you switched to.' => 'Votre panier a été mis à jour pour l\'unité de vente que vous avez choisie.',
            'These discount codes do not apply there and were removed:' => "Ces codes de réduction ne s'y appliquent pas et ont été retirés\u{00A0}:",
        ] as $sentence => $french) {
            self::assertSame($french, $translator->trans($sentence, [], 'messages', 'fr_FR'));
            self::assertSame($sentence, $translator->trans($sentence, [], 'messages', 'en_US'));
        }
    }

    /**
     * @return array{removed: int, reduced: int, repriced: int}
     */
    private function products(): array
    {
        $fixtures = new FixtureFactory($this->getPropelConnection());
        $ids = [];

        foreach (['removed' => 'Coffee <b>beans</b>', 'reduced' => 'Wine case', 'repriced' => 'Green tea'] as $role => $title) {
            $product = $fixtures->product($fixtures->category(), $fixtures->taxRule(), $fixtures->currency(), ['title' => $title]);
            $ids[$role] = (int) $product->getId();
        }

        return $ids;
    }

    /**
     * What CartSaleUnitSwitchedEvent::toSummary() writes: one array per line, ids and reference, no title.
     *
     * @param array{removed: int, reduced: int, repriced: int} $products
     *
     * @return array<string, mixed>
     */
    private function summary(array $products): array
    {
        $line = static fn (int $productId, float $previous, float $quantity, float $previousPrice, float $price): array => [
            'product_sale_elements_id' => $productId * 10,
            'product_id' => $productId,
            'ref' => 'REF-'.$productId,
            'previous_quantity' => $previous,
            'quantity' => $quantity,
            'previous_price' => $previousPrice,
            'price' => $price,
        ];

        return [
            'previous_sale_unit_id' => 1,
            'sale_unit_id' => 2,
            'removed' => [$line($products['removed'], 2.0, 0.0, 5.0, 5.0)],
            'reduced' => [$line($products['reduced'], 12.0, 6.0, 9.0, 9.0)],
            'repriced' => [$line($products['repriced'], 1.0, 1.0, 4.0, 3.5)],
            'removed_coupons' => ['SPRING10'],
        ];
    }

    /**
     * What the core does when the cart moves, without the move: the summary is in the session flash bag when
     * the next page is rendered. Written at the start of the next request only, then the listener is gone.
     *
     * @param array<string, mixed> $summary
     */
    private function seed(array $summary): void
    {
        $dispatcher = $this->getService(EventDispatcherInterface::class);

        $this->seeding = new class($summary, $dispatcher) implements EventSubscriberInterface {
            /**
             * @param array<string, mixed> $summary
             */
            public function __construct(private readonly array $summary, private readonly EventDispatcherInterface $dispatcher)
            {
            }

            public static function getSubscribedEvents(): array
            {
                return [KernelEvents::REQUEST => ['seed', -64]];
            }

            public function seed(RequestEvent $event): void
            {
                if ($event->isMainRequest()) {
                    $event->getRequest()->getSession()->getFlashBag()->add(CartSaleUnitSwitchedEvent::FLASH_KEY, $this->summary);
                    $this->dispatcher->removeSubscriber($this);
                }
            }
        };

        $dispatcher->addSubscriber($this->seeding);
    }

    private function page(string $url): Crawler
    {
        $this->assertPageRenders($url);

        return $this->client->getCrawler();
    }
}
