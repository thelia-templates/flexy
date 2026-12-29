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

use FlexyBundle\Service\BundleLines;
use FlexyBundle\Service\CartPageCheckoutReset;
use FlexyBundle\Service\CartStockService;
use FlexyBundle\Service\CheckoutModuleStepScreen;
use FlexyBundle\Service\CheckoutStepRouteResolver;
use FlexyBundle\Service\CheckoutStockRefusal;
use FlexyBundle\Service\CheckoutTrail;
use FlexyBundle\Service\GuestCheckoutGate;
use FlexyBundle\Service\GuestDeliveryAddress;
use FlexyBundle\Service\GuestOrderTracking;
use FlexyBundle\Service\GuestOrderView;
use FlexyBundle\Service\InstantPaymentParts;
use FlexyBundle\Service\PlacedOrderMemory;
use FlexyBundle\Service\PrefetchRequest;
use FlexyBundle\Service\RestoredCartLines;
use Propel\Runtime\Exception\PropelException;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Routing\Attribute\Route;
use Thelia\Core\HttpFoundation\Request;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Core\HttpKernel\Exception\RedirectException;
use Thelia\Domain\Cart\CartFacade;
use Thelia\Domain\Cart\Exception\CartPricesChangedException;
use Thelia\Domain\Cart\Service\CartGuard;
use Thelia\Domain\Catalog\Stock\Exception\StockReservationRateLimitedException;
use Thelia\Domain\Checkout\CheckoutFacade;
use Thelia\Domain\Checkout\DTO\CheckoutDTO;
use Thelia\Domain\Checkout\DTO\CheckoutViolation;
use Thelia\Domain\Checkout\Enum\CheckoutViolationCode;
use Thelia\Domain\Checkout\Exception\CartQuantitiesAdjustedException;
use Thelia\Domain\Checkout\Exception\CheckoutException;
use Thelia\Domain\Checkout\Exception\EmptyCartException;
use Thelia\Domain\Checkout\Exception\GuestCheckoutNotAllowedException;
use Thelia\Domain\Checkout\Exception\IncompleteInvoiceAddressException;
use Thelia\Domain\Checkout\Exception\InvalidDeliveryException;
use Thelia\Domain\Checkout\Exception\InvalidPaymentException;
use Thelia\Domain\Checkout\Exception\MissingAddressException;
use Thelia\Domain\Checkout\Exception\MissingConsentException;
use Thelia\Domain\Checkout\Exception\OrderApprovalRequestedException;
use Thelia\Domain\Checkout\Exception\QuoteDeliveryImposedException;
use Thelia\Domain\Checkout\Exception\QuoteRequiredException;
use Thelia\Domain\Checkout\Service\CheckoutProgressionService;
use Thelia\Domain\Checkout\Service\UnpaidOrderCoupons;
use Thelia\Domain\Credit\Checkout\Exception\CreditOrderRefusedException;
use Thelia\Domain\Customer\Service\AuthenticationReturnUrl;
use Thelia\Domain\Localization\Service\LangService;
use Thelia\Domain\Order\Exception\BundleLineNotOrderableException;
use Thelia\Domain\Order\Exception\OrderPlacementConflictException;
use Thelia\Domain\Order\Exception\StockShortageException;
use Thelia\Domain\Payment\Exception\StoredMethodPaymentRateLimitedException;
use Thelia\Domain\Quote\Cart\QuoteCartGuard;
use Thelia\Domain\Quote\Cart\QuoteCartInspector;
use Thelia\Domain\Quote\Exception\QuoteException;
use Thelia\Log\Tlog;
use Thelia\Model\Cart;
use Thelia\Model\CheckoutStep;
use Thelia\Model\Order;
use Thelia\Model\OrderQuery;

/**
 * The checkout, as the shop configured it.
 *
 * No action of a step decides on its own whether the buyer may be there: it asks the
 * progression, which reads the `checkout_step` table and the cart in hand. A step the
 * merchant turned off, one left out for a cart with nothing to ship, and one that never
 * existed all answer the same thing — there is no such screen in this tunnel — and all
 * three send the buyer to the first step they still have something to do at. None of it
 * is a refusal: the refusals stay at the placement, where the core checks the whole
 * order however short the tunnel it was filled in through.
 */
#[Route('/checkout', name: 'checkout_')]
class CheckoutController extends FlexyController
{
    #[Route('', name: 'no_route')]
    public function noRouteAction(): Response
    {
        return $this->generateRedirect('/checkout/cart');
    }

