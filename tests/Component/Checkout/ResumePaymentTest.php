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

use FlexyBundle\Tests\Support\HoldsStock;
use FlexyBundle\Tests\Support\NonBalanceChargingTestPaymentModule;
use PHPUnit\Framework\Attributes\DataProvider;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Propel;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Thelia\Condition\ConditionCollection;
use Thelia\Condition\ConditionFactory;
use Thelia\Condition\Implementation\MatchForEveryone;
use Thelia\Core\Event\Coupon\CouponConsumeEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Domain\Checkout\DTO\OrderPaymentRequest;
use Thelia\Domain\Checkout\Enum\GuestCheckoutMode;
use Thelia\Domain\Checkout\Service\CheckoutPaymentService;
use Thelia\Domain\Checkout\Service\ConsentAcceptanceStore;
use Thelia\Domain\Checkout\Service\ConsentProvider;
use Thelia\Domain\Order\UnpaidFollowup\UnpaidOrderPaymentLinkGenerator;
use Thelia\Model\Cart;
use Thelia\Model\CartQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Customer;
use Thelia\Model\Module;
use Thelia\Model\Order;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderStatus;
use Thelia\Model\OrderStatusQuery;
use Thelia\Model\Product;
use Thelia\Model\ProductQuery;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Module\AbstractPaymentModule;
use Thelia\Module\BaseModule;
use Thelia\Test\IntegrationTestCase;
use Thelia\Tests\Support\Order\RetryingPaymentModule;

/**
 * The link of an unpaid order reminder, as the core signs it: the payment step of that order for its customer, and
 * nothing for anybody else.
 *
 * Goes through the route. Boots the host kernel on the test database `bin/test-prepare` creates.
 */
final class ResumePaymentTest extends IntegrationTestCase
{
    use HoldsStock;

    private const INVALID_LINK = 'invalid-link';

    protected function setUp(): void
    {
        parent::setUp();

        // The stock is checked, and nothing is reserved: what most shops do.
        $this->startHoldingStock();
        $this->reserve(false);

        if (static::getContainer()->has('cache.rate_limiter')) {
            static::getContainer()->get('cache.rate_limiter')->clear();
        }
    }

    protected function tearDown(): void
    {
        $this->stopHoldingStock();

        parent::tearDown();
    }

    public function testTheLinkOpensThePaymentStepOfTheOrderAndWritesNoOrder(): void
    {
        [$order, $product] = $this->unpaidOrder($buyer = $this->customer(), stock: 1, paymentModule: NonBalanceChargingTestPaymentModule::class);
        $this->signIn($buyer);

        $response = $this->follow($this->linkOf($order));

        self::assertRedirectsTo('/checkout/payment', $response);
        self::assertSame($order->getCartId(), $this->sessionCartId());
        self::assertSame(1, OrderQuery::create()->filterByCartId($order->getCartId())->count());
        self::assertTrue($this->reloaded($order)->isNotPaid());
        self::assertSame(0.0, $this->stockOf($product));

        self::assertSame(200, $this->request('/checkout/payment')->getStatusCode(), 'The step itself is served, not a detour.');
    }

    /**
     * @return iterable<string, array{class-string<AbstractPaymentModule>, int}>
     */
    public static function paymentModules(): iterable
    {
        yield 'a module the same order is presented to again' => [RetryingPaymentModule::class, 1];
        yield 'a module that needs a new order' => [NonBalanceChargingTestPaymentModule::class, 2];
    }

    #[DataProvider('paymentModules')]
    public function testPayingFromTheLinkSellsTheLastUnitOnce(string $paymentModule, int $expectedOrders): void
    {
        [$order, $product] = $this->unpaidOrder($buyer = $this->customer(), stock: 1, paymentModule: $paymentModule);
        $this->signIn($buyer);
        $this->follow($this->linkOf($order));
        $this->acceptTheMandatoryConsents();

        self::assertRedirectsTo('/checkout/confirm', $this->request('/checkout/pay'));

        $orders = OrderQuery::create()->filterByCartId($order->getCartId())->orderById()->find()->getData();
        self::assertCount($expectedOrders, $orders);
        $standing = array_values(array_filter($orders, static fn (Order $placed): bool => !$placed->isCancelled(false)));
        self::assertCount(1, $standing, 'One order is waiting for its payment, never two.');
        self::assertSame(0.0, $this->stockOf($product), 'The unit is sold once.');

        // The session that followed the link did not place the first order: the confirmation knows it all the same.
        self::assertStringContainsString((string) $standing[0]->getRef(), (string) $this->request('/checkout/confirm')->getContent());
    }

