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

namespace FlexyBundle\Tests\Component\Account;

use FlexyBundle\Tests\Support\PaysOnBehalfOfACompany;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Checkout\Service\ConsentProvider;
use Thelia\Domain\Company\CompanyRoleCode;
use Thelia\Domain\Company\Service\CompanyInvitationService;
use Thelia\Domain\Company\Service\CompanyMembershipReader;
use Thelia\Domain\Sales\Impersonation\ImpersonationService;
use Thelia\Domain\Sales\Service\PortfolioResolver;
use Thelia\Domain\Sales\Service\SalesRepPortfolioService;
use Thelia\Model\Currency;
use Thelia\Model\Customer;
use Thelia\Model\OrderApprovalRequestQuery;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Model\Subscription;
use Thelia\Model\SubscriptionPlan;
use Thelia\Tests\Http\Flexy\CompanyAccountTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The account pages while an administrator acts on behalf of the customer: what the core refuses then
 * (the company and its buyers, the answer to an order approval, the life of a subscription) is not
 * offered, and a word says where it is done. The customer themselves sees the forms as ever.
 */
final class ImpersonatedAccountPagesTest extends CompanyAccountTestCase
{
    use PaysOnBehalfOfACompany;

    private const NOTICE = '[data-testid="back-office-only"]';