    /**
     * @throws PropelException
     */
    #[Route('/cart', name: 'cart')]
    public function cartAction(
        CheckoutFacade $checkoutFacade,
        CheckoutStockRefusal $stockRefusal,
        CartGuard $cartGuard,
        CartFacade $cartFacade,
        GuestCheckoutGate $guestCheckoutGate,
        CheckoutProgressionService $progression,
        CheckoutStepRouteResolver $routes,
        CheckoutTrail $trail,
        QuoteCartInspector $quoteCartInspector,
        CartPageCheckoutReset $cartPageReset,
        GuestDeliveryAddress $guestDeliveryAddress,
    ): Response {
        $cart = $cartFacade->getOrCreateFromSession();

        // A line read again against rules that changed since it was put there is brought to
        // them before the page shows it, and the shopper is told. Not for a page fetched ahead
        // of a click: the message would be spent on a page nobody sees.
        if (!PrefetchRequest::is($this->getRequest())) {
            (new RestoredCartLines($cartGuard))->adjust($cart);
        }

        // The trail has to name the step the "next" button actually leads to. A visitor
        // the session does not know yet is taken to the identification page whenever
        // this cart may be ordered without an account.
        $identifiesNext = !$guestCheckoutGate->mayEnterCheckout() && $guestCheckoutGate->isOfferedForCurrentCart();

        if ($routes->isOnePage()) {
            return $this->renderTheWholeTunnel($cart, $cartGuard, $checkoutFacade, $stockRefusal, $routes, $guestDeliveryAddress);
        }

        // A page fetched ahead of a click (hovering "Previous step" on the payment step) is not a visit to the
        // cart: it must not give the cart its delivery and its payment back under the buyer's feet.
        //
        // Not for the cart of a quote: its lines cannot change, so there is nothing for the buyer to settle again, and the
        // reset would take back the carrier and the addresses the quote carries.
        if (!PrefetchRequest::is($this->getRequest()) && !$quoteCartInspector->isQuoteCart($cart)) {
            // Takes the carrier and the payment back, not the delivery address the buyer picked.
            $cartPageReset->reset();

            // The reset gave the cart its delivery and its payment back: what the progression
            // answered a moment ago was about the cart as it was before that.
            $progression->forget();
        }

        $emptyCart = false;

        try {
            $cartGuard->checkCartNotEmpty($cart);
        } catch (EmptyCartException) {
            $emptyCart = true;
        }

        return $this->render('checkout-cart', [
            'emptyCart' => $emptyCart,
            'current' => CheckoutStep::CODE_CART,
            'steps' => $trail->of($cart, $identifiesNext),
            'next_step_url' => $routes->pathAfter($cart, CheckoutStep::CODE_CART),
        ]);
    }

    /**
     * @throws PropelException
     */
    #[Route('/delivery', name: 'delivery')]
    public function deliveryModesAction(
        CartFacade $cartFacade,
        CheckoutFacade $checkoutFacade,
        CheckoutStockRefusal $stockRefusal,
        GuestCheckoutGate $guestCheckoutGate,
        CheckoutProgressionService $progression,
        CheckoutStepRouteResolver $routes,
        CheckoutTrail $trail,
        QuoteCartGuard $quoteCartGuard,
    ): Response {
        $this->checkCheckoutAccess($guestCheckoutGate);

        $cart = $cartFacade->getOrCreateFromSession();

        if (null !== $refusal = $this->sendBackIfTheShopSellsOnQuotesOnly($cart, $quoteCartGuard)) {
            return $refusal;
        }

        // On a one-page checkout the delivery is a section of the cart page, so this
        // route has no screen of its own left to serve.
        if ($routes->isOnePage()) {
            return $this->redirectToTheFirstIncompleteStep($cart, $progression, $routes);
        }

        if (!$progression->isReachable($cart, CheckoutStep::CODE_DELIVERY)) {
            return $this->redirectToTheFirstIncompleteStep($cart, $progression, $routes);
        }

        // After the reachability: a step the buyer is sent away from holds nothing.
        $this->holdTheStockOfTheCart($cart, $checkoutFacade, $stockRefusal, $routes);

        return $this->render('checkout-delivery', [
            'current' => CheckoutStep::CODE_DELIVERY,
            'steps' => $trail->of($cart),
            'next_step_url' => $routes->pathAfter($cart, CheckoutStep::CODE_DELIVERY),
            'previous_step_url' => $routes->pathBefore($cart, CheckoutStep::CODE_DELIVERY),
        ]);
    }

    /**
     * @throws PropelException
     */
    #[Route('/payment', name: 'payment')]
    public function paymentAction(
        CartFacade $cartFacade,
        CheckoutFacade $checkoutFacade,
        CheckoutStockRefusal $stockRefusal,
        GuestCheckoutGate $guestCheckoutGate,
        CheckoutProgressionService $progression,
        CheckoutStepRouteResolver $routes,
        CheckoutTrail $trail,
        QuoteCartGuard $quoteCartGuard,
        GuestDeliveryAddress $guestDeliveryAddress,
        ?UnpaidOrderCoupons $unpaidOrderCoupons = null,
    ): Response {
        $this->checkCheckoutAccess($guestCheckoutGate);

        $cart = $cartFacade->getOrCreateFromSession();

        if (null !== $refusal = $this->sendBackIfTheShopSellsOnQuotesOnly($cart, $quoteCartGuard)) {
            return $refusal;
        }

        // An order placed and left unpaid took its codes out of the session: this step shows the total it charges.
        // (Null on a core that does not give them back.)
        $unpaidOrderCoupons?->giveBackTo($cart);

        if ($routes->isOnePage()) {
            return $this->redirectToTheFirstIncompleteStep($cart, $progression, $routes);
        }

        // A guest's own address first: the core would put the default one of the guest row.
        $guestDeliveryAddress->beforeAVirtualDelivery($cart);
        $checkoutFacade->settleVirtualDeliveryIfNeeded($cart);

        // A payment on account the core no longer lets this buyer use (their account was blocked, the order
        // outgrew their limit) is dropped from the cart: left on it, the step that judges the credit would
        // turn the buyer back before this screen, which is where the other ways to pay are. The reason is
        // told here, once, by the list of payment methods.
        if (CheckoutTrail::CREDIT_ON_ACCOUNT_STEP === BundleLines::firstViolationOf($progression, $cart)?->stepCode) {
            $this->releaseThePaymentModule($cart);
            $progression->forget();
        }

        // Deliberately not guarded on the legal identifiers here: the billing address form
        // lives on this very page, so refusing to render it would leave the buyer with no
        // way to supply what is missing. Asking whether the step is reachable is exactly
        // that distinction — it runs the checks of the steps before this one, never its
        // own. The rule is enforced on leaving the step instead, by
        // CheckoutValidationService, and surfaced early by the NextButton.
        if (!$progression->isReachable($cart, CheckoutStep::CODE_PAYMENT)) {
            return $this->redirectToTheFirstIncompleteStep($cart, $progression, $routes);
        }

        $this->holdTheStockOfTheCart($cart, $checkoutFacade, $stockRefusal, $routes);

        return $this->render('checkout-payment', [
            'current' => CheckoutStep::CODE_PAYMENT,
            'steps' => $trail->of($cart),
            'next_step_url' => $routes->pathAfter($cart, CheckoutStep::CODE_PAYMENT),
            'previous_step_url' => $routes->pathBefore($cart, CheckoutStep::CODE_PAYMENT),
        ]);
    }

