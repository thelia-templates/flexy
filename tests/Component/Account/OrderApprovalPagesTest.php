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
use Thelia\Domain\Checkout\Service\ConsentProvider;
use Thelia\Domain\Company\CompanyRoleCode;
use Thelia\Domain\Company\Service\CompanyMembershipReader;
use Thelia\Domain\OrderApproval\DTO\OrderApprovalView;
use Thelia\Domain\OrderApproval\OrderApprovalActor;
use Thelia\Domain\OrderApproval\Service\OrderApprovalDecider;
use Thelia\Domain\OrderApproval\Service\OrderApprovalLinks;
use Thelia\Domain\SaleUnit\SaleUnitActivityChecker;
use Thelia\Model\Company;
use Thelia\Model\CurrencyQuery;
use Thelia\Model\Customer;
use Thelia\Model\OrderApprovalRequest;
use Thelia\Model\OrderApprovalRequestQuery;
use Thelia\Model\Map\OrderApprovalRequestItemTableMap;
use Thelia\Model\Map\OrderApprovalRequestTableMap;
use Thelia\Model\Map\ProductTableMap;
use Thelia\Model\OrderQuery;
use Thelia\Model\ProductQuery;
use Thelia\Tests\Http\Flexy\CompanyAccountTestCase;

/**
 * An order a rule of the company holds back, from the pages of the theme: the wait of the buyer,
 * the screens of the approver, and the link that takes the buyer back to the payment.
 */
final class OrderApprovalPagesTest extends CompanyAccountTestCase
{
    use PaysOnBehalfOfACompany;

    protected function setUp(): void
    {
        parent::setUp();

        $this->turnOffTheMandatoryConsents();
        $this->getService(CompanyMembershipReader::class)->reset();
    }

    protected function tearDown(): void
    {
        $this->removePaymentListeners();
        $this->getService(ConsentProvider::class)->forgetCache();

        parent::tearDown();
    }

    public function testAnOrderOverTheLimitOfTheBuyerWaitsOnThePageThatExplainsIt(): void
    {
        [$buyer, , $company] = $this->buyerAndApprover();
        $cart = $this->cartAtThePaymentStep($buyer, '600');
        $this->signInWithCart($buyer, $cart);

        $this->get('/checkout/pay');

        $request = OrderApprovalRequestQuery::create()->filterByCustomerId($buyer->getId())->findOne();
        self::assertNotNull($request, 'Over the limit, paying freezes the cart in a request.');
        self::assertResponseRedirects('/checkout/approval/'.$request->getId());

        $page = $this->client->followRedirect();

        self::assertSame(200, $this->statusCode());
        self::assertCount(1, $page->filter('[data-testid="approval-waiting"]'));
        self::assertCount(1, $page->filter('[data-testid="approval-line"]'));
        self::assertStringContainsString('Your order is waiting for approval', $page->filter('h1')->text());
        self::assertNotEmpty($page->filter('[data-testid="approval-triggers"] li')->count(), 'The reason is told.');
        self::assertCount(1, $page->filter('[data-testid="approval-comment-form"]'));
        self::assertStringContainsString('Approver', $page->filter('[data-testid="approval-approvers"]')->text(), 'The approvers of the company are named.');
        self::assertSame(0, OrderQuery::create()->filterByCustomerId($buyer->getId())->count(), 'No order is placed.');
        self::assertSame($company->getId(), $request->getCompanyId());
    }

