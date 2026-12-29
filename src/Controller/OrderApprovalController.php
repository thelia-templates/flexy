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

namespace FlexyBundle\Controller;

use FlexyBundle\Service\CollectionPaginator;
use FlexyBundle\Service\CompanyAccount;
use FlexyBundle\Service\OrderApprovalsEntry;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Domain\Company\CompanyPermission;
use Thelia\Domain\OrderApproval\DTO\OrderApprovalLineView;
use Thelia\Domain\OrderApproval\DTO\OrderApprovalListFilter;
use Thelia\Domain\OrderApproval\DTO\OrderApprovalView;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalAlreadyDecidedException;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalCommentRequiredException;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalDecisionRefusedException;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalException;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalExpiredException;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalInProgressException;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalLinesUnavailableException;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalNotFoundException;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalReasonRequiredException;
use Thelia\Domain\OrderApproval\Exception\OrderApprovalResumeRefusedException;
use Thelia\Domain\OrderApproval\OrderApprovalActor;
use Thelia\Domain\OrderApproval\OrderApprovalStatus;
use Thelia\Domain\OrderApproval\Service\OrderApprovalAccess;
use Thelia\Domain\OrderApproval\Service\OrderApprovalApprovers;
use Thelia\Domain\OrderApproval\Service\OrderApprovalCommenter;
use Thelia\Domain\OrderApproval\Service\OrderApprovalDecider;
use Thelia\Domain\OrderApproval\Service\OrderApprovalLinks;
use Thelia\Domain\OrderApproval\Service\OrderApprovalReader;
use Thelia\Domain\OrderApproval\Service\OrderApprovalResumer;
use Thelia\Domain\Quote\Cart\QuoteCartSwitcher;
use Thelia\Model\Customer;
use Thelia\Model\OrderApprovalRequest;

/**
 * An order that waits for an approver of the company: the page that explains the wait, the
 * screens of the approver in the account, and the link of the e-mail that takes the buyer back
 * to the payment once the order is accepted.
 *
 * What a screen shows and what its route accepts come from the same answer, the one of the core
 * (OrderApprovalAccess, OrderApprovalReader): no template and no route compares a role. A request
 * the customer may not see answers 404 as one that does not exist, whatever company it belongs to.
 * Every change is a POST with a token. The payment itself is the step of the tunnel: the link only
 * rebuilds the cart and sends the buyer there.
 */
class OrderApprovalController extends FlexyController
{
    public const ACTION_TOKEN_ID = 'order_approval_action';

    public const REQUESTS_PER_PAGE = 10;

    /** The statuses the list is narrowed to, besides all of them. */
    private const LIST_STATUSES = ['pending', 'accepted', 'rejected', 'expired', 'cancelled'];

    /**
     * The sentence of the theme for each refusal of the core, by error code: what the core wrote is never shown.
     */
    private const REFUSALS = [
        OrderApprovalNotFoundException::CODE => 'not_found',
        OrderApprovalDecisionRefusedException::CODE => 'decision_refused',
        OrderApprovalAlreadyDecidedException::CODE => 'already_decided',
        OrderApprovalExpiredException::CODE => 'expired',
        OrderApprovalInProgressException::CODE => 'in_progress',
        OrderApprovalReasonRequiredException::CODE => 'reason_required',
        OrderApprovalCommentRequiredException::CODE => 'comment_required',
        OrderApprovalResumeRefusedException::CODE => 'resume_refused',
    ];

    /**
     * The page the payment sends the buyer to when a rule of the company holds the order back.
     */
    #[Route('/checkout/approval/{approvalRequestId}', name: 'checkout_approval_waiting', requirements: ['approvalRequestId' => '\d+'], methods: ['GET'])]
    public function waiting(OrderApprovalReader $reader, OrderApprovalApprovers $approvers, int $approvalRequestId): Response
    {
        $customer = $this->signedInCustomer();
        $view = $this->viewOf($reader, $approvalRequestId, $customer);

        // The wait is the buyer's: an approver reads the request in the account.
        if ($view->requesterId !== (int) $customer->getId()) {
            throw new NotFoundHttpException();
        }

        // Once decided, the page that says what became of it is the account one.
        if (!$view->isDecidable()) {
            return $this->generateRedirect($this->generateUrl('account.approval.show', ['approvalRequestId' => $approvalRequestId]));
        }

        $request = $reader->find($approvalRequestId) ?? throw new NotFoundHttpException();

        return $this->render('checkout-approval', [
            'approval' => $view,
            'approvers' => array_map(
                static fn (Customer $approver): string => trim($approver->getFirstname().' '.$approver->getLastname()),
                $approvers->of($request),
            ),
            'notice' => $this->noticeOf($this->getRequest()),
        ]);
    }

