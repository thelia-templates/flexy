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

namespace FlexyBundle\DTO;

use FlexyBundle\Service\BundleLines;

class CartItemDto
{
    public int $id = 0;
    public int $cartId = 0;
    public int $productId = 0;
    /** In the unit the line is sold in: 1.25 for a kilogram and a quarter. */
    public float $quantity = 0.0;
    public int $productSaleElementsId = 0;
    public float $price = 0.0;
    public float $promoPrice = 0.0;
    public int $promo = 0;
    /** The line was put in the cart by a promotion: the shop owns it, not the customer. */
    public bool $isOffered = false;
    /** The line is one of a quote: its quantity and its price are the quote's, and the buyer changes neither. */
    public bool $isFrozen = false;
    /**
     * What the promotion owning this line takes off the cart because of it, bounded by what
     * the line is worth (a discount larger than the line takes the line), taxes included and
     * excluded. Zero on every line the shopper put there, and on an offered line the core has
     * not priced: a gift given at a percentage off carries less than the line is worth, one
     * given outright carries all of it. The core publishes these figures: the theme prints them.
     */
    public float $offeredEffectiveTaxed = 0.0;
    public float $offeredEffectiveUntaxed = 0.0;
    /** What the line is worth for its whole quantity at the price it is charged. */
    public float $lineTotalTaxed = 0.0;
    public float $lineTotalUntaxed = 0.0;
    /** The same once the effective discount is taken off: what the buyer pays for the line. */
    public float $lineTotalAfterDiscountTaxed = 0.0;
    public float $lineTotalAfterDiscountUntaxed = 0.0;
    public ?ProductDTO $product = null;
    /**
     * The stock of the sale element, in the same unit as the quantity: a whole number for a quantity
     * sold without decimals, a float otherwise. Left as `mixed` because the DTO travels in a LiveProp,
     * which refuses a union type.
     */
    public mixed $stock = 0;
    public bool $stockManaged = true;
    /** The line is sold below zero stock: the shop gets the stock back after the order. */
    public bool $isPreorder = false;
    /** When the stock is expected back (Y-m-d), for a pre-order line the merchant dated. */
    public ?string $restockDate = null;
    public string $title = '';
    public string $desc = '';
    /**
     * What the bundle holds for one bundle, for the line to list under itself. Scalars only: the DTO
     * travels in a LiveProp.
     *
     * @var array<int, array<string, int|string|null>>
     */
    public array $bundleComponents = [];
    /**
     * False when the core says the order can no longer take this pack as it stands (the catalogue moved under
     * its composition). True for every other line, and for a core that predates the verdict.
     */
    public bool $bundleOrderable = true;
    /**
     * The reason the core gives for it, already translated; empty for an orderable line and for a core that
     * words none.
     */
    public string $bundleRefusal = '';
    /**
     * The quantity rule of the sale element, as QuantityRuleDTO::toArray() writes it: an array
     * travels in the LiveProp, a readonly object would not hydrate. Empty on a core without
     * quantity rules, which reads as one at a time.
     *
     * @var array<string, mixed>
     */
    public array $quantityRule = [];
    /**
     * How many more units bring the line to the next quantity tier of its price list; 0 when the line announces none.
     * The units are counted on the whole combination in the cart, so the quantity the tier starts from is given apart.
     * The figures are the unit price of that tier, untaxed and taxed, as the core publishes them.
     */
    public int $nextTierMissing = 0;
    public int $nextTierQuantity = 0;
    public ?float $nextTierPrice = null;
    public ?float $nextTierTaxedPrice = null;