    /**
     * The code left the session with the order: the step shows, then charges, the total of the reminder.
     */
    public function testTheLinkKeepsTheDiscountOfTheCodeTheOrderWasPlacedWith(): void
    {
        $factory = $this->createFixtureFactory();
        $conditions = new ConditionCollection();
        $conditions[] = $this->getService(MatchForEveryone::class);
        $coupon = $factory->coupon([
            'effects' => ['amount' => 1.0],
            'conditions' => $this->getService(ConditionFactory::class)->serializeConditionCollection($conditions),
        ]);
        [$order] = $this->unpaidOrder($buyer = $this->customer(), couponCode: (string) $coupon->getCode());
        self::assertSame(1.0, (float) $order->getDiscount());
        $this->signIn($buyer);

        $this->follow($this->linkOf($order));
        self::assertSame(200, $this->request('/checkout/payment')->getStatusCode());
        self::assertSame(1.0, (float) $this->reloadedCart($order)->getDiscount(), 'The step shows the total of the order.');

        $this->acceptTheMandatoryConsents();
        self::assertRedirectsTo('/checkout/confirm', $this->request('/checkout/pay'));

        $paid = OrderQuery::create()->filterByCartId($order->getCartId())->orderById(Criteria::DESC)->findOne();
        self::assertSame(1.0, (float) $paid?->getDiscount());
        self::assertSame($order->getTotalAmount(), $paid->getTotalAmount());
    }

    private function reloadedCart(Order $order): Cart
    {
        $cart = $this->cartOf($order);
        $cart->reload();

        return $cart;
    }

    public function testAForgedAnAlteredAndAnExpiredLinkAreRefused(): void
    {
        [$order] = $this->unpaidOrder($buyer = $this->customer());
        [$other] = $this->unpaidOrder($buyer, deliveredLike: $order);
        $this->signIn($buyer);
        $link = $this->linkOf($order);
        $unsigned = strtok($link, '?');

        $refused = [
            'unsigned' => $unsigned,
            'forged' => preg_replace('/_hash=[^&]+/', '_hash=forged', $link),
            'moved to another order' => str_replace('/'.$order->getId().'?', '/'.$other->getId().'?', $link),
            'expired' => $this->getService(UriSigner::class)->sign($unsigned, new \DateTimeImmutable('-1 minute')),
            'signed for no order' => $this->getService(UriSigner::class)->sign(str_replace('/'.$order->getId(), '/999999999', $unsigned), new \DateTimeImmutable('+1 day')),
        ];

        foreach ($refused as $case => $refusedLink) {
            $this->assertRefused(self::INVALID_LINK, $this->follow((string) $refusedLink), Response::HTTP_FORBIDDEN, $case);
            self::assertNotSame($order->getCartId(), $this->sessionCartId(), $case);
        }
    }

    public function testTheOrderOfAnotherCustomerIsAnsweredLikeAnInvalidLink(): void
    {
        [$order] = $this->unpaidOrder($this->customer());
        $this->signIn($this->customer());

        $response = $this->follow($this->linkOf($order));

        $this->assertRefused(self::INVALID_LINK, $response, Response::HTTP_FORBIDDEN);
        self::assertStringNotContainsString((string) $order->getRef(), (string) $response->getContent());
        self::assertNotSame($order->getCartId(), $this->sessionCartId());
    }

    public function testAVisitorSignsInAndComesBackToTheLink(): void
    {
        [$order] = $this->unpaidOrder($this->customer());
        $link = $this->linkOf($order);

        $response = $this->follow($link);

        self::assertRedirectsTo('/customer/login', $response);
        parse_str((string) parse_url((string) $response->headers->get('Location'), \PHP_URL_QUERY), $query);
        self::assertSame(parse_url($link, \PHP_URL_PATH).'?'.parse_url($link, \PHP_URL_QUERY), $query['redirect'] ?? null);
        self::assertNotSame($order->getCartId(), $this->sessionCartId());
    }