    /**
     * A shop that only sells through quotes places no ordinary cart: the buyer who reaches a step past the cart with one
     * (the address typed, a bookmark) is sent back to the cart with the sentence of the core, instead of walking the
     * steps until the order is refused. The cart of a quote goes on, and so does a cart with nothing in it, which the
     * steps already send back to the cart with the sentence that fits it.
     */
    private function sendBackIfTheShopSellsOnQuotesOnly(Cart $cart, QuoteCartGuard $quoteCartGuard): ?Response
    {
        if (0 === $cart->countCartItems()) {
            return null;
        }

        try {
            $quoteCartGuard->refuseAnOrdinaryCartWhenQuotesAreRequired($cart);
        } catch (QuoteRequiredException $refusal) {
            $this->addFlash('error', $this->translator->trans($refusal->getMessage()));

            return $this->generateRedirect($this->generateUrl('checkout_cart'));
        }

        return null;
    }

    /**
     * Back to the step that still has something to do, saying why when it is the cart that refuses.
     *
     * A redirect carries no wording of its own: the buyer who clicks "Order" and lands on the cart again, with a
     * pack the catalogue changed under, would be left with a button that does nothing. The refusal of the cart
     * step is flashed here, the one place the delivery, payment and module step screens send the buyer back
     * from. An empty cart says so on the cart page itself, and the refusals of the later steps are the screens
     * that settle them.
     *
     * @throws PropelException
     */
    private function redirectToTheFirstIncompleteStep(Cart $cart, CheckoutProgressionService $progression, CheckoutStepRouteResolver $routes): Response
    {
        $violation = BundleLines::firstViolationOf($progression, $cart);

        if (null !== $violation && CheckoutStep::CODE_CART === $violation->stepCode && !$this->isEmptyCartViolation($violation)) {
            // The code is compared as written: a core that predates the bundles has no case of that name to read it from.
            $this->addFlash('error', 'bundle-line-not-orderable' === $violation->code
                ? BundleLines::notOrderableMessage($this->translator, (string) ($violation->details['productReference'] ?? ''))
                : $violation->message);
        }

        // The company of a buyer refuses the order (suspended, role, limit): a step with no screen
        // of its own, whose reason would be lost on the way back to the last screen before it.
        if (null !== $violation && CheckoutTrail::COMPANY_SPENDING_STEP === $violation->stepCode) {
            $this->addFlash('error', $violation->message);
        }

        return $this->generateRedirect($routes->pathOfTheFirstIncompleteStep($cart));
    }

    /**
     * Lets the buyer choose again: the payment module the cart names is dropped, so that the step that judges
     * the credit (it only judges a cart paid on account) no longer turns the buyer back before the payment
     * screen, which is where the other ways to pay are.
     *
     * @throws PropelException
     */
    private function releaseThePaymentModule(Cart $cart): void
    {
        // The core's entry casts a missing module to 0: the model is where null is written.
        $cart->setPaymentModuleId(null)->setCustomerPaymentMethodId(null)->save();
    }

    private function isEmptyCartViolation(CheckoutViolation $violation): bool
    {
        return CheckoutViolationCode::CartEmpty->value === $violation->code;
    }

    /**
     * The screen of a step a module declared (`CheckoutStepProviderInterface`), drawn by the component the step names.
     *
     * One route for all of them, told apart by the code. A code that is no active step of this cart, or whose step
     * names no component, has no screen here, and a step the cart has not got to yet is not shown: the buyer goes back
     * to the step that still has something to do, as on the core steps.
     *
     * @throws PropelException
     */
    #[Route('/step/{code}', name: 'step', requirements: ['code' => CheckoutModuleStepScreen::CODE_PATTERN])]
    public function moduleStepAction(
        string $code,
        CartFacade $cartFacade,
        CheckoutFacade $checkoutFacade,
        CheckoutStockRefusal $stockRefusal,
        GuestCheckoutGate $guestCheckoutGate,
        CheckoutProgressionService $progression,
        CheckoutStepRouteResolver $routes,
        CheckoutTrail $trail,
        QuoteCartGuard $quoteCartGuard,
    ): Response {
        $this->checkCheckoutAccess($guestCheckoutGate);

        $cart = $cartFacade->getOrCreateFromSession();

        if (null !== $refusal = $this->sendBackIfTheShopSellsOnQuotesOnly($cart, $quoteCartGuard)) {
            return $refusal;
        }

        $component = null;

        foreach ($progression->activeSteps($cart) as $step) {
            if ($step->code === $code) {
                $component = $step->componentName;

                break;
            }
        }

        if ($routes->isOnePage() || null === $component || '' === $component || !$progression->isReachable($cart, $code)) {
            return $this->redirectToTheFirstIncompleteStep($cart, $progression, $routes);
        }

        $this->holdTheStockOfTheCart($cart, $checkoutFacade, $stockRefusal, $routes);

        return $this->render('checkout-step', [
            'current' => $code,
            'steps' => $trail->of($cart),
            'step_component' => $component,
            'next_step_url' => $routes->pathAfter($cart, $code),
            'previous_step_url' => $routes->pathBefore($cart, $code),
        ]);
    }