    /**
     * The link of the e-mail sent when a request is accepted. Signed in first, then back to the
     * very same link: the signature names the request, the core checks it belongs to the buyer.
     */
    #[Route('/checkout/approval/resume', name: 'checkout.approval.resume', methods: ['GET'])]
    public function resume(Request $request, OrderApprovalResumer $resumer, OrderApprovalLinks $links, QuoteCartSwitcher $switcher, Session $session): Response
    {
        $customer = $this->signedInCustomer();

        try {
            $cart = $resumer->resume($request->getUri(), $customer);
        } catch (OrderApprovalLinesUnavailableException) {
            // The request exists and is the buyer's: its page says which lines can no longer be ordered.
            return $this->generateRedirect($this->generateUrl('account.approval.show', ['approvalRequestId' => $links->requestIdOfResumeUrl($request->getUri())]));
        } catch (OrderApprovalInProgressException) {
            $this->addFlash('error', $this->translator->trans('This link is being followed at this very moment. Please try again in a few seconds.'));

            return $this->generateRedirect($this->generateUrl('checkout_cart'));
        } catch (OrderApprovalException) {
            // Altered, expired, someone else's, already used: one answer for all, nothing says which.
            $this->addFlash('error', $this->translator->trans('This link is no longer valid.'));

            return $this->generateRedirect($this->generateUrl('checkout_cart'));
        }

        // A sale unit without a domain is known by the session alone: the link was maybe opened in another one.
        $saleUnit = $cart->getSaleUnit();

        if (true === $saleUnit?->getActive() && '' === (string) $saleUnit->getUrl()) {
            $session->setSaleUnitId((int) $saleUnit->getId());
        }

        // In the currency it was approved in; the buyer's own cart comes back once it is paid.
        $switcher->putInSession($cart, $session);

        return $this->generateRedirect($this->generateUrl('checkout_payment'));
    }

    #[Route('/account/approvals', name: 'account_approvals', methods: ['GET'])]
    public function list(CompanyAccount $companyAccount, OrderApprovalsEntry $approvals, OrderApprovalReader $reader): Response
    {
        $customer = $this->signedInCustomer();

        if (!$companyAccount->isMember() && !$approvals->isOffered()) {
            throw new NotFoundHttpException();
        }

        $request = $this->getRequest();
        // An approver opens what waits for them; a buyer looks for what became of their orders.
        $statusCode = $request->query->all()['status'] ?? ($companyAccount->can(CompanyPermission::ORDER_APPROVE) ? 'pending' : null);
        $statusCode = \is_string($statusCode) && \in_array($statusCode, self::LIST_STATUSES, true) ? $statusCode : null;
        $perPage = self::REQUESTS_PER_PAGE;
        $page = $reader->listFor(
            $customer,
            new OrderApprovalListFilter(
                status: null === $statusCode ? null : OrderApprovalStatus::from($statusCode),
                page: CollectionPaginator::boundedPage(CollectionPaginator::requestedPage($request), $perPage),
                perPage: $perPage,
            ),
        );

        return $this->render('account-approvals', [
            'requests' => $page->items,
            'pagination' => ['totalItems' => $page->total, 'itemsPerPage' => $page->perPage, 'currentPage' => $page->page],
            'status' => $statusCode,
            'statuses' => self::LIST_STATUSES,
        ]);
    }

    /**
     * One request: the decision screen of an approver, the state of the request for the buyer who asked.
     */
    #[Route('/account/approvals/{approvalRequestId}', name: 'account.approval.show', requirements: ['approvalRequestId' => '\d+'], methods: ['GET'])]
    public function show(OrderApprovalReader $reader, OrderApprovalAccess $access, OrderApprovalLinks $links, int $approvalRequestId): Response
    {
        return $this->renderShow($reader, $access, $links, $approvalRequestId);
    }

