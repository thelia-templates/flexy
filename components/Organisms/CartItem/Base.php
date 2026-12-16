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

namespace FlexyBundle\Components\Organisms\CartItem;

use FlexyBundle\DTO\CartItemDto;
use FlexyBundle\DTO\DisplayedPrice;
use FlexyBundle\DTO\QuantityRuleDTO;
use FlexyBundle\Service\BundleLines;
use FlexyBundle\Service\CartStockService;
use FlexyBundle\Service\PriceDisplay;
use FlexyBundle\Service\ProductSaleElementsService;
use FlexyBundle\Service\Subscription\SubscriptionLineView;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;
use Thelia\Domain\Localization\Service\LangService;
use Thelia\Domain\Pricing\MoneyRounding;
use Thelia\Domain\Taxation\TaxEngine\TaxEngine;
use Thelia\Model\CartItemQuery;
use Thelia\Model\ProductImageQuery;
use Thelia\Model\ProductSaleElementsProductImageQuery;

#[AsTwigComponent]
class Base
{
    public CartItemDto $cartItem;
    public bool $outOfStock = false;
    public bool $insufficientStock = false;
    public bool $promo = false;
    public bool $isOffered = false;
    /** The promotion owning this line takes something off the cart because of it. */
    public bool $offeredIsDiscounted = false;
    public ?int $pseImageId = null;
    /**
     * The prices of the line, each as the buyer reads it: `price` and `promoPrice` per unit,
     * `offered` and `offeredEffective` for the whole line of a gift.
     *
     * @var array<string, DisplayedPrice>
     */
    public array $prices = [];
    /** The unit price of the next quantity tier of the line, as the buyer reads it; null when the line announces none. */
    public ?DisplayedPrice $nextTierPrice = null;
    public int $nextTierMissing = 0;
    /** The quantity the next tier starts from: the units of the combination the whole cart holds plus the ones missing. */
    public int $nextTierQuantity = 0;
    public string $title = '';
    public ?string $desc = '';
    public string $url = '';
    public array $attributesAv = [];
    /** What tells the shopper this pack can no longer be ordered as it is; empty for any line the order can take. */
    public string $unorderableMessage = '';
    /**
     * What a line bought on a subscription plan says about it (period, trial, first installment date, price of an
     * installment); null for every other line and on a core without subscriptions. Codes and numbers: the template writes the sentences.
     *
     * @var array<string, mixed>|null
     */
    public ?array $subscription = null;

    public function __construct(
        private readonly ProductSaleElementsService $pseService,
        private readonly TaxEngine $taxEngine,
        private readonly LangService $langService,
        private readonly CartStockService $cartStockService,
        // The `translator` service is the one carrying the theme catalogue, which the autowired interface is not.
        #[Autowire(service: 'translator')]
        private readonly TranslatorInterface $translator,
        private readonly PriceDisplay $priceDisplay,
        // Optional: a core without subscriptions has no such service, and a unit test builds this component by hand.
        private readonly ?SubscriptionLineView $subscriptionLineView = null,
    ) {
    }

    /** The minimum, step and decimals the line moves by. */
    public function getRule(): QuantityRuleDTO
    {
        return $this->cartItem->rule();
    }

    /**
     * The quantity in the field, written with the decimals of the line in the language of the
     * page: "1,25" for a kilogram and a quarter on a French page, "2" for two pieces.
     */
    public function getFieldQuantity(): string
    {
        return $this->cartItem->rule()->fieldValue($this->cartItem->quantity, $this->langService->getLocale());
    }