    /**
     * @throws PropelException
     */
    #[Route('/gateway', name: 'gateway')]
    public function gatewayAction(
        GuestCheckoutGate $guestCheckoutGate,
        CheckoutTrail $trail,
    ): Response {
        $this->checkCheckoutAccess($guestCheckoutGate);

        return $this->render('checkout-gateway', [
            // Handing the money over is part of the payment step, not a stop of its own:
            // the bar stays where the buyer left it.
            'current' => CheckoutStep::CODE_PAYMENT,
            // Read the same way the confirmation and the failure pages read it: by the
            // time a gateway shows this page the order exists and the cart has been
            // emptied, and an empty cart is not a cart with nothing to ship — a bar
            // redrawn from it would put back the delivery step a virtual order never
            // made.
            'steps' => $trail->ofTheOrderJustPlaced(),
        ]);
    }

    /**
     * @throws PropelException
     */
    #[Route('/pay', name: 'pay')]
    public function payAction(
        CartFacade $cartFacade,
        CheckoutFacade $checkoutFacade,
        CartStockService $cartStockService,
        CheckoutStockRefusal $stockRefusal,
        GuestCheckoutGate $guestCheckoutGate,
        CheckoutStepRouteResolver $routes,
        InstantPaymentParts $paymentParts,
        QuoteCartInspector $quoteCartInspector,
        GuestDeliveryAddress $guestDeliveryAddress,
    ): Response {
        $cart = $cartFacade->getCartFromSession();

        try {
            $this->checkCheckoutAccess($guestCheckoutGate);

            if (null === $cart) {
                throw new EmptyCartException();
            }

            // The order button clicked twice: the browser shows the answer to this second request only. The
            // first one took the stock and used up the consents, so nothing below would hold any more, and
            // pay() gives the first answer again.
            if (!$checkoutFacade->isPlacementRepeated($cart)) {
                // A cart the instant payment means (gift card, wallet) pay whole names no
                // provider, and the placement needs a payment module: the one the core makes
                // the module of such an order is written, as the payment step does on its own. The options
                // picked for the provider it takes the place of do not go to the pay() of that means.
                $paymentParts->settleAndLetGoOfTheOptionsOfTheModuleLeft($cart);

                // Replayed here and not only on the step that leads to this one: on a
                // one-page checkout the cart can lose its last shippable line after the
                // sections above were settled, and the delivery step it was asked about is
                // gone by the time the order is placed. The carrier the order is refused
                // without is nobody else's job from here on.
                $guestDeliveryAddress->beforeAVirtualDelivery($cart);
                $checkoutFacade->settleVirtualDeliveryIfNeeded($cart);

                // The total can have changed with the delivery just settled: what the instant
                // means were read to apply under the old one is read again by whoever asks next.
                $paymentParts->forget();

                try {
                    $checkoutFacade->validateForOrder($cart);
                } catch (StockReservationRateLimitedException $rateLimited) {
                    // validateForOrder() holds the stock once more. Over the budget of holds, back to the payment step, which
                    // says how long to wait: not a shortage, and never a server error.
                    $message = $stockRefusal->sentenceOfRateLimit($rateLimited);
                    $this->flashOnce($message, $stockRefusal->stemOfRateLimit());

                    throw new RedirectException($routes->pathFor(CheckoutStep::CODE_PAYMENT), Response::HTTP_FOUND, $message);
                }

                // validateForOrder() does not look at stock, and the core only re-checks it once the
                // order row exists — failing there leaves a dangling order and shows the visitor a raw
                // "REF : Not enough stock 2". Send them back to the cart, which spells out the shortage.
                if ($cartStockService->hasInsufficientStock($cart)) {
                    return $this->generateRedirect($routes->pathFor(CheckoutStep::CODE_CART));
                }
            }

            $response = $checkoutFacade->pay(
                new CheckoutDTO(
                    cart: $cart,
                    deliveryModuleId: $cart->getDeliveryModuleId(),
                    // The cart columns hold `cart_address` ids, not customer `address`
                    // ids: read them through the facade, which resolves the copy.
                    deliveryAddressId: $cartFacade->getDeliveryAddressId(),
                    invoiceAddressId: $cartFacade->getInvoiceAddressId(),
                    paymentModuleId: $cart->getPaymentModuleId(),
                )
            );

            // A gateway form page answers 200, a hosted payment page is reached through the
            // redirection the module answers with: both are where the buyer goes next. A 200
            // with nothing in it is a module saying it settled the payment on the spot, and
            // there is no page to show: sent on as it is, it was a blank screen.
            if ($response instanceof Response) {
                if ($response->isRedirection()) {
                    return $response;
                }

                if (200 === $response->getStatusCode()) {
                    if (!$this->isBlank($response)) {
                        return $response;
                    }

                    Tlog::getInstance()->warning(\sprintf('Payment module %d answered the payment with an empty page: treated as paid on the spot.', (int) $cart->getPaymentModuleId()));
                }
            }

            // A payment that needs no gateway (a cheque, a bank transfer, a gift card
            // covering everything) is confirmed on the confirmation page itself, by a
            // redirection: the core keeps the cart of an order until it is paid, and only
            // that page lets it go. Rendered here, the cart stayed full after the order,
            // and reloading the page placed the same order a second time.
            return $this->generateRedirect($this->generateUrl('checkout_confirm'));
        } catch (OrderApprovalRequestedException $requested) {
            // Not a refusal: a rule of the company sent the order to an approver. The core froze the cart and
            // emptied it, so the buyer goes to the page that explains the wait, never back to the payment.
            throw new RedirectException($this->generateUrl('checkout_approval_waiting', ['approvalRequestId' => (int) $requested->request->getId()]), Response::HTTP_FOUND);
        } catch (GuestCheckoutNotAllowedException) {
            // The shop's answer changed while the buyer was in the checkout: the setting
            // was turned off, or the cart gained a product that requires an account. Back
            // to the page that offers the ways in, which now offers the right ones — the
            // guest checkout being refused for this cart, that is the login page.
            throw new RedirectException($this->generateUrl($guestCheckoutGate->entryPointRoute()), Response::HTTP_FOUND, $this->translator->trans('This order can no longer be placed without an account. Please sign in or create one.'));
        } catch (EmptyCartException $e) {
            throw new RedirectException($routes->pathFor(CheckoutStep::CODE_CART), Response::HTTP_FOUND, $e->getMessage());
        } catch (StockShortageException $e) {
            // The pre-check above covers the stock read before the placement; this one is the stock lost during it.
            throw $stockRefusal->answer($e, $routes->pathFor(CheckoutStep::CODE_CART), $this->getRequest()->getSession());
        } catch (BundleLineNotOrderableException $e) {
            // A pack of the cart the catalogue changed under it (a component taken offline, a bound that moved): the buyer
            // puts it together again from the cart, which is where this goes. The core words it in the shop's own catalogue,
            // which this theme does not feed: the sentence is read from the theme's, with the reference of the pack.
            // (A core that predates the bundles never raises it: a catch of a class that does not exist is inert.)
            $message = BundleLines::notOrderableMessage($this->translator, $e->productReference);
            $this->addFlash('error', $message);

            throw new RedirectException($routes->pathFor(CheckoutStep::CODE_CART), Response::HTTP_FOUND, $message);
        } catch (StoredMethodPaymentRateLimitedException) {
            // Paid with a saved method too often this hour: the core refused before any
            // order was written. The buyer goes back to the payment step, where a new
            // method is still a way to pay; nothing of the limit's mechanics is shown.
            $message = $this->translator->trans('Too many payments with a saved payment method in a short time. Please try again later, or pay with a new payment method.');
            $this->addFlash('error', $message);

            throw new RedirectException($routes->pathFor(CheckoutStep::CODE_PAYMENT), Response::HTTP_FOUND, $message);
        } catch (CreditOrderRefusedException) {
            // The payment on account was refused for the credit of the buyer: the balance moved between the
            // payment step and the click, or an order placed at the same time used it up. The buyer goes back to
            // the payment step with the module dropped from the cart; the one reason is told there, by the list
            // of payment methods, and neither the core's wording nor a flash repeats it. Before the generic
            // refusal below, which it is a case of. (A core without the credit account never raises it.)
            if (null !== $cart) {
                $this->releaseThePaymentModule($cart);
            }

            throw new RedirectException($routes->pathFor(CheckoutStep::CODE_PAYMENT), Response::HTTP_FOUND);
        } catch (InvalidPaymentException $e) {
            // The payment mode chosen cannot take this order any more (a module that went unavailable, a
            // mode a module refuses for the cart, a gift card that can no longer pay its share): the buyer
            // picks again on the payment step, with the reason, and not a 500.
            $this->addFlash('error', $e->getMessage());

            throw new RedirectException($routes->pathFor(CheckoutStep::CODE_PAYMENT), Response::HTTP_FOUND, $e->getMessage());
        } catch (QuoteDeliveryImposedException $e) {
            // The cart of a quote ships the way the quote was agreed: said in the catalogue of the theme.
            $message = $this->translator->trans($e->getMessage());
            $this->addFlash('error', $message);

            throw new RedirectException($routes->pathOfTheFirstIncompleteStep($cart), Response::HTTP_FOUND, $message);
        } catch (MissingAddressException|InvalidDeliveryException|IncompleteInvoiceAddressException|MissingConsentException $e) {
            // The rule, not the greyed-out button: a request that reaches here without a
            // carrier, without the legal identifiers of a business invoice or without the
            // boxes ticked — a typed url, a consent the shop made mandatory while the page
            // was open — places no order.
            //
            // Where it lands is the progression's answer rather than one written per
            // exception: the step that still has something missing is the step the buyer
            // has to be on, and on a one-page checkout it is the only screen there is.
            //
            // The core redirect listener only reads the url and the status off
            // RedirectException, dropping its message: a flash is what actually gets the
            // wording — which names the consent, or the field — onto the page they land on.
            // A cart there is none of raises EmptyCartException, which the catch above
            // answers: by here there is one to read the progression off.
            $this->addFlash('error', $e->getMessage());

            throw new RedirectException($routes->pathOfTheFirstIncompleteStep($cart), Response::HTTP_FOUND, $e->getMessage());
        } catch (OrderPlacementConflictException) {
            // Another order took the same stock at the same moment and the database broke the tie: nothing was
            // written, and placing the order again is judged on the stock the other one left. The sentence is
            // read from the theme's catalogue, as the core words it in a catalogue this theme does not feed.
            $message = $this->translator->trans('Another order took the same products at the same moment. Please try again.');
            $this->addFlash('error', $message);

            throw new RedirectException($routes->pathOfTheFirstIncompleteStep($cart), Response::HTTP_FOUND, $message);
        } catch (CartPricesChangedException) {
            // The price of a line moved between the cart the buyer read and the payment (their
            // group changed, a price rule or an operation started or ended). The core priced the
            // lines again before refusing and wrote no order: the cart shows the new prices, and
            // the buyer decides on those. Before the generic refusal below, which it is a case of,
            // and with a wording of the theme rather than the core's.
            $this->addFlash('error', $this->translator->trans('The prices of your cart have changed. Check your cart before paying.'));

            throw new RedirectException($routes->pathFor(CheckoutStep::CODE_CART), Response::HTTP_FOUND);
        } catch (CartQuantitiesAdjustedException) {
            // The core brought lines back to how their product is sold and refused this one placement so that
            // the buyer reads the cart again. The adjustment flashes (QuantityAdjustedFlashListener) already tell
            // each line, shown by the page: the generic refusal below would add a second, vaguer message
            // ("Quantities of your cart were adjusted...") on top of them. Nothing but the cart is shown.
            throw new RedirectException($routes->pathOfTheFirstIncompleteStep($cart), Response::HTTP_FOUND);
        } catch (QuoteException $e) {
            // The quote this cart was built from can no longer be ordered as it was accepted (a product gone, a currency
            // unavailable, a cart that is not the accepted one, an order already placed): nothing was written. The buyer is
            // sent to the page of the quote, where the reason is said and the quote can be looked at again.
            $message = $this->translator->trans($e->getMessage());
            $this->addFlash('error', $message);
            $quote = null !== $cart ? $quoteCartInspector->quoteOf($cart) : null;

            throw new RedirectException(null !== $quote ? $this->generateUrl('account_quote', ['quoteId' => $quote->getId()]) : $routes->pathFor(CheckoutStep::CODE_CART), Response::HTTP_FOUND, $message);
        } catch (CheckoutException $e) {
            // A refusal the theme knows nothing about: the step of a module (a minimum
            // order amount, an age check) refusing the cart at placement. Answered as the
            // core refusals above, the wording on the page the progression points to,
            // rather than an error page. A step with no screen of its own sends the buyer
            // back to the last screen before it, or to the cart when it is skipped.
            $this->addFlash('error', $e->getMessage());

            throw new RedirectException($routes->pathOfTheFirstIncompleteStep($cart), Response::HTTP_FOUND, $e->getMessage());
        }
    }