    public function testAnOrderWithinTheLimitGoesOnWithoutAWaitingPage(): void
    {
        [$buyer] = $this->buyerAndApprover();
        $this->signInWithCart($buyer, $this->cartAtThePaymentStep($buyer, '100'));

        $this->get('/checkout/pay');

        self::assertSame(0, OrderApprovalRequestQuery::create()->filterByCustomerId($buyer->getId())->count());
        self::assertStringNotContainsString('/checkout/approval', (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testTheWaitingPageIsTheOneOfTheBuyerWhoAskedAndNobodyElses(): void
    {
        [$buyer, $approver, $company] = $this->buyerAndApprover();
        $request = $this->submitOverTheLimit($buyer);

        $this->signInAs($approver);
        $this->get('/checkout/approval/'.$request->getId());
        self::assertSame(404, $this->statusCode(), 'The approver reads the request in the account.');

        $this->signInAs($this->buyer($this->company('Other')));
        $this->get('/checkout/approval/'.$request->getId());
        self::assertSame(404, $this->statusCode(), 'A buyer of another company does not even know it exists.');
    }

    public function testTheBuyerLeavesACommentWhileTheRequestWaits(): void
    {
        [$buyer] = $this->buyerAndApprover();
        $request = $this->submitOverTheLimit($buyer);
        $this->signInAs($buyer);
        $page = $this->get('/checkout/approval/'.$request->getId());

        $this->client->request('POST', '/account/approvals/'.$request->getId().'/comment', ['_token' => $this->tokenOf($page), 'comment' => 'Needed for monday']);

        self::assertResponseRedirects('/checkout/approval/'.$request->getId().'?success=commented');
        self::assertSame('Needed for monday', $this->fresh($request)->getBuyerComment());

        $this->client->request('POST', '/account/approvals/'.$request->getId().'/comment', ['_token' => 'forged', 'comment' => 'Hijacked']);
        self::assertSame(403, $this->statusCode(), 'A comment without the token of the page is refused.');
        self::assertSame('Needed for monday', $this->fresh($request)->getBuyerComment());
    }

    public function testTheApprovalsEntryOfTheMenuIsForWhoMayDecideAndForWhoAsked(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $link = 'a[href="/account/approvals"]';

        $this->signInAs($buyer);
        self::assertCount(0, $this->get('/account')->filter($link), 'A buyer who cannot decide and asked for nothing has no entry.');
        self::assertCount(1, $this->get('/account/approvals')->filter('[data-testid="approval-list-empty"]'));

        $this->signInAs($approver);
        self::assertGreaterThan(0, $this->get('/account')->filter($link)->count());
        $this->get('/account/approvals');
        self::assertSame(200, $this->statusCode());

        $this->signInAs($this->customer());
        self::assertCount(0, $this->get('/account')->filter($link), 'Nor a customer of no company.');
        $this->get('/account/approvals');
        self::assertSame(404, $this->statusCode());
    }

    public function testTheBuyerFindsTheirOwnRequestsInTheAccountAndNotTheOnesOfTheirColleagues(): void
    {
        [$buyer, $approver, $company] = $this->buyerAndApprover();
        $colleague = $this->buyer($company);
        $this->companies->changeLimits($colleague, '200', null, null);
        $theirs = $this->submitOverTheLimit($colleague);
        $accepted = $this->submitOverTheLimit($buyer);
        $this->getService(OrderApprovalDecider::class)->accept((int) $accepted->getId(), OrderApprovalActor::customer($approver));
        $pending = $this->submitOverTheLimit($buyer);

        $this->signInAs($buyer);
        self::assertGreaterThan(0, $this->get('/account')->filter('a[href="/account/approvals"]')->count());
        $page = $this->get('/account/approvals');

        self::assertSame(200, $this->statusCode());
        self::assertEqualsCanonicalizing(
            ['/account/approvals/'.$accepted->getId(), '/account/approvals/'.$pending->getId()],
            $page->filter('[data-testid="approval-list-item"] a')->each(static fn ($link): string => (string) $link->attr('href')),
            'Whatever became of them.',
        );
        self::assertStringNotContainsString('/account/approvals/'.$theirs->getId(), $page->html());
    }

    public function testTheListHoldsTheRequestsOfTheCompanyOfTheApproverAndNoOtherOne(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $mine = $this->submitOverTheLimit($buyer);
        [$otherBuyer] = $this->buyerAndApprover(name: 'Other');
        $theirs = $this->submitOverTheLimit($otherBuyer);

        $this->signInAs($approver);
        $page = $this->get('/account/approvals');

        $hrefs = $page->filter('[data-testid="approval-list-item"] a')->each(static fn ($link): string => (string) $link->attr('href'));
        self::assertSame(['/account/approvals/'.$mine->getId()], $hrefs);
        self::assertStringNotContainsString('/account/approvals/'.$theirs->getId(), $page->html());

        $this->get('/account/approvals/'.$theirs->getId());
        self::assertSame(404, $this->statusCode());
    }

    public function testTheListIsPaged(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();

        for ($i = 0; $i < 11; ++$i) {
            $this->submitOverTheLimit($buyer);
        }

        $this->signInAs($approver);
        self::assertCount(10, $this->get('/account/approvals')->filter('[data-testid="approval-list-item"]'));
        self::assertCount(1, $this->get('/account/approvals?page=2')->filter('[data-testid="approval-list-item"]'));
    }

    public function testTheRequestStatesTheDiscountAndTheDeliveryBesideItsLines(): void
    {
        if (!property_exists(OrderApprovalView::class, 'deliveryAmount')) {
            self::markTestSkipped('The core does not state what is added to the lines of a request.');
        }

        [$buyer, $approver] = $this->buyerAndApprover();
        $request = $this->submitOverTheLimit($buyer);
        $request->setPostage('12')->setPostageTax('2')->setDiscount('20')->setTotalAmount('592')->save($this->getPropelConnection());

        $this->signInAs($approver);
        $page = $this->get('/account/approvals/'.$request->getId());

        self::assertStringContainsString('20', $page->filter('[data-testid="approval-discount"]')->text());
        self::assertStringContainsString('12', $page->filter('[data-testid="approval-delivery"]')->text());
        self::assertCount(0, $page->filter('[data-testid="approval-gift-wrapping"]'), 'No wrapping, no line.');
    }

    public function testTheApproverSeesTheFrozenLinesAndRejectsWithAReasonTheBuyerReads(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $request = $this->submitOverTheLimit($buyer);

        $this->signInAs($approver);
        $page = $this->get('/account/approvals/'.$request->getId());

        self::assertSame(200, $this->statusCode());
        self::assertCount(1, $page->filter('[data-testid="approval-line"]'));
        self::assertCount(1, $page->filter('[data-testid="approval-accept-form"]'));
        $token = $this->tokenOf($page);

        $this->client->request('POST', '/account/approvals/'.$request->getId().'/reject', ['_token' => $token, 'reason' => '  ']);
        self::assertSame(422, $this->statusCode(), 'A refusal needs its reason.');
        self::assertSame('pending', $this->fresh($request)->getStatus());

        $this->client->request('POST', '/account/approvals/'.$request->getId().'/reject', ['_token' => $token, 'reason' => 'Over the budget of the quarter']);
        self::assertResponseRedirects('/account/approvals/'.$request->getId().'?success=rejected');
        self::assertSame('rejected', $this->fresh($request)->getStatus());

        $this->signInAs($buyer);
        $seen = $this->get('/account/approvals/'.$request->getId());
        self::assertStringContainsString('Over the budget of the quarter', $seen->filter('[data-testid="approval-reason"]')->text());
        self::assertCount(0, $seen->filter('[data-testid="approval-decision"]'), 'Nothing left to decide.');
        $history = $seen->filter('[data-testid="approval-history"]')->text();
        self::assertStringContainsString('Request rejected', $history, 'The history names each step in words, not by its stored code.');
        self::assertStringNotContainsString('· rejected ·', $history);
    }

    public function testTheApproverAcceptsAndTheBuyerCanPayFromHisRequest(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $request = $this->submitOverTheLimit($buyer);

        $this->signInAs($approver);
        $page = $this->get('/account/approvals/'.$request->getId());
        $this->client->request('POST', '/account/approvals/'.$request->getId().'/accept', ['_token' => $this->tokenOf($page), 'comment' => 'Go']);

        self::assertResponseRedirects('/account/approvals/'.$request->getId().'?success=accepted');
        self::assertSame('accepted', $this->fresh($request)->getStatus());

        $this->signInAs($buyer);
        self::assertCount(1, $this->get('/account/approvals/'.$request->getId())->filter('[data-testid="approval-resume"]'));
    }

    public function testAcceptingIsRefusedWithTheLinesThatCanNoLongerBeOrdered(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $request = $this->submitOverTheLimit($buyer);
        $line = $request->getOrderApprovalRequestItems()->getFirst();
        ProductQuery::create()->filterById($line->getProductId())->update(['Visible' => 0], $this->getPropelConnection());
        ProductTableMap::clearInstancePool();

        $this->signInAs($approver);
        $page = $this->get('/account/approvals/'.$request->getId());
        self::assertCount(1, $page->filter('[data-testid="approval-line-unavailable"]'), 'The screen says it before the decision.');

        $page = $this->client->request('POST', '/account/approvals/'.$request->getId().'/accept', ['_token' => $this->tokenOf($page)]);

        self::assertSame(409, $this->statusCode());
        self::assertStringContainsString((string) $line->getTitle(), $page->filter('[data-testid="approval-lines-unavailable"]')->text());
        self::assertSame('pending', $this->fresh($request)->getStatus());
    }

    public function testADecisionIsRefusedToWhoMayNotTakeIt(): void
    {
        [$buyer] = $this->buyerAndApprover();
        $request = $this->submitOverTheLimit($buyer);

        // The buyer who asked sees the request but does not decide on it: no button, and no route.
        $this->signInAs($buyer);
        $own = $this->get('/account/approvals/'.$request->getId());
        self::assertSame(200, $this->statusCode());
        self::assertCount(0, $own->filter('[data-testid="approval-decision"]'));
        $token = $this->tokenOf($this->get('/checkout/approval/'.$request->getId()));
        $this->client->request('POST', '/account/approvals/'.$request->getId().'/accept', ['_token' => $token]);
        self::assertSame(403, $this->statusCode());
        $this->client->request('POST', '/account/approvals/'.$request->getId().'/reject', ['_token' => $token, 'reason' => 'No']);
        self::assertSame(403, $this->statusCode());

        // An approver of another company does not know the request, whatever they hold on their side.
        [$otherBuyer, $otherApprover] = $this->buyerAndApprover('Other');
        $otherRequest = $this->submitOverTheLimit($otherBuyer);
        $this->signInAs($otherApprover);
        $token = $this->tokenOf($this->get('/account/approvals/'.$otherRequest->getId()));
        $this->client->request('POST', '/account/approvals/'.$request->getId().'/accept', ['_token' => $token]);
        self::assertSame(404, $this->statusCode());

        self::assertSame('pending', $this->fresh($request)->getStatus());
    }

    public function testTheLinkOfTheEmailTakesTheBuyerBackToThePaymentStepWithTheFrozenCart(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $request = $this->submitOverTheLimit($buyer);
        $this->getService(OrderApprovalDecider::class)->accept((int) $request->getId(), OrderApprovalActor::customer($approver));

        $this->signInAsWithoutACart($buyer);
        $this->client->request('GET', $this->resumeUrl($request));

        self::assertResponseRedirects('/checkout/payment');
        $page = $this->client->followRedirect();
        self::assertSame(200, $this->statusCode(), 'The payment step of the tunnel, no screen in between.');
        self::assertStringContainsString('Payment', $page->filter('title')->text(), 'The payment step.');
        self::assertSame(1, \Thelia\Model\CartQuery::create()->filterByOrderApprovalRequestId($request->getId())->count());
        self::assertCount(1, $page->filter('.Summary'));
        self::assertCount(0, $page->filter('.PromoCode'), 'A code has no place on an order that was approved with its discount.');
    }

    public function testTheLinkOfTheEmailPutsTheBuyerBackOnTheSaleUnitThatHasNoDomain(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $request = $this->submitOverTheLimit($buyer);
        $unit = $this->factory->saleUnit(['url' => null]);
        $this->getService(SaleUnitActivityChecker::class)->reset();
        $request->setSaleUnitId($unit->getId())->save($this->getPropelConnection());
        $this->getService(OrderApprovalDecider::class)->accept((int) $request->getId(), OrderApprovalActor::customer($approver));

        $this->signInAsWithoutACart($buyer);
        $this->client->request('GET', $this->resumeUrl($request));
        $this->client->followRedirect();

        self::assertSame(200, $this->statusCode());
        self::assertSame(
            (int) $unit->getId(),
            (int) \Thelia\Model\CartQuery::create()->filterByOrderApprovalRequestId($request->getId())->findOne()?->getSaleUnitId(),
            'The cart stays on the unit whose stock the order was approved on.',
        );
    }

    public function testThePaymentStepShowsTheOrderInTheCurrencyItWasApprovedIn(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $request = $this->submitOverTheLimit($buyer);
        $dollar = CurrencyQuery::create()->findOneByCode('USD') ?? self::fail('No dollar installed.');
        $request->setCurrencyId($dollar->getId())->save($this->getPropelConnection());
        $this->getService(OrderApprovalDecider::class)->accept((int) $request->getId(), OrderApprovalActor::customer($approver));

        $this->signInAsWithoutACart($buyer);
        $this->client->request('GET', $this->resumeUrl($request));
        self::assertResponseRedirects('/checkout/payment');
        $summary = $this->client->followRedirect()->filter('.Summary')->first()->text();

        self::assertStringContainsString('$', $summary);
        self::assertStringNotContainsString('€', $summary);
    }

    public function testTheLinkOfAnOrderWhoseProductWasDeletedLeadsToTheRequestThatSaysSo(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $request = $this->submitOverTheLimit($buyer);
        $line = $request->getOrderApprovalRequestItems()->getFirst();
        $this->getService(OrderApprovalDecider::class)->accept((int) $request->getId(), OrderApprovalActor::customer($approver));
        ProductQuery::create()->findPk($line->getProductId())->delete($this->getPropelConnection());
        OrderApprovalRequestItemTableMap::clearInstancePool();
        OrderApprovalRequestTableMap::clearInstancePool();

        $this->signInAsWithoutACart($buyer);
        $this->client->request('GET', $this->resumeUrl($request));

        self::assertResponseRedirects('/account/approvals/'.$request->getId());
        $page = $this->client->followRedirect();
        self::assertSame(200, $this->statusCode());
        self::assertStringContainsString((string) $line->getTitle(), $page->filter('[data-testid="approval-lines-gone"]')->text());
        self::assertCount(0, $page->filter('[data-testid="approval-resume"]'), 'A payment that cannot be made is not offered.');
    }

    public function testAnAlteredOrForeignOrUnusableLinkIsRefusedAlike(): void
    {
        [$buyer, $approver, $company] = $this->buyerAndApprover();
        $request = $this->submitOverTheLimit($buyer);
        $this->getService(OrderApprovalDecider::class)->accept((int) $request->getId(), OrderApprovalActor::customer($approver));
        $pending = $this->submitOverTheLimit($buyer);
        $valid = $this->resumeUrl($request);
        $answers = [];

        $this->signInAsWithoutACart($buyer);
        foreach ([
            'altered' => str_replace('request='.$request->getId(), 'request='.$pending->getId(), $valid),
            'unsigned' => '/checkout/approval/resume?request='.$request->getId(),
            'not accepted' => $this->resumeUrl($pending),
        ] as $case => $url) {
            $this->client->request('GET', $url);
            self::assertResponseRedirects('/checkout/cart', null, $case);
            $answers[$case] = $this->client->followRedirect()->filter('body')->text();
            self::assertStringContainsString('This link is no longer valid.', $answers[$case], $case);
        }

        $this->signInAsWithoutACart($this->buyer($company));
        $this->client->request('GET', $valid);
        self::assertResponseRedirects('/checkout/cart', null, 'the request of another buyer');
        self::assertStringContainsString('This link is no longer valid.', $this->client->followRedirect()->filter('body')->text());
        self::assertSame(0, \Thelia\Model\CartQuery::create()->filterByOrderApprovalRequestId($request->getId())->count(), 'No cart is rebuilt for anybody.');
    }

    public function testAVisitorFollowingTheLinkSignsInFirstAndComesBackToIt(): void
    {
        [$buyer, $approver] = $this->buyerAndApprover();
        $request = $this->submitOverTheLimit($buyer);
        $this->getService(OrderApprovalDecider::class)->accept((int) $request->getId(), OrderApprovalActor::customer($approver));
        $this->signInAs(null);
        $this->client->getCookieJar()->clear();
        $url = $this->resumeUrl($request);

        $this->client->request('GET', $url);

        self::assertResponseRedirects();
        $location = (string) $this->client->getResponse()->headers->get('Location');
        self::assertStringContainsString('/login', $location);
        self::assertStringContainsString('/checkout/approval/resume?_expiration', $location, 'The way back is the signed link.');
    }

    /**
     * @return array{0: Customer, 1: Customer, 2: Company}
     */
    private function buyerAndApprover(string $name = 'Acme'): array
    {
        $company = $this->companyWithBillingAddress($name);
        $buyer = $this->buyer($company, CompanyRoleCode::BUYER);
        $approver = $this->buyer($company, CompanyRoleCode::APPROVER, $this->customer());
        $this->companies->changeLimits($buyer, '200', null, null);
        $this->getService(CompanyMembershipReader::class)->reset();

        return [$buyer, $approver, $company];
    }

    /**
     * The buyer pays an order over his limit, through the page of the theme: the request is the one the payment wrote.
     */
    private function submitOverTheLimit(Customer $buyer): OrderApprovalRequest
    {
        $this->signInWithCart($buyer, $this->cartAtThePaymentStep($buyer, '600'));
        $before = OrderApprovalRequestQuery::create()->filterByCustomerId($buyer->getId())->count();

        $this->client->request('GET', '/checkout/pay');

        $requests = OrderApprovalRequestQuery::create()->filterByCustomerId($buyer->getId())->orderById('desc')->find();
        self::assertCount($before + 1, $requests, 'The payment stopped on an approval.');

        return $requests->getFirst();
    }

    /**
     * The sign-in helpers keep the cart of the last one in every request: here the session must hold the cart the link rebuilds.
     */
    private function signInAsWithoutACart(Customer $customer): void
    {
        $this->signInAs(null);
        $this->signInAs($customer);
    }

    private function resumeUrl(OrderApprovalRequest $request): string
    {
        return $this->getService(OrderApprovalLinks::class)->resumeUrl($request);
    }

    private function fresh(OrderApprovalRequest $request): OrderApprovalRequest
    {
        $request->reload();

        return $request;
    }
}