    private ?AdminSessionInjector $administrator = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->turnOffTheMandatoryConsents();
        $this->getService(CompanyMembershipReader::class)->reset();
    }

    protected function tearDown(): void
    {
        if (null !== $this->administrator) {
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->administrator);
            $this->administrator->clear();
            $this->administrator = null;
        }

        $this->removePaymentListeners();
        $this->getService(ConsentProvider::class)->forgetCache();

        parent::tearDown();
    }

    public function testTheCompanyAndItsBuyersAreReadOnly(): void
    {
        $company = $this->companyWithBillingAddress('Acme');
        $manager = $this->buyer($company, CompanyRoleCode::ADMINISTRATOR);
        $this->buyer($company);
        $pages = [
            '/account/company' => 'form[action="/account/company"]',
            '/account/company/buyers' => 'form[action^="/account/company/"]',
        ];

        $this->signInAs($manager);

        foreach ($pages as $url => $form) {
            $page = $this->page($url);
            self::assertGreaterThan(0, $page->filter($form)->count(), $url.': the customer has the form.');
            self::assertCount(0, $page->filter(self::NOTICE), $url);
        }

        $this->actOnBehalfOf($manager);

        foreach ($pages as $url => $form) {
            $page = $this->page($url);
            self::assertCount(0, $page->filter($form), $url.': no form for what is refused.');
            self::assertCount(0, $page->filter('[data-confirm*="/detach"], [data-testid="company-buyers"] form'), $url);
            self::assertCount(1, $page->filter(self::NOTICE), $url.': the page says where it is done.');
        }
    }

    public function testAnInvitationIsNotAcceptedForTheCustomer(): void
    {
        $company = $this->companyWithBillingAddress('Acme');
        $manager = $this->buyer($company, CompanyRoleCode::ADMINISTRATOR);
        $invitee = $this->customer();
        $token = $this->getService(CompanyInvitationService::class)->createToken($company, (string) $invitee->getEmail(), CompanyRoleCode::BUYER, $manager, null, null, null);
        $url = '/account/company/invitation/'.$token;

        $this->signInAs($invitee);
        self::assertCount(1, $this->page($url)->filter('[data-testid="company-invitation"] form'));

        $this->actOnBehalfOf($invitee);
        $page = $this->page($url);
        self::assertCount(0, $page->filter('[data-testid="company-invitation"] form'));
        self::assertCount(1, $page->filter(self::NOTICE));
    }

    public function testAnOrderApprovalIsNeitherAnsweredNorCommented(): void
    {
        $company = $this->companyWithBillingAddress('Acme');
        $buyer = $this->buyer($company, CompanyRoleCode::BUYER);
        $approver = $this->buyer($company, CompanyRoleCode::APPROVER, $this->customer());
        $this->companies->changeLimits($buyer, '200', null, null);
        $this->getService(CompanyMembershipReader::class)->reset();
        $this->signInWithCart($buyer, $this->cartAtThePaymentStep($buyer, '600'));
        $this->get('/checkout/pay');
        $request = OrderApprovalRequestQuery::create()->filterByCustomerId($buyer->getId())->findOne();
        self::assertNotNull($request);

        $this->actOnBehalfOf($buyer);
        $page = $this->page('/checkout/approval/'.$request->getId());
        self::assertCount(0, $page->filter('[data-testid="approval-comment-form"]'));
        self::assertCount(1, $page->filter(self::NOTICE));

        $this->leaveTheCustomer();
        $this->actOnBehalfOf($approver);
        $page = $this->page('/account/approvals/'.$request->getId());
        self::assertCount(0, $page->filter('[data-testid="approval-decision"] form'));
        self::assertCount(1, $page->filter(self::NOTICE));
    }

    public function testASubscriptionIsOnlyRead(): void
    {
        $customer = $this->customer();
        $subscription = $this->subscriptionOf($customer);
        $show = '/account/subscriptions/'.$subscription->getId();

        $this->signInAs($customer);
        $page = $this->page($show);
        self::assertCount(1, $page->filter('form[action$="/pause"]'));
        self::assertCount(1, $page->filter('a[href$="/cancel"]'));
        self::assertCount(1, $this->page($show.'/cancel')->filter('form[action$="/cancel"]'));

        $this->actOnBehalfOf($customer);
        $page = $this->page($show);
        self::assertCount(0, $page->filter('form[action^="/account/subscriptions/"]'));
        self::assertCount(0, $page->filter('a[href$="/cancel"]'));
        self::assertCount(0, $page->filter('[data-testid="subscription-method"]'));
        self::assertCount(1, $page->filter(self::NOTICE));

        $page = $this->page($show.'/cancel');
        self::assertCount(0, $page->filter('form[action$="/cancel"]'));
        self::assertCount(1, $page->filter(self::NOTICE));
    }

    private function page(string $url): Crawler
    {
        $page = $this->get($url);
        self::assertSame(200, $this->statusCode(), $url);

        return $page;
    }

    private function actOnBehalfOf(Customer $customer): void
    {
        $this->signInAs(null);

        $admin = $this->factory->restrictedAdmin([
            AdminResources::CUSTOMER => [AccessManager::VIEW],
            AdminResources::CUSTOMER_IMPERSONATION => [AccessManager::VIEW],
        ]);
        $admin->eraseCredentials();
        $portfolios = $this->getService(SalesRepPortfolioService::class);
        $portfolios->markSalesRep((int) $admin->getId(), true);
        $admin->setIsSalesRep(1);
        $portfolios->assignCustomers((int) $admin->getId(), [(int) $customer->getId()]);
        $this->getService(PortfolioResolver::class)->reset();

        $dispatcher = $this->getService(EventDispatcherInterface::class);
        $this->administrator = new AdminSessionInjector();
        $this->administrator->setAdmin($admin);
        $dispatcher->addSubscriber($this->administrator);

        $impersonation = $this->getService(ImpersonationService::class);
        $customerId = (int) $customer->getId();
        // The link is asked of the core as the back office asks it, from the session of the administrator.
        $issueTheLink = static function (RequestEvent $event) use ($impersonation, $customerId): void {
            if ('/test-impersonation-entry' === $event->getRequest()->getPathInfo()) {
                $event->setResponse(new RedirectResponse($impersonation->entryUrl($customerId)));
            }
        };
        $dispatcher->addListener(KernelEvents::REQUEST, $issueTheLink, 100);

        try {
            $this->get('/test-impersonation-entry');
        } finally {
            $dispatcher->removeListener(KernelEvents::REQUEST, $issueTheLink);
        }

        $this->get((string) $this->client->getResponse()->headers->get('Location'));
        self::assertTrue($this->client->getResponse()->isRedirection(), 'The entry link opens the shop.');
    }

    private function leaveTheCustomer(): void
    {
        $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->administrator);
        $this->administrator = null;
        $this->client->getCookieJar()->clear();
    }

    private function subscriptionOf(Customer $customer): Subscription
    {
        $connection = $this->getPropelConnection();
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), $this->factory->currency(), ['baseQuantity' => 10]);
        $plan = (new SubscriptionPlan())
            ->setProductId($product->getId())
            ->setPeriodUnit('month')
            ->setPeriodCount(1)
            ->setTrialDays(0)
            ->setPausable(1)
            ->setVisible(1)
            ->setPosition(1);
        $plan->setLocale('en_US')->setTitle('Monthly box');
        $plan->save($connection);

        $subscription = (new Subscription())
            ->setRef('SUB'.strtoupper(bin2hex(random_bytes(6))))
            ->setCustomerId($customer->getId())
            ->setSubscriptionPlanId($plan->getId())
            ->setProductSaleElementsId(ProductSaleElementsQuery::create()->filterByProductId($product->getId())->findOne($connection)?->getId())
            ->setQuantity(1)
            ->setCurrencyId(Currency::getDefaultCurrency()->getId())
            ->setLangId(1)
            ->setPeriodUnit('month')
            ->setPeriodCount(1)
            ->setPausable(1)
            ->setUnitPrice('9.900000')
            ->setDeliveryModuleId(1)
            ->setPaymentModuleId(1)
            ->setStatus('active')
            ->setBillingAnchorDay(1)
            ->setCurrentPeriodStart(new \DateTime('2028-01-01 10:00:00'))
            ->setCurrentPeriodEnd(new \DateTime('2028-02-01 10:00:00'))
            ->setNextBillingAt(new \DateTime('2028-02-01 10:00:00'))
            ->setInstallmentsBilled(1);
        $subscription->save($connection);

        return $subscription;
    }
}
