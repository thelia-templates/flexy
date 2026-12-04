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

use FlexyBundle\EventListener\QuantityAdjustedFlashListener;
use FlexyBundle\Service\CheckoutQuantityAdjustments;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\UX\TwigComponent\ComponentRendererInterface;
use Thelia\Domain\Checkout\Exception\CartQuantitiesAdjustedException;
use Thelia\Domain\Localization\Service\LangService;
use Thelia\Test\IntegrationTestCase;

final class CheckoutQuantityAdjustmentsTest extends IntegrationTestCase
{
    protected function setUp(): void
    {
        if (!class_exists(CartQuantitiesAdjustedException::class) || !method_exists(CartQuantitiesAdjustedException::class, 'violationDetails')) {
            self::markTestSkipped('This core tells no adjusted line.');
        }

        parent::setUp();
    }

    public function testTheLinesARefusedOrderBroughtBackAreListedOnceWithALinkToTheCart(): void
    {
        $factory = $this->createFixtureFactory();
        $product = $factory->product($factory->category(), $factory->taxRule(), $factory->currency(), ['title' => 'Wine <b>case</b>']);
        $saleElement = $product->getDefaultSaleElements();
        $session = $this->sessionOfANewRequest();
        $session->getFlashBag()->add(QuantityAdjustedFlashListener::FLASH_KEY, ['product' => 'Wine <b>case</b>', 'message' => 'The quantity was brought down to 6: sold by 6.']);
        $session->getFlashBag()->add(QuantityAdjustedFlashListener::FLASH_KEY, ['product' => 'Coffee', 'message' => 'Told before the order.']);

        $this->adjustments()->remember($this->adjusted([
            ['productSaleElementsId' => (int) $saleElement->getId(), 'requested' => 7.0, 'quantity' => 6.0, 'message' => 'The quantity was brought down to 6: sold by 6.'],
        ]));

        $page = new Crawler($this->render());
        $alert = $page->filter('[role="alert"]');

        self::assertCount(1, $alert);
        self::assertStringContainsString('Wine <b>case</b>', $alert->text());
        self::assertStringContainsString('7 → 6', $alert->text());
        self::assertCount(0, $alert->filter('b'));
        self::assertStringContainsString('/checkout/cart', (string) $alert->filter('a.QuantityAdjustments-cartLink')->attr('href'));
        self::assertCount(1, $page->filter('[role="status"]'), 'the line of the order is told once, in the list');
        self::assertStringContainsString('Told before the order.', $page->filter('[role="status"]')->text());
        self::assertSame('', trim($this->render()), 'told once');
    }

    public function testALineRemovedSaysSo(): void
    {
        $this->sessionOfANewRequest();

        $this->adjustments()->remember($this->adjusted([
            ['productSaleElementsId' => 0, 'requested' => 0.25, 'quantity' => null, 'message' => 'This line was removed.'],
        ]));

        self::assertStringContainsString('0.25 → removed', (new Crawler($this->render()))->filter('[role="alert"]')->text());
    }

    /**
     * @param list<array{productSaleElementsId: int, requested: float, quantity: float|null, message: string}> $lines
     */
    private function adjusted(array $lines): CartQuantitiesAdjustedException
    {
        return new class($lines) extends CartQuantitiesAdjustedException {
            /**
             * @param list<array{productSaleElementsId: int, requested: float, quantity: float|null, message: string}> $lines
             */
            public function __construct(private readonly array $lines)
            {
                parent::__construct([]);
            }

            public function violationDetails(): array
            {
                return ['lines' => $this->lines];
            }
        };
    }

    private function adjustments(): CheckoutQuantityAdjustments
    {
        $requests = $this->getService('request_stack');
        \assert($requests instanceof RequestStack);
        $lang = $this->getService(LangService::class);
        \assert($lang instanceof LangService);

        return new CheckoutQuantityAdjustments($requests, $lang);
    }

    private function sessionOfANewRequest(): Session
    {
        $session = new Session(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($session);
        $requests = $this->getService('request_stack');
        \assert($requests instanceof RequestStack);

        while (null !== $requests->pop()) {
        }

        $requests->push($request);

        return $session;
    }

    private function render(): string
    {
        $renderer = $this->getService('ux.twig_component.component_renderer');
        \assert($renderer instanceof ComponentRendererInterface);

        return $renderer->createAndRender('Organisms:QuantityAdjustments:Base');
    }
}