    public function testAPaidOrderIsNotPaidAgain(): void
    {
        [$order] = $this->unpaidOrder($buyer = $this->customer());
        $order->setStatusId($this->statusId(OrderStatus::CODE_PAID))->save();
        $this->signIn($buyer);

        $this->assertRefused('already-paid', $this->follow($this->linkOf($order)));
        self::assertNotSame($order->getCartId(), $this->sessionCartId());
    }

    public function testACancelledOrderIsNotPaid(): void
    {
        [$order] = $this->unpaidOrder($buyer = $this->customer());
        $order->setCancelled($this->getService(EventDispatcherInterface::class));
        $this->signIn($buyer);

        $this->assertRefused('cancelled', $this->follow($this->linkOf($order)));
        self::assertNotSame($order->getCartId(), $this->sessionCartId());
    }

    public function testTheLinkOfAnOrderReplacedByAnotherAttemptFollowsThatAttempt(): void
    {
        [$first] = $this->unpaidOrder($buyer = $this->customer());
        $second = $this->place($this->cartOf($first));
        self::assertTrue($this->reloaded($first)->isCancelled());
        $this->signIn($buyer);

        self::assertRedirectsTo('/checkout/payment', $this->follow($this->linkOf($first)));

        $second->setStatusId($this->statusId(OrderStatus::CODE_PAID))->save();

        $this->assertRefused('already-paid', $this->follow($this->linkOf($first)));
    }

    public function testAnOrderWhoseProductWasDeletedOrTakenOfflineIsNotPaid(): void
    {
        $buyer = $this->customer();
        [$offline, $offlineProduct] = $this->unpaidOrder($buyer);
        ProductQuery::create()->findPk($offlineProduct->getId())?->setVisible(0)->save();
        [$deleted, $deletedProduct] = $this->unpaidOrder($buyer, deliveredLike: $offline);
        ProductQuery::create()->findPk($deletedProduct->getId())?->delete();
        $this->signIn($buyer);

        foreach ([$offline, $deleted] as $order) {
            $this->assertRefused('product-unavailable', $this->follow($this->linkOf($order)));
            self::assertTrue($this->reloaded($order)->isNotPaid(), 'The link cancels nothing.');
        }
    }

    public function testAnotherCartInProgressIsOnlyReplacedOnceTheBuyerSaysSo(): void
    {
        [$order] = $this->unpaidOrder($buyer = $this->customer());
        $this->signIn($buyer);
        [$otherCart] = $this->cartWith($this->product(5), $buyer);
        $this->session()->setSessionCart($otherCart);

        $page = $this->follow($this->linkOf($order));

        self::assertSame(200, $page->getStatusCode());
        self::assertStringContainsString((string) $order->getRef(), (string) $page->getContent());
        self::assertSame($otherCart->getId(), $this->sessionCartId(), 'The GET leaves the cart alone.');

        $this->follow($this->linkOf($order), ['_token' => 'forged']);
        self::assertSame($otherCart->getId(), $this->sessionCartId(), 'So does a form nobody submitted from the page.');

        self::assertRedirectsTo('/checkout/payment', $this->follow($this->linkOf($order), ['_token' => $this->tokenOf($page)]));
        self::assertSame($order->getCartId(), $this->sessionCartId());
    }

    public function testAGuestGivesTheEmailOfTheOrderBeforeAnythingOpens(): void
    {
        ConfigQuery::write('guest_checkout_mode', GuestCheckoutMode::Enabled->value);
        $guest = $this->customer();
        [$order] = $this->unpaidOrder($guest, paymentModule: RetryingPaymentModule::class);
        $guest->setIsGuest(1)->save();
        $link = $this->linkOf($order);

        $page = $this->follow($link);

        self::assertSame(200, $page->getStatusCode());
        self::assertStringNotContainsString((string) $guest->getEmail(), (string) $page->getContent());
        self::assertStringNotContainsString((string) $order->getRef(), (string) $page->getContent());
        self::assertNull($this->session()->getCustomerUser());

        $token = $this->tokenOf($page);
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->follow($link, ['_token' => $token, 'email' => 'someone-else@test.com'])->getStatusCode());
        self::assertNull($this->session()->getCustomerUser());

