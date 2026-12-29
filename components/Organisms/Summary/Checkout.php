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

namespace FlexyBundle\Components\Organisms\Summary;

use FlexyBundle\DTO\DisplayedPrice;
use FlexyBundle\Event\CheckoutEvents;
use FlexyBundle\Service\CartItemCount;
use FlexyBundle\Service\DeliveryDateBridge;
use FlexyBundle\Service\ExcludedPromotionsReader;
use FlexyBundle\Service\PriceDisplay;
use FlexyBundle\Service\QuoteDeliveryTerms;
use FlexyBundle\Service\TaxDisplay;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveListener;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Attribute\PreReRender;
use Symfony\UX\LiveComponent\ComponentToolsTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Thelia\Action\Coupon;
use Thelia\Api\Service\DataAccess\AttributeAccessService;
use Thelia\Domain\Cart\CartFacade;
use Thelia\Domain\Localization\Service\LangService;
use Thelia\Domain\OrderApproval\Service\OrderApprovalPlacement;

#[AsLiveComponent]
class Checkout
{
    use ComponentToolsTrait;
    use DefaultActionTrait;

    /**
     * Whether the coupon form is drawn above the totals.
     *
     * Live state rather than a template prop: the summary redraws itself on its own
     * listeners (an item added or removed, `syncSummary`), and a template prop is not sent
     * back with those re-renders — a summary mounted without the form showed it again after
     * the first change of the cart.
     */
    #[LiveProp]
    public bool $showPromoCodeForm = true;

    /** Whether the summary says that the delivery is still to come, until a carrier is chosen. */
    #[LiveProp]
    public bool $announceDelivery = false;

    public function __construct(
        private readonly AttributeAccessService $attributeAccessService,
        private readonly Coupon $coupon,
        private readonly DeliveryDateBridge $deliveryDates,
        private readonly CartFacade $cartFacade,
        private readonly LangService $langService,
        private readonly PriceDisplay $priceDisplay,
        private readonly ExcludedPromotionsReader $excludedPromotions,
        // Optional so that a child theme calling this constructor keeps working: it then counts
        // as the core does, the sum of the quantities.
        private readonly ?CartItemCount $itemCount = null,
        private readonly ?QuoteDeliveryTerms $quoteTerms = null,
        private readonly ?OrderApprovalPlacement $orderApprovalPlacement = null,
    ) {
    }

    /**
     * The cart of an accepted quote holds the discount the shop agreed: the coupon form is not offered on it.
     */
    public function isQuoteCart(): bool
    {
        return $this->quoteTerms?->isQuoteCart($this->cartFacade->getOrCreateFromSession()) ?? false;
    }

    /**
     * The cart rebuilt from an accepted approval request holds the discount the approver saw: another code would send
     * the order back to the approver, so the coupon form is not offered on it.
     */
    public function isApprovedCart(): bool
    {
        return $this->orderApprovalPlacement?->isStillApproved($this->cartFacade->getOrCreateFromSession()) ?? false;
    }

    /**
     * Every re-render of the summary follows a change an express payment module has to know
     * about: a carrier, an address, a quantity, or a change made in another tab. Its button
     * waits for a carrier and its sheet charges the total, so it is told with a browser event,
     * which spares the module being rebuilt with this component.
     *
     * Dispatched before the re-render rather than from the getter: the component's root
     * attributes are computed before its template runs, and an event dispatched while the
     * template runs lands on the next component rendered, where nobody reads it. Only a
     * re-render: the first render has nothing new to tell.
     */
    #[PreReRender]
    public function tellExpressPaymentTheSummaryChanged(): void
    {
        $this->dispatchBrowserEvent('checkout:summary-changed');
    }