    #[Route('/account/approvals/{approvalRequestId}/accept', name: 'account_approval_accept', requirements: ['approvalRequestId' => '\d+'], methods: ['POST'])]
    public function accept(
        OrderApprovalReader $reader,
        OrderApprovalAccess $access,
        OrderApprovalDecider $decider,
        OrderApprovalLinks $links,
        CsrfTokenManagerInterface $csrfTokenManager,
        Request $request,
        int $approvalRequestId,
    ): Response {
        $customer = $this->signedInCustomer();
        $this->checkToken($csrfTokenManager, $request);
        $this->assertMayDecide($reader, $access, $customer, $approvalRequestId);

        try {
            $decider->accept($approvalRequestId, OrderApprovalActor::customer($customer), $this->optionalTextOf($request, 'comment'));
        } catch (OrderApprovalLinesUnavailableException $unavailable) {
            // The screen comes back with the lines at fault named: accepting is refused until the request is closed.
            return $this->renderShow($reader, $access, $links, $approvalRequestId, ['unavailableLines' => $unavailable->lines], Response::HTTP_CONFLICT);
        } catch (OrderApprovalException $refusal) {
            return $this->backToTheRequest($approvalRequestId, $refusal);
        }

        return $this->generateRedirect($this->generateUrl('account.approval.show', ['approvalRequestId' => $approvalRequestId, 'success' => 'accepted']));
    }

