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

use FlexyBundle\Enum\PaymentResumeRefusal;
use FlexyBundle\Service\GuestCheckoutGate;
use FlexyBundle\Service\UnpaidOrderResumption;
use Propel\Runtime\Exception\PropelException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Thelia\Domain\Cart\CartFacade;
use Thelia\Domain\Cart\Service\CartContext;
use Thelia\Domain\Customer\Service\AuthenticationReturnUrl;
use Thelia\Domain\Order\Service\GuestOrderAccessLimiter;
use Thelia\Domain\Order\Service\GuestOrderAccessService;
use Thelia\Domain\Order\UnpaidFollowup\UnpaidOrderPaymentLinkGenerator;
use Thelia\Model\Cart;
use Thelia\Model\Customer;
use Thelia\Model\OrderQuery;

/**
 * The link of an unpaid order reminder: it puts the cart the order was placed from back in the session and opens the
 * payment step, where paying again goes to that order.
 *
 * The signed link names the order and identifies nobody. An order placed from an account asks for that account, and an
 * order placed without one asks for the e-mail address it was placed with. The GET writes nothing but the cart of the
 * session, and only when no other cart would be lost: mailboxes open the links they receive.
 */
class ResumePaymentController extends FlexyController
{
    public const TOKEN_ID = 'resume_payment';

    #[Route('/checkout/resume-payment/{orderId}', name: UnpaidOrderPaymentLinkGenerator::ROUTE, requirements: ['orderId' => '\d+'], methods: ['GET', 'POST'])]
    public function resume(
        int $orderId,
        Request $request,
        UriSigner $uriSigner,
        UnpaidOrderResumption $resumption,
        CartFacade $cartFacade,
        CartContext $cartContext,
        GuestCheckoutGate $guestCheckoutGate,
        GuestOrderAccessService $guestOrderAccess,
        GuestOrderAccessLimiter $guestOrderAccessLimiter,
        CsrfTokenManagerInterface $csrfTokenManager,
    ): Response {
        $order = $uriSigner->checkRequest($request) ? OrderQuery::create()->findPk($orderId) : null;
        $customer = $order?->getCustomer();

        if (null === $order || null === $customer) {
            return $this->refuse(PaymentResumeRefusal::InvalidLink);
        }

        $isSignedIn = $this->securityContext->hasAuthenticatedCustomerUser();

        if (!$isSignedIn && !$customer->isGuest()) {
            return $this->generateRedirect($this->generateUrl('customer_login', [AuthenticationReturnUrl::PARAMETER => $request->getRequestUri()]));
        }

        // A signed-in account is never swapped for the guest of the order either: that is somebody else's order to it.
        if ($isSignedIn && (int) $this->securityContext->getCustomerUser()?->getId() !== (int) $customer->getId()) {
            return $this->refuse(PaymentResumeRefusal::InvalidLink);
        }

        $isConfirmed = $request->isMethod(Request::METHOD_POST);

        // A form left open longer than its session: shown again, on the same link.
        if ($isConfirmed && !$csrfTokenManager->isTokenValid(new CsrfToken(self::TOKEN_ID, $request->request->getString('_token')))) {
            return $this->generateRedirect($request->getRequestUri(), Response::HTTP_SEE_OTHER);
        }

        $orderUrl = $this->generateUrl('account_order', ['orderId' => $orderId]);

        if ($customer->isGuest()) {
            if (!$isConfirmed) {
                return $this->askForTheEmail();
            }

            $trackingToken = $guestOrderAccess->createToken($order);

            if (!$guestOrderAccessLimiter->allows($trackingToken)) {
                return $this->askForTheEmail($this->translator->trans('Too many attempts. Please try again later.'), Response::HTTP_TOO_MANY_REQUESTS);
            }

            if (!$this->isTheEmailOf($customer, $request->request->getString('email'))) {
                return $this->askForTheEmail($this->translator->trans('This is not the email address the order was placed with.'), Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $orderUrl = $this->generateUrl('guest_order_track', ['token' => $trackingToken]);
        }

        $cart = $resumption->cartToPay($order);

        if ($cart instanceof PaymentResumeRefusal) {
            return $this->refuse($cart, $orderUrl);
        }

        if (!$isConfirmed && $this->wouldLoseAnotherCart($cart, $cartFacade, $resumption)) {
            return $this->render('checkout-resume-payment', ['form' => 'other-cart', 'order_ref' => $order->getRef()]);
        }

        if ($customer->isGuest()) {
            $this->signTheGuestIn($customer, $cart, $cartContext, $guestCheckoutGate);
        } else {
            $cartContext->addCartSession($cart);
        }

        return $this->generateRedirect($this->generateUrl('checkout_payment'), $isConfirmed ? Response::HTTP_SEE_OTHER : Response::HTTP_FOUND);
    }

    private function refuse(PaymentResumeRefusal $refusal, ?string $orderUrl = null): Response
    {
        return $this->render(
            'checkout-resume-payment',
            ['refusal' => $refusal->value, 'order_url' => $orderUrl],
            PaymentResumeRefusal::InvalidLink === $refusal ? Response::HTTP_FORBIDDEN : Response::HTTP_OK,
        );
    }

    private function askForTheEmail(?string $error = null, int $status = Response::HTTP_OK): Response
    {
        return $this->render('checkout-resume-payment', ['form' => 'guest-email', 'error' => $error], $status);
    }

    private function isTheEmailOf(Customer $customer, string $typedEmail): bool
    {
        $email = mb_strtolower(trim((string) $customer->getEmail()));

        return '' !== $email && hash_equals($email, mb_strtolower(trim($typedEmail)));
    }

    /**
     * @throws PropelException
     */
    private function wouldLoseAnotherCart(Cart $cart, CartFacade $cartFacade, UnpaidOrderResumption $resumption): bool
    {
        $currentCart = $cartFacade->getCartFromSession();

        return null !== $currentCart
            && $currentCart->getId() !== $cart->getId()
            && $currentCart->countCartItems() > 0
            && !$resumption->holdTheSameProducts($currentCart, $cart);
    }

    /**
     * With the addresses of this order only: the guest row is shared by whoever ordered with that e-mail address.
     *
     * @throws PropelException
     */
    private function signTheGuestIn(Customer $guest, Cart $cart, CartContext $cartContext, GuestCheckoutGate $guestCheckoutGate): void
    {
        $cartContext->addCartSession($cart);
        $guestCheckoutGate->signIn($guest, array_values(array_unique(array_filter([
            (int) $cart->getCartAddressRelatedByAddressDeliveryId()?->getAddressId(),
            (int) $cart->getCartAddressRelatedByAddressInvoiceId()?->getAddressId(),
        ]))));
    }
}