        self::assertRedirectsTo('/checkout/payment', $this->follow($link, ['_token' => $token, 'email' => ' '.strtoupper((string) $guest->getEmail())]));
        self::assertSame($guest->getId(), $this->session()->getCustomerUser()?->getId());
        self::assertSame($order->getCartId(), $this->sessionCartId());
        self::assertSame(200, $this->request('/checkout/payment')->getStatusCode());

        $this->acceptTheMandatoryConsents();
        self::assertRedirectsTo('/checkout/confirm', $this->request('/checkout/pay'));
        self::assertSame(1, OrderQuery::create()->filterByCartId($order->getCartId())->count());
    }

    public function testAGuestOfAShopThatNowAsksForAnAccountIsToldSo(): void
    {
        ConfigQuery::write('guest_checkout_mode', GuestCheckoutMode::Disabled->value);
        $guest = $this->customer();
        [$order] = $this->unpaidOrder($guest);
        $guest->setIsGuest(1)->save();
        $link = $this->linkOf($order);
        $token = $this->tokenOf($this->follow($link));

        $this->assertRefused('account-required', $this->follow($link, ['_token' => $token, 'email' => (string) $guest->getEmail()]));
        self::assertNull($this->session()->getCustomerUser());
    }

    public function testTheEmailOfAGuestCannotBeGuessedWithoutLimit(): void
    {
        $guest = $this->customer();
        [$order] = $this->unpaidOrder($guest);
        $guest->setIsGuest(1)->save();
        $link = $this->linkOf($order);
        $token = $this->tokenOf($this->follow($link));

        $statuses = [];
        for ($attempt = 0; $attempt < 11; ++$attempt) {
            $statuses[] = $this->follow($link, ['_token' => $token, 'email' => 'guess-'.$attempt.'@test.com'])->getStatusCode();
        }

        self::assertSame(Response::HTTP_TOO_MANY_REQUESTS, end($statuses));
    }

    public function testASignedInAccountIsNotSwappedForTheGuestOfTheOrder(): void
    {
        $guest = $this->customer();
        [$order] = $this->unpaidOrder($guest);
        $guest->setIsGuest(1)->save();
        $account = $this->customer();
        $this->signIn($account);

        $this->assertRefused(self::INVALID_LINK, $this->follow($this->linkOf($order)), Response::HTTP_FORBIDDEN);
        self::assertSame($account->getId(), $this->session()->getCustomerUser()?->getId());
    }

    /**
     * An order placed by the core from a cart ready to pay.
     *
     * @param class-string<AbstractPaymentModule>|null $paymentModule null for the cheque, which leaves the stock for the payment
     * @param Order|null                               $deliveredLike an order of the same test: the carrier it registered serves this one too
     *
     * @return array{0: Order, 1: Product}
     */
    private function unpaidOrder(Customer $buyer, int $stock = 10, ?string $paymentModule = null, ?Order $deliveredLike = null, ?string $couponCode = null): array
    {
        $product = $this->product($stock);
        [$cart] = $this->cartWith($product, $buyer);
        $this->signIn($buyer);
        $this->session()->setSessionCart($cart);

        if (null === $deliveredLike) {
            $this->readyToOrder($cart, $buyer);
        } else {
            $settled = $this->cartOf($deliveredLike);
            ProductSaleElementsQuery::create()->findOneByProductId($product->getId())?->setWeight(1.0)->save();
            $cart
                ->setAddressDeliveryId($settled->getAddressDeliveryId())
                ->setAddressInvoiceId($settled->getAddressInvoiceId())
                ->setDeliveryModuleId($settled->getDeliveryModuleId())
                ->setPaymentModuleId($settled->getPaymentModuleId())
                ->setPostage($settled->getPostage())
                ->setPostageTax($settled->getPostageTax())
                ->save();
        }

        if (null !== $paymentModule) {
            $cart->setPaymentModuleId($this->register($paymentModule)->getId())->save();
        }

        if (null !== $couponCode) {
            $this->getService(EventDispatcherInterface::class)->dispatch(new CouponConsumeEvent($couponCode), TheliaEvents::COUPON_CONSUME);
        }

        $order = $this->place($cart);

        // The buyer comes back another day, from the e-mail: nothing of this session is left.
        $this->session()->clear();
        $this->session()->setSessionCart(null);

        return [$order, $product];
    }

    private function place(Cart $cart): Order
    {
        return $this->getService(CheckoutPaymentService::class)->payAndReturnOutcome(new OrderPaymentRequest(
            $cart,
            (int) $cart->getAddressDeliveryId(),
            (int) $cart->getAddressInvoiceId(),
            (int) $cart->getDeliveryModuleId(),
            (int) $cart->getPaymentModuleId(),
        ))->placedOrder;
    }

    /**
     * @param class-string<AbstractPaymentModule> $paymentModule
     */
    private function register(string $paymentModule): Module
    {
        $code = $paymentModule::getModuleCode();
        $module = (new Module())
            ->setCode($code)
            ->setFullNamespace($paymentModule)
            ->setVersion('1.0.0')
            ->setType(BaseModule::PAYMENT_MODULE_TYPE)
            ->setCategory('payment')
            ->setActivate(BaseModule::IS_ACTIVATED)
            ->setLocale((string) $this->session()->getLang()?->getLocale())
            ->setTitle($code);
        $module->save(Propel::getConnection('TheliaMain'));

        $instance = new $paymentModule();
        $instance->setContainer(static::getContainer());
        static::getContainer()->set('module.'.$code, $instance);

        return $module;
    }

    private function cartOf(Order $order): Cart
    {
        return CartQuery::create()->findPk($order->getCartId()) ?? self::fail('The cart of the order is gone.');
    }

    private function signIn(Customer $customer): void
    {
        $this->session()->setCustomerUser($customer);
    }

    private function linkOf(Order $order): string
    {
        return $this->getService(UnpaidOrderPaymentLinkGenerator::class)->generate($order)
            ?? self::fail('The theme declares no route for the link.');
    }

    /**
     * @param array<string, string>|null $form what is posted, null to open the link
     */
    private function follow(string $link, ?array $form = null): Response
    {
        return $this->request($link, $form);
    }

    /**
     * @param array<string, string>|null $form
     */
    private function request(string $url, ?array $form = null): Response
    {
        $request = Request::create($url, null === $form ? 'GET' : 'POST', $form ?? []);
        $request->setSession($this->session());

        return static::$kernel->handle($request, HttpKernelInterface::SUB_REQUEST);
    }

    private function tokenOf(Response $page): string
    {
        return (string) (new Crawler((string) $page->getContent()))->filter('[data-testid="resume-payment-form"] input[name="_token"]')->attr('value');
    }

    private function assertRefused(string $refusal, Response $response, int $status = Response::HTTP_OK, string $case = ''): void
    {
        self::assertSame($status, $response->getStatusCode(), $case);
        self::assertSame($refusal, (new Crawler((string) $response->getContent()))->filter('[data-testid="resume-payment-refusal"]')->attr('data-refusal'), $case);
    }

    private static function assertRedirectsTo(string $path, Response $response): void
    {
        self::assertTrue($response->isRedirect(), 'Answered '.$response->getStatusCode());
        self::assertSame($path, parse_url((string) $response->headers->get('Location'), \PHP_URL_PATH));
    }

    private function sessionCartId(): ?int
    {
        $cartId = $this->session()->get(Session::SESSION_CART_ID_NAME);

        return null === $cartId ? null : (int) $cartId;
    }

    private function statusId(string $code): int
    {
        return (int) OrderStatusQuery::create()->findOneByCode($code)?->getId();
    }

    private function reloaded(Order $order): Order
    {
        return OrderQuery::create()->findPk($order->getId()) ?? self::fail('The order is gone.');
    }

    private function stockOf(Product $product): float
    {
        return (float) ProductSaleElementsQuery::create()->findOneByProductId($product->getId())?->getQuantity();
    }

    private function acceptTheMandatoryConsents(): void
    {
        $answers = [];

        foreach ($this->getService(ConsentProvider::class)->mandatoryConsents() as $consent) {
            $answers[(string) $consent->getCode()] = ['accepted' => true, 'title' => (string) $consent->getCode(), 'description' => ''];
        }

        (new ConsentAcceptanceStore($this->getService(RequestStack::class)))->replace($answers);
    }
}