    /**
     * @throws PropelException
     */
    #[Route('/confirm', name: 'confirm')]
    public function confirmAction(
        Session $session,
        EventDispatcherInterface $dispatcher,
        GuestCheckoutGate $guestCheckoutGate,
        GuestOrderTracking $guestOrderTracking,
        PlacedOrderMemory $placedOrderMemory,
        CheckoutTrail $trail,
        GuestOrderView $orderView,
        LangService $langService,
    ): Response {
        // The core retires a guest from the session the moment their order exists, so by
        // the time a payment module sends them back here there is no customer left to
        // check. What stands in for it is the token of the order that was just placed:
        // it was signed for this session, it opens that order and nothing else. It is
        // dropped when the session changes hands, so it never names an order the person
        // now holding this browser did not place.
        $guestOrderToken = $guestOrderTracking->tokenOfPlacedOrder();

        if (null === $guestOrderToken) {
            $this->checkCheckoutAccess($guestCheckoutGate);
        }

        // The tunnel the order was placed through, taken at the placement: this page is
        // read after the cart was emptied — sometimes several requests later, on the way
        // back from a payment gateway — and an empty cart describes another tunnel than
        // the one the buyer walked.
        $steps = $trail->ofTheOrderJustPlaced();

        // Only for a session that actually placed an order. This page is reachable by
        // typing its url, and emptying the cart of someone halfway through the checkout
        // would throw away what they had put in it. The core keeps the cart of an order
        // until that order is paid, so this is where the cart is let go, once the order
        // is remembered.
        if ($placedOrderMemory->hasOne()) {
            $session->clearSessionCart($dispatcher);
        }

        $placedOrder = $this->orderPlacedBy($session, $placedOrderMemory);

        return $this->render('checkout-confirm', [
            'current' => CheckoutStep::CODE_CONFIRMATION,
            'steps' => $steps,
            'guest_order_token' => $guestOrderToken,
            'placed_order' => $placedOrder,
            // The recap is read off the same figures as the order pages, so the amounts
            // here are the ones the buyer will find there.
            'placed_order_view' => null === $placedOrder ? null : $this->recapOf($placedOrder, $orderView, (string) $langService->getLocale()),
        ]);
    }

