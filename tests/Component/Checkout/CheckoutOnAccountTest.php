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

use FlexyBundle\Event\CheckoutEvents;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Thelia\Domain\Checkout\Enum\CheckoutDisplayMode;
use Thelia\Domain\Checkout\Service\ConsentProvider;
use Thelia\Domain\Credit\Service\OnAccountModules;
use Thelia\Domain\Credit\Service\OutstandingCalculator;
use Thelia\Domain\TradeTerms\TradeTermsModuleFilter;
use Thelia\Domain\TradeTerms\TradeTermsResolver;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Model\Cart;
use Thelia\Model\CartQuery;
use Thelia\Model\Map\CartTableMap;
use Thelia\Model\OrderQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\ConsentQuery;
use Thelia\Model\Customer;
use Thelia\Model\Map\ConsentTableMap;
use Thelia\Model\ModuleQuery;
use Thelia\Model\TradeTerms;
use Thelia\Model\TradeTermsAssignment;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\Flexy\CustomerSessionInjector;
use Thelia\Tests\Support\Payment\OnAccountTestPaymentModule;
use Thelia\Tests\Support\Payment\UsesInstantPaymentModules;

/**
 * The payment step and the placement for a buyer who may pay on account, from a browser's point of view.
 *
 * The step says why the payment on account is not offered when the core withholds it (a blocked account, an order
 * over what is left of the limit) without a figure, says nothing to a buyer with no right to it, and recalls the
 * delay of the buyer's terms when it is offered. A refusal at the placement lands the buyer back on the payment
 * step with that one reason. Boots the host kernel on the test database `bin/test-prepare` creates.
 */
final class CheckoutOnAccountTest extends WebIntegrationTestCase
{
    use UsesInstantPaymentModules;

    private FixtureFactory $factory;
    private CustomerSessionInjector $injector;