    /**
     * @return array<string, mixed>
     */
    #[LiveListener(CheckoutEvents::DELETE_ITEM_EVENT)]
    #[LiveListener(CheckoutEvents::UPDATE_ITEM_QUANTITY_EVENT)]
    #[LiveListener(CheckoutEvents::ADD_ITEM_EVENT)]
    #[LiveListener('syncSummary')]
    public function getSummary(): array
    {
        $this->coupon->reconcileWithVatExemption();

        $display = $this->priceDisplay->forVisitor();

        return [
            // What the buyer reads: each figure is the one of the display of the group, the
            // others stay as they are for the modules that read the summary through the hook.
            'display' => $display,
            'subtotal' => $this->pickFromCart($display, 'raw_total_price', 'raw_taxed_total_price'),
            'postage' => $this->pickFromCart($display, 'untaxed_postage', 'taxed_postage'),
            'gift_wrapping_price' => $this->pickFromCart($display, 'untaxed_gift_wrapping', 'taxed_gift_wrapping'),
            'discount_price' => $this->pickFromCart($display, 'discount', 'taxed_discount'),
            'total' => $this->pickFromCart($display, 'total_price', 'total_taxed_price'),
            // What a buyer shown the prices untaxed reads at the foot of the summary: the cart
            // before its taxes, the taxes (total_tax_amount, below), and what is to pay.
            'total_without_taxes' => $this->pickFromCart(TaxDisplay::Untaxed, 'total_price', 'total_taxed_price'),
            'total_to_pay' => $this->pickFromCart(TaxDisplay::Taxed, 'total_price', 'total_taxed_price'),
            // Lines rather than quantities once a line is sold by measure: no "3.25 items".
            'item_count' => $this->itemCount?->ofTheSessionCart() ?? $this->attributeAccessService->attributeCart('item_count'),
            'raw_taxed_total_price' => $this->attributeAccessService->attributeCart('raw_taxed_total_price'),
            'total_taxed_price' => $this->attributeAccessService->attributeCart('total_taxed_price'),
            'total_tax_amount' => $this->attributeAccessService->attributeCart('total_tax_amount'),
            'taxed_postage' => $this->attributeAccessService->attributeCart('taxed_postage'),
            'delivery_module_id' => $this->attributeAccessService->attributeCart('delivery_module_id'),
            'taxed_discount' => $this->attributeAccessService->attributeCart('taxed_discount'),
            'discount' => $this->attributeAccessService->attributeCart('discount'),
            'gift_wrapping_title' => $this->attributeAccessService->attributeCart('gift_wrapping_title'),
            'delivery_date' => $this->deliveryDates->chosenOn($this->cartFacade->getOrCreateFromSession(), $this->langService->getLocale()),
            'taxed_gift_wrapping' => $this->attributeAccessService->attributeCart('taxed_gift_wrapping'),
            'discounts' => $this->readDiscounts($display),
            'excluded_promotions' => $this->excludedPromotions->read(),
            'coupons' => $this->attributeAccessService->attributeCoupon('coupon_list'),
            'invoice_vat_number' => $this->attributeAccessService->attributeCart('invoice_vat_number'),
            'vat_exemption_state' => $this->attributeAccessService->attributeCart('vat_exemption_state'),
        ];
    }

    /**
     * One line per promotion the cart kept — a code the customer typed or a promotion the
     * shop applies on its own — so the summary says what each of them takes off rather than
     * one unexplained total.
     *
     * A core that predates automatic promotions answers an attribute it does not know with
     * an empty string: the shape is checked, and the template falls back to the single
     * global line.
     *
     * A promotion taking nothing off — free shipping, a gift that ran out — carries no
     * figure and gets no line.
     *
     * @return list<array{label: string, taxed_amount: float, amount: float, displayed: DisplayedPrice}>
     */
    private function readDiscounts(TaxDisplay $display): array
    {
        $discounts = $this->attributeAccessService->attributeCart('discounts');

        if (!\is_array($discounts)) {
            return [];
        }

        $lines = [];

        foreach ($discounts as $discount) {
            if (!\is_array($discount) || !isset($discount['taxed_amount'], $discount['amount'])) {
                continue;
            }

            $taxedAmount = (float) $discount['taxed_amount'];

            if (0.0 === $taxedAmount) {
                continue;
            }

            $displayed = $this->priceDisplay->pick($display, (float) $discount['amount'], $taxedAmount);

            $lines[] = [
                'label' => trim((string) ($discount['label'] ?? '')),
                'taxed_amount' => $taxedAmount,
                'amount' => (float) $discount['amount'],
                'displayed' => $displayed,
            ];
        }

        // The core prorates these amounts onto the discount the cart actually charges (the last
        // line takes the remainder), taxed and untaxed alike, so they add up to the discount line
        // of the summary: the theme prints them and does not check the core's sum.
        return $lines;
    }

    /**
     * One figure of the cart, in the display of the buyer: the core publishes the cart totals
     * both with and without the taxes, the display only picks.
     */
    private function pickFromCart(TaxDisplay $display, string $untaxedAttribute, string $taxedAttribute): DisplayedPrice
    {
        return $this->priceDisplay->pick(
            $display,
            (float) $this->attributeAccessService->attributeCart($untaxedAttribute),
            (float) $this->attributeAccessService->attributeCart($taxedAttribute),
        );
    }

    /**
     * Whether the cart carries a gift wrapping to state on its own line.
     *
     * Read on the wording rather than on the amount: a wrapping the shop offers is
     * charged nothing and still belongs on the summary, because the buyer asked for it
     * and has to see that it was taken into account.
     *
     * A core that predates the feature answers an attribute it does not know with an
     * empty string, which reads as no wrapping — the theme and the core ship apart.
     */
    public function hasGiftWrapping(): bool
    {
        $title = $this->attributeAccessService->attributeCart('gift_wrapping_title');

        return \is_string($title) && '' !== $title;
    }

    public function hasTax(): bool
    {
        $taxAmount = $this->attributeAccessService->attributeCart('total_tax_amount');

        return $taxAmount !== null && $taxAmount > 0;
    }

    public function isVatExempted(): bool
    {
        return (bool) $this->attributeAccessService->attributeCart('is_vat_exempted');
    }

    public function hasDiscount(): bool
    {
        $discount = $this->attributeAccessService->attributeCart('taxed_discount');

        return $discount !== null && $discount > 0;
    }
}