    /**
     * @throws PropelException
     */
    #[Route('/failed', name: 'failed')]
    public function failedAction(
        CheckoutFacade $checkoutFacade,
        Request $request,
        GuestOrderTracking $guestOrderTracking,
        CheckoutTrail $trail,
        ?PlacedOrderMemory $placedOrderMemory = null,
    ): Response {
        $order = $this->cancelFailedOrder(
            $checkoutFacade,
            $request->query->getInt('order_id'),
            $guestOrderTracking->tokenOfPlacedOrder(),
            $placedOrderMemory,
        );

        return $this->render('checkout-failed', [
            // A payment that did not go through leaves the buyer on the payment step: it
            // is what they have to do again.
            'current' => CheckoutStep::CODE_PAYMENT,
            // The order exists — it is the one just cancelled — so the cart is gone and
            // the bar is the tunnel that order was placed through.
            'steps' => $trail->ofTheOrderJustPlaced(),
            'failed_order_id' => $order?->getId(),
            'failed_order_message' => $request->query->get('message'),
        ]);
    }

    /**
     * A response the browser has nothing to render from. A streamed or file response has
     * no content to read and is not blank.
     */
    private function isBlank(Response $response): bool
    {
        $content = $response->getContent();

        return \is_string($content) && '' === trim($content);
    }