    protected function setUp(): void
    {
        parent::setUp();
        $this->factory = new FixtureFactory($this->getPropelConnection());
        $this->injector = new CustomerSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);
        ConsentTableMap::clearInstancePool();
        foreach (ConsentQuery::create()->filterByActive(1)->find($this->getPropelConnection()) as $consent) {
            $consent->setActive(0)->save($this->getPropelConnection());
        }
        $this->getService(ConsentProvider::class)->forgetCache();
        foreach ([TradeTermsResolver::class, TradeTermsModuleFilter::class, OnAccountModules::class, OutstandingCalculator::class] as $service) {
            $this->getService($service)->reset();
        }
    }

    protected function tearDown(): void
    {
        $this->injector->clear();
        $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);
        $this->uninstallThePaymentModules(static::getContainer());
        parent::tearDown();
        // The display mode a test wrote went with its transaction, not out of the cache.
        ConfigQuery::resetCache();
    }

    public function testAnOrderOverWhatIsLeftIsTurnedDownWithoutAnyFigure(): void
    {
        $this->readyCart('4321.00', '5000.00');

        $notice = $this->refusalNoticeOf($this->requestThePaymentStep());

        self::assertStringContainsString('Payment on account is not available for this order', $notice);
        self::assertDoesNotMatchRegularExpression('/\d/', $notice, 'The notice carries no figure.');
        $this->assertNoLimitOnThePage('4321');
    }

    public function testABlockedAccountIsTurnedDownWithoutAnyFigure(): void
    {
        $this->readyCart('7654.00', '100.00', blocked: true);

        $notice = $this->refusalNoticeOf($this->requestThePaymentStep());

        self::assertStringContainsString('Payment on account is not available for this order', $notice);
        self::assertDoesNotMatchRegularExpression('/\d/', $notice);
        $this->assertNoLimitOnThePage('7654');
    }

    public function testABuyerWithNoRightToPayOnAccountIsToldNothing(): void
    {
        $this->readyCart('4321.00', '5000.00', entitled: false);

        $crawler = $this->requestThePaymentStep();

        self::assertCount(0, $crawler->filter('[data-testid="checkout-on-account-refusal"]'));
        self::assertCount(0, $crawler->filter('[data-testid="payment-on-account-delay"]'));
        self::assertStringNotContainsString('Payment on account', $crawler->text());
    }

    public function testAnOrderThatFitsIsOfferedWithNoRefusal(): void
    {
        $this->readyCart('4321.00', '100.00', ['PaymentDelayStart' => 'invoice_date']);

        $crawler = $this->requestThePaymentStep();

        self::assertCount(0, $crawler->filter('[data-testid="checkout-on-account-refusal"]'));
    }

    public function testTheDelayIsRecalledFromTheInvoiceDate(): void
    {
        $this->readyCart('4321.00', '100.00', ['PaymentDelayStart' => 'invoice_date']);

        $crawler = $this->requestThePaymentStep();

        self::assertSame('Payment due 30 days from the invoice date', $this->squash($crawler->filter('[data-testid="payment-on-account-delay"]')->text()));
    }

    public function testTheDelayIsRecalledFromTheEndOfTheMonth(): void
    {
        $this->readyCart('4321.00', '100.00', ['PaymentDelayStart' => 'end_of_month']);

        $crawler = $this->requestThePaymentStep();

        self::assertSame('Payment due 30 days end of month', $this->squash($crawler->filter('[data-testid="payment-on-account-delay"]')->text()));
    }

    public function testANilDelayIsRecalledWithoutADayCount(): void
    {
        $this->readyCart('4321.00', '100.00', ['PaymentDelayStart' => 'invoice_date', 'PaymentDelayDays' => 0]);
        self::assertSame('Payment due on receipt of the invoice', $this->squash($this->requestThePaymentStep()->filter('[data-testid="payment-on-account-delay"]')->text()));

        $this->readyCart('4321.00', '100.00', ['PaymentDelayStart' => 'end_of_month', 'PaymentDelayDays' => 0]);
        self::assertSame('Payment due at the end of the month', $this->squash($this->requestThePaymentStep()->filter('[data-testid="payment-on-account-delay"]')->text()));
    }

    public function testNoDelayIsRecalledOnceThePaymentOnAccountIsWithheld(): void
    {
        $this->readyCart('4321.00', '5000.00', ['PaymentDelayStart' => 'end_of_month']);

        self::assertCount(0, $this->requestThePaymentStep()->filter('[data-testid="payment-on-account-delay"]'));
    }

    public function testTheProgressionBarDoesNotDrawTheStepThatJudgesTheCredit(): void
    {
        $this->readyCart('4321.00', '100.00', paymentOnAccount: true);

        $crawler = $this->requestThePaymentStep();

        self::assertStringNotContainsString('credit.on_account', $crawler->text());
    }

    public function testACartLeftOnAnAccountThatCannotPayAnyMoreStillReachesThePaymentStepWithOneReason(): void
    {
        $cart = $this->readyCart('4321.00', '5000.00', paymentOnAccount: true);

        $crawler = $this->requestThePaymentStep();

        self::assertSame(1, substr_count($this->squash($crawler->text()), 'Payment on account is not available for this order'), 'The reason is said once.');
        self::assertNull($this->reread($cart)->getPaymentModuleId(), 'The module that is refused is not left on the cart.');
    }

    public function testTheOnePageCheckoutLetsTheBuyerPayAnotherWayOnceTheAccountIsRefused(): void
    {
        $this->layTheCheckoutOutOnOnePage();
        $cart = $this->readyCart('4321.00', '5000.00', paymentOnAccount: true);

        $crawler = $this->client->request('GET', '/checkout/cart');

        self::assertResponseIsSuccessful();
        self::assertNull($this->reread($cart)->getPaymentModuleId(), 'The module that is refused is not left on the cart.');
        self::assertStringContainsString('Payment on account is not available for this order', $this->refusalNoticeOf($crawler), 'The payment section is open and says why.');
    }

    public function testTheOnePageCheckoutLetsTheBuyerPayAnotherWayWhenTheOrderOutgrowsTheCreditOnThePage(): void
    {
        $this->layTheCheckoutOutOnOnePage();
        $cart = $this->readyCart('4321.00', '100.00', paymentOnAccount: true);
        $page = $this->client->request('GET', '/checkout/cart');
        self::assertNotNull($this->reread($cart)->getPaymentModuleId(), 'Within the limit, the choice is kept.');
        $this->reread($cart)->getCartItems()->getFirst()->setPrice('5000')->setPromoPrice('5000')->save($this->getPropelConnection());

        $tunnel = $page->filter('[data-live-name-value="Organisms:CheckoutOnePage:Base"]');
        $this->client->request(
            'POST',
            $tunnel->attr('data-live-url-value').'/reconsiderTheTunnel',
            ['data' => json_encode(['props' => json_decode((string) $tunnel->attr('data-live-props-value'), true, 512, \JSON_THROW_ON_ERROR), 'updated' => new \stdClass(), 'args' => []], \JSON_THROW_ON_ERROR)],
            [],
            ['HTTP_ACCEPT' => 'application/vnd.live-component+html', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'],
        );

        self::assertResponseIsSuccessful();
        self::assertNull($this->reread($cart)->getPaymentModuleId());
        self::assertStringContainsString(CheckoutEvents::PAYMENT_PARTS_CHANGED, (string) $this->client->getResponse()->getContent(), 'The payment section already on the page is told to read the cart again.');
    }

    public function testTheOnePageCheckoutDrawsNoSectionForTheStepThatJudgesTheCredit(): void
    {
        $this->layTheCheckoutOutOnOnePage();
        $this->readyCart('4321.00', '100.00', paymentOnAccount: true);

        $crawler = $this->client->request('GET', '/checkout/cart');

        self::assertCount(1, $crawler->filter('#checkout-step-payment'), 'Control: the payment is a section.');
        self::assertStringNotContainsString('credit.on_account', $crawler->html());
    }

    private function layTheCheckoutOutOnOnePage(): void
    {
        ConfigQuery::write('checkout_display_mode', CheckoutDisplayMode::OnePage->value);
        ConfigQuery::resetCache();
    }

    public function testAnOrderTheCreditRefusesAtTheValidationSendsTheBuyerBackWithOneReason(): void
    {
        $cart = $this->readyCart('4321.00', '100.00', paymentOnAccount: true, blocked: true);

        $this->client->request('GET', '/checkout/pay');

        self::assertResponseRedirects('/checkout/payment');
        self::assertSame(0, OrderQuery::create()->filterByCartId($cart->getId())->count());

        $crawler = $this->client->followRedirect();

        self::assertSame(1, substr_count($this->squash($crawler->text()), 'Payment on account is not available for this order'), 'The reason is said once.');
    }

    public function testAnOrderTheCreditRefusesWhileItIsPlacedSendsTheBuyerBackWithOneReason(): void
    {
        $cart = $this->readyCart('4321.00', '100.00', paymentOnAccount: true);
        $customer = $cart->getCustomer() ?? self::fail('No customer.');

        // The account is blocked after the checkout judged the cart, before the order is written.
        $this->getService(EventDispatcherInterface::class)->addListener(TheliaEvents::ORDER_PAY, $block = static function () use ($customer): void {
            $customer->setCreditBlocked(1)->save();
        }, 1024);

        try {
            $this->client->request('GET', '/checkout/pay');
        } finally {
            $this->getService(EventDispatcherInterface::class)->removeListener(TheliaEvents::ORDER_PAY, $block);
        }

        self::assertResponseRedirects('/checkout/payment');
        self::assertNull($this->reread($cart)->getPaymentModuleId(), 'The module that was refused is not left on the cart.');

        $crawler = $this->client->followRedirect();

        self::assertSame(1, substr_count($this->squash($crawler->text()), 'Payment on account is not available for this order'));
    }

    public function testAnOrderThatNoLongerFitsTheLimitAtTheValidationSendsTheBuyerBackWithOneReason(): void
    {
        $cart = $this->readyCart('4321.00', '100.00', paymentOnAccount: true);
        $customer = $cart->getCustomer() ?? self::fail('No customer.');

        // The cart fitted when the payment step judged it: another order of the buyer then used the credit up.
        $this->countAnOrderInTheOutstanding($customer, '4300.00');

        $this->client->request('GET', '/checkout/pay');

        self::assertResponseRedirects('/checkout/payment');
        self::assertSame(0, OrderQuery::create()->filterByCartId($cart->getId())->count(), 'The order is refused, not placed.');
        self::assertNull($this->reread($cart)->getPaymentModuleId(), 'The module that was refused is not left on the cart.');

        $this->assertTheBuyerIsToldTheCreditReasonOnly($this->client->followRedirect());
    }

    public function testAnOrderThatNoLongerFitsTheLimitWhileItIsPlacedSendsTheBuyerBackWithOneReason(): void
    {
        $cart = $this->readyCart('4321.00', '100.00', paymentOnAccount: true);
        $customer = $cart->getCustomer() ?? self::fail('No customer.');

        // Another order of the buyer is counted in the outstanding after the checkout judged the cart, before this one is written.
        $this->getService(EventDispatcherInterface::class)->addListener(TheliaEvents::ORDER_PAY, $use = function () use ($customer): void {
            $this->countAnOrderInTheOutstanding($customer, '4300.00');
        }, 1024);

        try {
            $this->client->request('GET', '/checkout/pay');
        } finally {
            $this->getService(EventDispatcherInterface::class)->removeListener(TheliaEvents::ORDER_PAY, $use);
        }

        self::assertResponseRedirects('/checkout/payment');
        // The order written in this transaction is rolled back with it, which the transaction of the test only does
        // when it ends: what shows it is refused is that it was never counted in the outstanding of the buyer.
        self::assertSame(0, OrderQuery::create()->filterByCartId($cart->getId())->filterByOutstanding(1)->count(), 'The order is refused, not counted.');
        self::assertNull($this->reread($cart)->getPaymentModuleId(), 'The module that was refused is not left on the cart.');

        $this->assertTheBuyerIsToldTheCreditReasonOnly($this->client->followRedirect());
    }

    private function countAnOrderInTheOutstanding(Customer $customer, string $price): void
    {
        $order = $this->factory->order($customer);
        $this->factory->orderProduct($order, ['price' => $price, 'promoPrice' => $price]);
        $order->setOutstanding(1)->save($this->getPropelConnection());
        $this->getService(OutstandingCalculator::class)->reset();
    }

    /**
     * The credit reason, once, with no figure; and neither the wording of the core nor the generic failure of a payment.
     */
    private function assertTheBuyerIsToldTheCreditReasonOnly(Crawler $crawler): void
    {
        $page = $this->squash($crawler->text());

        self::assertSame(1, substr_count($page, 'Payment on account is not available for this order'), 'The credit reason is said once.');
        self::assertDoesNotMatchRegularExpression('/\d/', $this->refusalNoticeOf($crawler), 'The notice carries no figure.');
        $this->assertNoLimitOnThePage('4321');
        self::assertStringNotContainsString('4300', (string) $this->client->getResponse()->getContent());
        self::assertCount(0, $crawler->filter('.SnackBar--error:not([data-testid="checkout-on-account-refusal"])'), 'No message but the credit reason: no flash of the core, no failure of the payment.');
    }

    private function requestThePaymentStep(): Crawler
    {
        $crawler = $this->client->request('GET', '/checkout/payment');

        self::assertResponseIsSuccessful();

        return $crawler;
    }

    private function refusalNoticeOf(Crawler $crawler): string
    {
        $notice = $crawler->filter('[data-testid="checkout-on-account-refusal"]');
        self::assertCount(1, $notice, 'The payment step says why the payment on account is not offered.');

        return $this->squash($notice->text());
    }

    private function assertNoLimitOnThePage(string $limit): void
    {
        $html = (string) $this->client->getResponse()->getContent();

        self::assertStringNotContainsString($limit, $html);
        self::assertStringNotContainsString(number_format((float) $limit, 0, '.', ','), $html);
    }

    private function squash(string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $text));
    }

    private function reread(Cart $cart): Cart
    {
        CartTableMap::clearInstancePool();

        return CartQuery::create()->findPk($cart->getId(), $this->getPropelConnection()) ?? self::fail('The cart went away.');
    }

    private function readyCart(string $limit, string $price, array $terms = [], bool $blocked = false, bool $entitled = true, bool $paymentOnAccount = false): Cart
    {
        $connection = $this->getPropelConnection();
        $country = $this->factory->country();
        $customer = $this->factory->customer($this->factory->customerTitle());
        if ($blocked) {
            $customer->setCreditBlocked(1)->save($connection);
        }
        $address = $this->factory->address($customer, $country);
        $cart = $this->factory->cart($customer);
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(['isDefault' => false]), $this->factory->currency(), ['baseQuantity' => 100]);
        $product->setVirtual(1)->save($connection);
        $this->factory->cartItem($cart, $product, null, ['price' => $price, 'promoPrice' => $price]);

        if ($entitled) {
        $termsRow = new TradeTerms();
        $termsRow->setCode('credit'.uniqid());
        $termsRow->setLocale('en_US')->setTitle('credit');
        $termsRow->setCreditLimit($limit)->setPaymentDelayDays(30);
        foreach ($terms as $column => $value) {
            $termsRow->{'set'.$column}($value);
        }
        $termsRow->save($connection);
        (new TradeTermsAssignment())->setTradeTermsId($termsRow->getId())->setCustomerId($customer->getId())->save($connection);
        }

        $module = $this->installPaymentModule(OnAccountTestPaymentModule::class, static::getContainer(), $connection);
        $cart
            ->setAddressDeliveryId($this->factory->cartAddress($address, $country)->getId())
            ->setAddressInvoiceId($this->factory->cartAddress($address, $country)->getId())
            ->setDeliveryModuleId((int) ModuleQuery::create()->findOneByCode('VirtualProductDelivery')->getId())
            ->setPaymentModuleId($paymentOnAccount ? $module->getId() : null)
            ->setPostage('0')
            ->setPostageTax('0')
            ->save($connection);

        $this->injector->setCustomer($customer);
        $this->injector->setCart($cart);

        return $cart;
    }
}