    public static function fromArray(array $data): self
    {
        $cartItem = new self();
        $cartItem->id = isset($data['id']) ? (int) $data['id'] : 0;
        $cartItem->cartId = isset($data['cartId']) ? (int) $data['cartId'] : 0;
        $cartItem->productId = isset($data['productId']) ? (int) $data['productId'] : 0;
        $cartItem->quantity = isset($data['quantity']) ? (float) $data['quantity'] : 0.0;
        $cartItem->productSaleElementsId = isset($data['productSaleElementsId']) ? (int) $data['productSaleElementsId'] : 0;
        $cartItem->price = isset($data['price']) ? (float) $data['price'] : 0.0;
        $cartItem->promoPrice = isset($data['promoPrice']) ? (float) $data['promoPrice'] : 0.0;
        $cartItem->promo = isset($data['promo']) ? (int) $data['promo'] : 0;
        // TINYINT column: the model hands it over as an int, and a core that predates
        // offered lines hands over nothing at all.
        $cartItem->isOffered = (bool) ($data['isOffered'] ?? false);
        // The column that ties the line to a line of a quote; a core without quotes has none.
        $cartItem->isFrozen = null !== ($data['quoteItemId'] ?? null);
        // Not columns: the core publishes them alongside the line, in whichever spelling its
        // data access layer uses, and a core that predates them publishes nothing.
        $cartItem->offeredEffectiveTaxed = self::amount($data, 'offeredEffectiveTaxed', 'offered_effective_taxed');
        $cartItem->offeredEffectiveUntaxed = self::amount($data, 'offeredEffectiveUntaxed', 'offered_effective_untaxed');
        $cartItem->lineTotalTaxed = self::amount($data, 'lineTotalTaxed', 'line_total_taxed');
        $cartItem->lineTotalUntaxed = self::amount($data, 'lineTotalUntaxed', 'line_total_untaxed');
        $cartItem->lineTotalAfterDiscountTaxed = self::amount($data, 'lineTotalAfterDiscountTaxed', 'line_total_after_discount_taxed');
        $cartItem->lineTotalAfterDiscountUntaxed = self::amount($data, 'lineTotalAfterDiscountUntaxed', 'line_total_after_discount_untaxed');
        $cartItem->stock = isset($data['stock']) ? (\is_float($data['stock']) ? $data['stock'] : (int) $data['stock']) : 0;
        $cartItem->stockManaged = isset($data['stockManaged']) ? (bool) $data['stockManaged'] : true;
        $cartItem->isPreorder = (bool) ($data['isPreorder'] ?? false);
        $cartItem->restockDate = isset($data['restockDate']) && '' !== $data['restockDate'] ? (string) $data['restockDate'] : null;
        $cartItem->title = $data['title'] ?? '';
        $cartItem->desc = $data['desc'] ?? '';
        // Not a column the theme can count on: a core that predates the bundles publishes none.
        $components = $data['bundleComponents'] ?? [];
        $cartItem->bundleComponents = BundleLines::fromCartComponents($components, BundleLines::measuresOf($components));
        $cartItem->bundleOrderable = (bool) ($data['bundleOrderable'] ?? true);
        $cartItem->bundleRefusal = (string) ($data['bundleRefusal'] ?? '');
        $cartItem->quantityRule = \is_array($data['quantityRule'] ?? null) ? $data['quantityRule'] : [];
        $cartItem->nextTierMissing = (int) ($data['nextTierMissing'] ?? 0);
        $cartItem->nextTierQuantity = (int) ($data['nextTierQuantity'] ?? 0);
        $cartItem->nextTierPrice = isset($data['nextTierPrice']) ? (float) $data['nextTierPrice'] : null;
        $cartItem->nextTierTaxedPrice = isset($data['nextTierTaxedPrice']) ? (float) $data['nextTierTaxedPrice'] : null;

        if (isset($data['product'])) {
            $cartItem->product = $data['product'] instanceof ProductDTO
                ? $data['product']
                : ProductDTO::fromArray($data['product']);
        }

        return $cartItem;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function amount(array $data, string $camelKey, string $snakeKey): float
    {
        return (float) ($data[$camelKey] ?? $data[$snakeKey] ?? 0.0);
    }

    public function rule(): QuantityRuleDTO
    {
        return QuantityRuleDTO::fromArray($this->quantityRule);
    }
}