    /**
     * The whole tunnel on one page, which is what the shop asked for.
     *
     * Deliberately without resetCheckout(): on a checkout of several screens the cart
     * page is the one the buyer walks forward from, and dropping the carrier and the
     * payment there is how going back undoes a choice. Here that page *is* the delivery
     * and the payment, so a reset would erase both on every reload and leave the
     * sections below permanently locked.
     *
     * @throws PropelException
     */
    private function renderTheWholeTunnel(
        Cart $cart,
        CartGuard $cartGuard,
        CheckoutFacade $checkoutFacade,
        CheckoutStockRefusal $stockRefusal,
        CheckoutStepRouteResolver $routes,
        GuestDeliveryAddress $guestDeliveryAddress,
    ): Response {
        $guestDeliveryAddress->beforeAVirtualDelivery($cart);
        $checkoutFacade->settleVirtualDeliveryIfNeeded($cart);

        $emptyCart = false;

        try {
            $cartGuard->checkCartNotEmpty($cart);
        } catch (EmptyCartException) {
            $emptyCart = true;
        }

        if (!$emptyCart) {
            // This page is the cart page too: sending the buyer back to it would loop, so the refusal is told here
            // and the cart below spells out the line.
            $this->holdTheStockOfTheCart($cart, $checkoutFacade, $stockRefusal, $routes, false);
        }

        return $this->render('checkout-onepage', [
            'emptyCart' => $emptyCart,
            'pay_step' => $routes->lastStepToSettle($cart),
            'next_step_url' => $this->generateUrl('checkout_pay'),
        ]);
    }

    /**
     * The buyer is in the checkout: the stock of the lines is held for them, when the shop reserves its stock (the core
     * does nothing otherwise).
     *
     * Never for a page fetched ahead of a click, which is no visit. A line another cart holds is a refusal told by
     * CheckoutStockRefusal, and the buyer goes back to the cart, where the quantities are changed.
     *
     * @throws RedirectException a line is held by another cart (back to the cart), unless $redirects is off
     */
    private function holdTheStockOfTheCart(Cart $cart, CheckoutFacade $checkoutFacade, CheckoutStockRefusal $stockRefusal, CheckoutStepRouteResolver $routes, bool $redirects = true): void
    {
        if (PrefetchRequest::is($this->getRequest())) {
            return;
        }

        try {
            $checkoutFacade->holdStock($cart);
        } catch (StockReservationRateLimitedException $rateLimited) {
            // Not a shortage: the cart holds more often than a buyer does, and nothing is missing from the stock. The step
            // is shown as it is, with how long to wait: the placement holds the stock again, and says no if it still must.
            $this->flashOnce($stockRefusal->sentenceOfRateLimit($rateLimited), $stockRefusal->stemOfRateLimit());
        } catch (StockShortageException $shortage) {
            $sentence = $stockRefusal->sentenceOf($shortage);
            $this->addFlash('error', $sentence);

            if ($redirects) {
                throw new RedirectException($routes->pathFor(CheckoutStep::CODE_CART), Response::HTTP_FOUND, $sentence);
            }
        }
    }

    /**
     * Flashes the sentence unless an error flash already says it. Told apart by the message ($stem, what precedes the delay),
     * not by the whole sentence: the delay left differs by a second between two requests of the same buyer.
     */
    private function flashOnce(string $sentence, string $stem): void
    {
        $session = $this->getRequest()->getSession();

        if ($session instanceof FlashBagAwareSessionInterface) {
            foreach ($session->getFlashBag()->peek('error') as $flash) {
                if (\is_string($flash) && str_starts_with($flash, $stem)) {
                    return;
                }
            }
        }

        $this->addFlash('error', $sentence);
    }

    /**
     * Guards a checkout step: a signed-in customer, or a guest who identified themselves
     * on the way in, both pass.
     *
     * Deliberately not checkAuth(): that one answers "does this session hold an account",
     * which is the right question for the account pages and the wrong one here. A visitor
     * with neither is sent to the identification page when the shop lets this cart be
     * ordered without an account, and to the login page when it does not — which is
     * exactly where the checkout sent everyone before the guest checkout existed.
     */
    private function checkCheckoutAccess(GuestCheckoutGate $guestCheckoutGate): void
    {
        if (!$guestCheckoutGate->mayEnterCheckout()) {
            // A cart that cannot be ordered without an account is a refusal worth naming,
            // and it has one way out: signing in. The identification page needs nothing —
            // its own form sends the visitor on to the delivery step.
            if ($guestCheckoutGate->isRefusedByTheCart()) {
                throw $this->signInFirstBecauseAProductNeedsAnAccount();
            }

            $entryPoint = $guestCheckoutGate->entryPointRoute();

            // The step being guarded travels with the redirection to the login page, so that
            // signing in comes back to the checkout instead of the account pages.
            throw new RedirectException($this->generateUrl($entryPoint, 'customer_login' === $entryPoint ? [AuthenticationReturnUrl::PARAMETER => $this->getRequest()->getRequestUri()] : []));
        }

        // Asked again on every step, not only on the way in: a guest already in the
        // checkout may add such a product afterwards, and the cart is what decides. Left
        // to the last click, the buyer would fill in delivery and payment for an order
        // that was never going to be placed.
        if ($guestCheckoutGate->isCheckingOutAsAGuest() && $guestCheckoutGate->isRefusedByTheCart()) {
            throw $this->signInFirstBecauseAProductNeedsAnAccount();
        }
    }

