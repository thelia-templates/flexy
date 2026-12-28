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

namespace FlexyBundle\Tests\Component\Checkout;

use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Response;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\Flexy\CustomerSessionInjector;

/**
 * The session of the buyer ends while the delivery step is on screen, and they click on it.
 */
final class CheckoutSessionLostTest extends WebIntegrationTestCase
{
    private CustomerSessionInjector $injector;

    protected function setUp(): void
    {
        parent::setUp();

        $this->injector = new CustomerSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);
        $this->aBuyerWithACart();
    }

    protected function tearDown(): void
    {
        $this->injector->clear();
        $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);

        parent::tearDown();
    }

    public function testAClickOnTheStepLeadsWhereItsPageLeads(): void
    {
        $step = $this->deliveryPage();
        $this->loseTheSession();

        $answer = $this->click($step, 'Organisms:Delivery:Base');

        self::assertSame(Response::HTTP_NO_CONTENT, $answer->getStatusCode(), 'Nothing is drawn for nobody.');
        self::assertSame('1', $answer->headers->get('X-Live-Redirect'));
        self::assertStringEndsWith('/checkout/delivery', (string) $answer->headers->get('Location'));

        $this->client->request('GET', '/checkout/delivery');
        self::assertMatchesRegularExpression('#/login\?redirect=.*delivery|/checkout/identify#', (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testTheStepOfASignedInBuyerIsDrawn(): void
    {
        self::assertSame(Response::HTTP_OK, $this->click($this->deliveryPage(), 'Organisms:Delivery:Base')->getStatusCode());
    }

    public function testAComponentTheCartPageShowsToAVisitorIsDrawn(): void
    {
        $step = $this->deliveryPage();
        $this->loseTheSession();

        self::assertSame(Response::HTTP_OK, $this->click($step, 'Organisms:Summary:Checkout')->getStatusCode());
    }

    private function deliveryPage(): Crawler
    {
        $page = $this->client->request('GET', '/checkout/delivery');
        self::assertResponseIsSuccessful();

        return $page;
    }

    private function loseTheSession(): void
    {
        $this->injector->clear();
        $this->client->getCookieJar()->clear();
    }

    private function click(Crawler $page, string $name): Response
    {
        $component = $page->filter(\sprintf('[data-live-url-value][data-live-name-value="%s"]', $name))->first();
        self::assertCount(1, $component, $name.' is on the page.');

        $this->client->request(
            'POST',
            (string) $component->attr('data-live-url-value'),
            ['data' => json_encode([
                'props' => json_decode((string) $component->attr('data-live-props-value'), true, 512, \JSON_THROW_ON_ERROR),
                'updated' => new \stdClass(),
            ], \JSON_THROW_ON_ERROR)],
            [],
            ['HTTP_ACCEPT' => 'application/vnd.live-component+html', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'],
        );

        return $this->client->getResponse();
    }

    private function aBuyerWithACart(): void
    {
        // Not createFixtureFactory(): it leaves a request on the stack, in front of the ones the client sends.
        $factory = new FixtureFactory($this->getPropelConnection());
        $customer = $factory->customer($factory->customerTitle());
        $factory->address($customer, $factory->country());
        $cart = $factory->cart($customer);
        $factory->cartItem($cart, $factory->product($factory->category(), $factory->taxRule(), $factory->currency(), ['baseQuantity' => 10]));

        $this->injector->setCustomer($customer);
        $this->injector->setCart($cart);
    }
}