    public function mount(CartItemDto $cartItem): void
    {
        $this->cartItem = $cartItem;

        // Read before the model lookup: a line the shop put in the cart still renders as
        // offered even when nothing else about it can be resolved.
        $this->isOffered = $cartItem->isOffered;

        if ($this->isOffered) {
            // Set before anything is priced: the early return below still leaves a line
            // that renders as offered, and it must not print a figure that is not there.
            $this->prices['offered'] = new DisplayedPrice(0.0, $this->priceDisplay->forVisitor());
            $this->prices['offeredEffective'] = $this->prices['offered'];
        }

        $cartItemModel = CartItemQuery::create()->findPk($cartItem->id);

        if (null === $cartItemModel) {
            return;
        }

        $pse = $cartItemModel->getProductSaleElements();
        $locale = $this->langService->getLocale();
        // The model of the line applies the rule of the shop for a product without a translation in this language.
        $product = $cartItemModel->getProduct(null, $locale);
        // Read before the pricing below: it asks the line for its product again, without a locale, which puts the
        // same instance back in the default language.
        $this->title = (string) $product->getTitle();
        $this->desc = $product->getChapo();
        $taxCountry = $this->taxEngine->getDeliveryCountry();

        $display = $this->priceDisplay->forVisitor();

        if ($cartItem->nextTierMissing > 0) {
            $this->nextTierPrice = $this->priceDisplay->choose($display, $cartItem->nextTierPrice, $cartItem->nextTierTaxedPrice);
            $this->nextTierMissing = null === $this->nextTierPrice ? 0 : $cartItem->nextTierMissing;
            $this->nextTierQuantity = $cartItem->nextTierQuantity;
        }

        $this->prices = [
            'price' => $this->priceDisplay->pick($display, (float) $cartItemModel->getPrice(), MoneyRounding::toTheCent($cartItemModel->getTaxedPrice($taxCountry))),
            'promoPrice' => $this->priceDisplay->pick($display, (float) $cartItemModel->getPromoPrice(), MoneyRounding::toTheCent($cartItemModel->getTaxedPromoPrice($taxCountry))),
        ];

        if ($this->isOffered) {
            // The whole line, not one unit: the promotion prices what it gives away by the
            // line, and a gift given by twos is struck and charged as one figure. Every figure
            // is the core's, bounded by what the line is worth: the shopper is never shown a
            // negative price, whatever the promotion was configured with.
            $discount = $display->isTaxed() ? $cartItem->offeredEffectiveTaxed : $cartItem->offeredEffectiveUntaxed;

            // Half a cent: below it the two figures print the same, and striking a price to
            // show the same price again says nothing.
            $this->offeredIsDiscounted = $discount >= 0.005;

            $this->prices['offered'] = $this->priceDisplay->pick($display, $cartItem->lineTotalUntaxed, $cartItem->lineTotalTaxed);
            $this->prices['offeredEffective'] = $this->priceDisplay->pick(
                $display,
                $cartItem->lineTotalAfterDiscountUntaxed,
                $cartItem->lineTotalAfterDiscountTaxed,
            );
        }

        if (!$cartItem->bundleOrderable) {
            // The core words the refusal (and translates it); the theme's sentence stands in for a core that does not.
            $this->unorderableMessage = '' !== $cartItem->bundleRefusal
                ? $cartItem->bundleRefusal
                : BundleLines::notOrderableMessage($this->translator, (string) $product->getRef());
        }

        if (null !== $this->subscriptionLineView && method_exists($cartItemModel, 'getSubscriptionPlanId')) {
            $this->subscription = $this->subscriptionLineView->ofLine($cartItemModel);
        }

        $this->promo = (bool) $cartItemModel->getPromo();
        $this->url = $product->getUrl($locale);
        $this->outOfStock = $this->cartStockService->isOutOfStock($cartItem);
        $this->insufficientStock = $this->cartStockService->isInsufficient($cartItem);
        $this->attributesAv = $this->pseService->getAttributesAvFromPse($pse);

        // getImages() renders visible images only, so an image hidden by the merchant must
        // not win the slot here: it would come back as the placeholder.
        $pseImageId = ProductSaleElementsProductImageQuery::create()
            ->filterByProductSaleElementsId($pse->getId())
            ->useProductImageQuery()
                ->filterByVisible(true)
                ->orderByPosition()
            ->endUse()
            ->findOne()
            ?->getProductImageId();

        if (null !== $pseImageId) {
            $this->pseImageId = $pseImageId;

            return;
        }

        $this->pseImageId = ProductImageQuery::create()
            ->filterByProductId($product->getId())
            ->filterByVisible(true)
            ->orderByPosition()
            ->findOne()
            ?->getId();
    }
}