    /**
     * The sign-in page, carrying the reason and the way back.
     *
     * Without the reason the page appears out of nowhere and reads as the shop having
     * changed its mind; without the way back, signing in lands on the account pages and
     * the buyer has to find their cart again.
     */
    private function signInFirstBecauseAProductNeedsAnAccount(): RedirectException
    {
        $this->addFlash(
            'information',
            $this->translator->trans('One of the products in your cart requires an account. Please sign in or create one to place this order.'),
        );

        return new RedirectException($this->generateUrl(
            'customer_login',
            [AuthenticationReturnUrl::PARAMETER => $this->getRequest()->getRequestUri()],
        ));
    }

    /**
     * The order this session has just placed, for the confirmation page to show it: its
     * reference, its amount, its payment mode, and what the payment module has to say about
     * it (a cheque to send, a bank account to transfer to).
     *
     * Read from the session, never from the address of the page. A signed-in customer
     * only ever gets an order of their own: a browser that changed hands without signing
     * out — someone signing in over a guest who placed an order — gets nothing rather
     * than somebody else's order.
     *
     * @throws PropelException
     */
    /**
     * The order in the shape the order components read, with what the confirmation adds to
     * it: the names of its carrier and payment module in
     * the language of the page (the module may be gone since: the order then keeps the name).
     *
     * @return array<string, mixed>
     */
    private function recapOf(Order $order, GuestOrderView $orderView, string $locale): array
    {
        $titleOf = static function (?object $module, ?string $keptTitle) use ($locale): ?string {
            if (null === $module) {
                return $keptTitle;
            }

            return $module->setLocale($locale)->getTitle() ?: $keptTitle;
        };

        return [
            ...$orderView->build($order),
            'paymentModuleTitle' => $titleOf($order->getModuleRelatedByPaymentModuleId(), $order->getPaymentModuleTitle()),
            'deliveryModuleTitle' => $titleOf($order->getModuleRelatedByDeliveryModuleId(), $order->getDeliveryModuleTitle()),
        ];
    }

    private function orderPlacedBy(Session $session, PlacedOrderMemory $placedOrderMemory): ?Order
    {
        $orderId = $placedOrderMemory->placedOrderId();

        if (null === $orderId) {
            return null;
        }

        $order = OrderQuery::create()->findPk($orderId);

        if (null === $order) {
            return null;
        }

        $customer = $session->getCustomerUser();

        if (null !== $customer && (int) $order->getCustomerId() !== (int) $customer->getId()) {
            return null;
        }

        return $order;
    }

    /**
     * Takes back the order whose payment did not go through, and answers with it.
     *
     * A buyer coming back from a payment gateway may come back without the session they
     * left with: a gateway issuing the return itself, a browser dropping the cookie on a
     * cross-site redirect. Telling them the payment failed must not depend on that, so
     * this page is never guarded by a login.
     *
     * What does depend on it is the order, and the core cancellation is the one place
     * that decides: it accepts the customer the order names, or the tracking token this
     * session was handed when the order was placed — a guest no longer has the former by
     * the time they get here. Resolving the order here as well would spend the tracking
     * link's rate-limit budget twice on one page load, so the order this page reports is
     * the one the cancellation resolved and gave back.
     *
     * The refusals are all business ones, and they all leave the page as it is: an order
     * id that names nothing, one that belongs to somebody else, and one that is no longer
     * waiting for its payment — a gateway returning twice, a page refreshed, or a late
     * confirmation crossing a failure return. None of them is a server error, and none of
     * them may take the failure page down with it.
     *
     * Only the order this session has just placed is cancelled. The page is a plain GET
     * anybody can be sent to with any number in it, and the customer an order names may
     * have others waiting for their money — a cheque in the post, a bank transfer — which
     * a link must not cancel. A return that lost its session cancels nothing: the order
     * stays waiting for its payment, as the gateway left it.
     *
     * The session proves it placed the order in either of two ways: the order it
     * remembers placing, or the tracking token a guest was handed at the placement. The
     * token names one order only, and the core cancellation refuses any other, so it
     * cannot reach an order of somebody else nor another one of the same buyer.
     */
    private function cancelFailedOrder(
        CheckoutFacade $checkoutFacade,
        int $orderId,
        ?string $guestOrderToken,
        ?PlacedOrderMemory $placedOrderMemory,
    ): ?Order {
        if ($orderId <= 0) {
            return null;
        }

        if (null === $guestOrderToken && $orderId !== $placedOrderMemory?->placedOrderId()) {
            return null;
        }

        try {
            return $checkoutFacade->cancelOrder($orderId, $guestOrderToken);
        } catch (\InvalidArgumentException|PropelException $e) {
            $this->logger->info(\sprintf('Failed payment return: the order was not cancelled (%s).', $e->getMessage()));

            return null;
        }
    }
}