    #[Route('/account/approvals/{approvalRequestId}/reject', name: 'account_approval_reject', requirements: ['approvalRequestId' => '\d+'], methods: ['POST'])]
    public function reject(
        OrderApprovalReader $reader,
        OrderApprovalAccess $access,
        OrderApprovalDecider $decider,
        OrderApprovalLinks $links,
        CsrfTokenManagerInterface $csrfTokenManager,
        Request $request,
        int $approvalRequestId,
    ): Response {
        $customer = $this->signedInCustomer();
        $this->checkToken($csrfTokenManager, $request);
        $this->assertMayDecide($reader, $access, $customer, $approvalRequestId);

        try {
            $decider->reject($approvalRequestId, OrderApprovalActor::customer($customer), $this->textOf($request, 'reason'));
        } catch (OrderApprovalReasonRequiredException) {
            // What was typed stays on the screen, with what is missing.
            return $this->renderShow($reader, $access, $links, $approvalRequestId, ['error' => 'reason_required', 'typedReason' => $this->textOf($request, 'reason')], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (OrderApprovalException $refusal) {
            return $this->backToTheRequest($approvalRequestId, $refusal);
        }

        return $this->generateRedirect($this->generateUrl('account.approval.show', ['approvalRequestId' => $approvalRequestId, 'success' => 'rejected']));
    }

    /**
     * The note the buyer leaves the approvers while the request waits.
     */
    #[Route('/account/approvals/{approvalRequestId}/comment', name: 'account_approval_comment', requirements: ['approvalRequestId' => '\d+'], methods: ['POST'])]
    public function comment(
        OrderApprovalCommenter $commenter,
        CsrfTokenManagerInterface $csrfTokenManager,
        Request $request,
        int $approvalRequestId,
    ): Response {
        $customer = $this->signedInCustomer();
        $this->checkToken($csrfTokenManager, $request);

        try {
            $commenter->comment($approvalRequestId, $customer, $this->textOf($request, 'comment'));
        } catch (OrderApprovalNotFoundException) {
            throw new NotFoundHttpException();
        } catch (OrderApprovalException $refusal) {
            return $this->generateRedirect($this->generateUrl('checkout_approval_waiting', ['approvalRequestId' => $approvalRequestId, 'error' => self::REFUSALS[$refusal->errorCode()] ?? 'error']));
        }

        return $this->generateRedirect($this->generateUrl('checkout_approval_waiting', ['approvalRequestId' => $approvalRequestId, 'success' => 'commented']));
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function renderShow(OrderApprovalReader $reader, OrderApprovalAccess $access, OrderApprovalLinks $links, int $approvalRequestId, array $extra = [], int $status = Response::HTTP_OK): Response
    {
        $customer = $this->signedInCustomer();
        $view = $this->viewOf($reader, $approvalRequestId, $customer);
        $request = $reader->find($approvalRequestId) ?? throw new NotFoundHttpException();
        $isRequester = $view->requesterId === (int) $customer->getId();
        // The buyer who asked, once accepted: the same link the e-mail carries, for who lost it.
        $isToBePaid = $isRequester && OrderApprovalStatus::Accepted === $view->status && null === $view->orderId;
        // A product deleted since cannot be put back in a cart: the link would only lead here again.
        $goneLines = $isToBePaid ? array_values(array_filter($view->lines, static fn (OrderApprovalLineView $line): bool => null === $line->productId || null === $line->productSaleElementsId)) : [];

        return $this->render('account-approval', [
            'approval' => $view,
            'mayDecide' => $view->isDecidable() && $access->mayDecide($customer, $request),
            'isRequester' => $isRequester,
            'resumeUrl' => $isToBePaid && [] === $goneLines ? $links->resumeUrl($request) : null,
            'goneLines' => $goneLines,
            'notice' => $this->noticeOf($this->getRequest()),
        ] + $extra, $status);
    }

    private function viewOf(OrderApprovalReader $reader, int $approvalRequestId, Customer $customer): OrderApprovalView
    {
        try {
            return $reader->viewFor($approvalRequestId, $customer);
        } catch (OrderApprovalNotFoundException) {
            throw new NotFoundHttpException();
        }
    }

    /**
     * The route refuses what the screen does not offer: not just a hidden button.
     */
    private function assertMayDecide(OrderApprovalReader $reader, OrderApprovalAccess $access, Customer $customer, int $approvalRequestId): void
    {
        $request = $reader->find($approvalRequestId);

        if (!$request instanceof OrderApprovalRequest) {
            throw new NotFoundHttpException();
        }

        try {
            $access->assertMayDecide($customer, $request);
        } catch (OrderApprovalNotFoundException) {
            throw new NotFoundHttpException();
        } catch (OrderApprovalDecisionRefusedException) {
            throw new AccessDeniedHttpException();
        }
    }

    private function backToTheRequest(int $approvalRequestId, OrderApprovalException $refusal): Response
    {
        if ($refusal instanceof OrderApprovalNotFoundException) {
            throw new NotFoundHttpException();
        }

        if ($refusal instanceof OrderApprovalDecisionRefusedException) {
            throw new AccessDeniedHttpException();
        }

        return $this->generateRedirect($this->generateUrl('account.approval.show', ['approvalRequestId' => $approvalRequestId, 'error' => self::REFUSALS[$refusal->errorCode()] ?? 'error']));
    }

    /**
     * @return array{type: string, code: string}|null
     */
    private function noticeOf(Request $request): ?array
    {
        $query = $request->query->all();

        foreach (['success', 'error'] as $type) {
            if (isset($query[$type]) && \is_string($query[$type]) && 1 === preg_match('/^[a-z_]{1,40}$/', $query[$type])) {
                return ['type' => $type, 'code' => $query[$type]];
            }
        }

        return null;
    }

    /**
     * The customer, signed in: a visitor is sent to sign in and comes back to the very address asked for,
     * which for the link of an e-mail is the signed one.
     */
    private function signedInCustomer(): Customer
    {
        $this->checkAuth();

        $customer = $this->getSecurityContext()->getCustomerUser();

        if (!$customer instanceof Customer || $customer->isGuest()) {
            throw new AccessDeniedHttpException();
        }

        return $customer;
    }

    private function checkToken(CsrfTokenManagerInterface $csrfTokenManager, Request $request): void
    {
        if (!$csrfTokenManager->isTokenValid(new CsrfToken(self::ACTION_TOKEN_ID, (string) $request->request->get('_token')))) {
            throw new AccessDeniedHttpException();
        }
    }

    private function textOf(Request $request, string $field): string
    {
        $value = $request->request->all()[$field] ?? '';

        return \is_string($value) ? trim($value) : '';
    }

    private function optionalTextOf(Request $request, string $field): ?string
    {
        $value = $this->textOf($request, $field);

        return '' === $value ? null : $value;
    }
}
