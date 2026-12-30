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

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Thelia\Core\Event\Product\VirtualProductOrderDownloadResponseEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Order\Service\GuestOrderAccessService;
use Thelia\Model\Customer;
use Thelia\Model\Order;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderStatus;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\Flexy\CustomerSessionInjector;

/**
 * The file of a virtual product is served to its buyer and kept by no cache on the way, even when the module that
 * holds it answers with a public response. Asking for a part of the file still works.
 */
final class VirtualProductDownloadCacheTest extends WebIntegrationTestCase
{
    private const string CONTENT = 'the file the buyer paid for';

    private string $file;

    private \Closure $module;

    private CustomerSessionInjector $injector;

    protected function setUp(): void
    {
        parent::setUp();

        $this->file = (string) tempnam(sys_get_temp_dir(), 'flexy-download-');
        file_put_contents($this->file, self::CONTENT);

        $this->module = function (VirtualProductOrderDownloadResponseEvent $event): void {
            $event->setResponse((new BinaryFileResponse($this->file))->setSharedMaxAge(3600));
            $event->stopPropagation();
        };
        $this->injector = new CustomerSessionInjector();

        $dispatcher = $this->getService(EventDispatcherInterface::class);
        $dispatcher->addListener(TheliaEvents::VIRTUAL_PRODUCT_ORDER_DOWNLOAD_RESPONSE, $this->module, 1024);
        $dispatcher->addSubscriber($this->injector);
    }

    protected function tearDown(): void
    {
        $dispatcher = $this->getService(EventDispatcherInterface::class);
        $dispatcher->removeListener(TheliaEvents::VIRTUAL_PRODUCT_ORDER_DOWNLOAD_RESPONSE, $this->module);
        $dispatcher->removeSubscriber($this->injector);
        $this->injector->clear();
        unlink($this->file);

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function buyers(): iterable
    {
        yield 'an order placed without an account' => [true];
        yield 'a signed-in customer' => [false];
    }

    #[DataProvider('buyers')]
    public function testTheFileIsKeptByNoCache(bool $guest): void
    {
        $url = $this->downloadUrl($guest);

        $response = $this->download($url);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(self::CONTENT, $this->client->getInternalResponse()->getContent());
        self::assertKeptByNoCache($response);

        $part = $this->download($url, ['HTTP_RANGE' => 'bytes=4-7']);
        self::assertSame(206, $part->getStatusCode());
        self::assertSame('file', $this->client->getInternalResponse()->getContent());
        self::assertKeptByNoCache($part);
    }

    private static function assertKeptByNoCache(Response $response): void
    {
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertFalse($response->headers->hasCacheControlDirective('public'));
        self::assertFalse($response->isCacheable());
    }

    /**
     * @param array<string, string> $server
     */
    private function download(string $url, array $server = []): Response
    {
        $this->client->request('GET', $url, server: $server);

        return $this->client->getResponse();
    }

    private function downloadUrl(bool $guest): string
    {
        $fixtures = new FixtureFactory($this->getPropelConnection());

        if ($guest) {
            $order = $this->paidOrder($fixtures, $fixtures->guestCustomer($fixtures->customerTitle()));

            return \sprintf('/order/track/%s/download/%d', $this->getService(GuestOrderAccessService::class)->createToken($order), $this->line($order)->getId());
        }

        $customer = $fixtures->customer($fixtures->customerTitle());
        $this->injector->setCustomer($customer);

        return '/account/order/download/'.$this->line($this->paidOrder($fixtures, $customer))->getId();
    }

    private function paidOrder(FixtureFactory $fixtures, Customer $customer): Order
    {
        return $fixtures->order($customer, ['statusCode' => OrderStatus::CODE_PAID]);
    }

    private function line(Order $order): OrderProduct
    {
        $line = new OrderProduct();
        $line->setOrderId($order->getId())
            ->setProductRef('FILE-'.$order->getId())
            ->setProductSaleElementsRef('FILE-PSE-'.$order->getId())
            ->setTitle('A file to download')
            ->setQuantity(1.0)
            ->setPrice('10.000000')
            ->setPromoPrice('0.000000')
            ->setWasNew(0)
            ->setWasInPromo(0)
            ->setVirtual(1)
            ->setVirtualDocument('manual.pdf')
            ->save($this->getPropelConnection());

        return $line;
    }
}
