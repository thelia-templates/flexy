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

namespace FlexyBundle\Service;

use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Domain\Checkout\DTO\CheckoutViolation;
use Thelia\Model\ProductSaleElementsQuery;

/**
 * The words a page uses to say what a bundle holds: a title and a quantity per component, nothing
 * else. A cart line and an order line both end up as the same list, so the one molecule that prints
 * it (Molecules:BundleIncluded) does not care where it came from.
 *
 * Quantities are said for ONE bundle, the way the merchant composed it: the quantity of the line
 * itself is printed beside it by the page.
 */
final class BundleLines
{
    /**
     * The composition a stored cart line holds, as the JSON the core wrote; null for any other line, and for a line of
     * a model that predates the bundles (no such column, so no such accessor: Propel answers an unknown method with an
     * exception, not with null).
     */
    public static function storedComposition(object $cartLine): ?string
    {
        if (!method_exists($cartLine, 'getBundleComposition')) {
            return null;
        }

        $composition = $cartLine->getBundleComposition();

        return \is_string($composition) && '' !== $composition ? $composition : null;
    }

    /**
     * The first refusal of the checkout for the cart, read from the progression. A core that predates the verdict
     * has no `firstViolation()` (nor does `thelia/thelia@main` before it lands): the answer is then null, and the
     * redirection stays silent, as it was.
     */
    public static function firstViolationOf(object $progression, object $cart): ?CheckoutViolation
    {
        return method_exists($progression, 'firstViolation') ? $progression->firstViolation($cart) : null;
    }

    /**
     * What the shopper reads about a pack the order can no longer take as it stands, on the cart line and when
     * the checkout sends them back to the cart. One sentence, so that the two places say the same thing; the core
     * words it in a catalogue this theme does not feed, hence read from the theme's.
     */
    public static function notOrderableMessage(TranslatorInterface $translator, string $productReference): string
    {
        return $translator->trans(
            'The pack %ref can no longer be ordered as it is in your cart. Please remove it and add it again.',
            ['%ref' => $productReference],
        );
    }

    /**
     * A decimal quantity as a shopper reads it: no trailing zeros, no trailing point.
     */
    public static function formatQuantity(float|int|string $quantity): string
    {
        if (\is_string($quantity) && !is_numeric($quantity)) {
            return '0';
        }

        $formatted = rtrim(rtrim(number_format((float) $quantity, 6, '.', ''), '0'), '.');

        return '' === $formatted || '-0' === $formatted ? '0' : $formatted;
    }

    /**
     * The components a cart line carries, as the core publishes them under `bundle_components` of
     * `attr('cart', 'cart_items')`: only what the page prints is kept, so that the list is cheap to
     * serialize into a LiveComponent.
     *
     * @param mixed                                                   $components the value found under the key, anything when the core predates the feature
     * @param array<int, array{decimals: int, unitCode: string|null}> $measures   see measuresOf()
     *
     * @return list<array{title: string, quantity: string, decimals?: int, unitCode?: string|null}>
     */
    public static function fromCartComponents(mixed $components, array $measures = []): array
    {
        if (!\is_array($components)) {
            return [];
        }

        $lines = [];

        foreach ($components as $component) {
            if (!\is_array($component)) {
                continue;
            }

            $title = trim((string) ($component['title'] ?? ''));

            if ('' === $title) {
                continue;
            }

            $lines[] = ['title' => $title, 'quantity' => self::formatQuantity($component['quantity'] ?? 1)]
                + ($measures[(int) ($component['productSaleElementsId'] ?? 0)] ?? []);
        }

        return $lines;
    }

    /**
     * The decimals and the unit of the components sold by measure, which a cart does not publish:
     * one query for the line.
     *
     * @return array<int, array{decimals: int, unitCode: string|null}> by sale element id
     */
    public static function measuresOf(mixed $components): array
    {
        $ids = \is_array($components) ? array_filter(array_column($components, 'productSaleElementsId')) : [];

        if ([] === $ids) {
            return [];
        }

        $measures = [];

        foreach (ProductSaleElementsQuery::create()->filterById($ids)->find() as $saleElement) {
            if ($saleElement->getQuantityDecimals() > 0) {
                $measures[(int) $saleElement->getId()] = ['decimals' => (int) $saleElement->getQuantityDecimals(), 'unitCode' => $saleElement->getUnitCode()];
            }
        }

        return $measures;
    }

    /**
     * The components of a bundle line of an order, from the lines the order stored. Each stores the
     * quantity of the whole line (one bundle holds 2 helmets, three bundles bought: 6), divided back
     * here to the quantity of one bundle, which is what the cart said.
     *
     * @param array<string, mixed>       $bundleLine
     * @param list<array<string, mixed>> $componentLines
     *
     * @return list<array{title: string, quantity: string, decimals?: int, unitCode?: string|null}>
     */
    public static function fromOrderComponents(array $bundleLine, array $componentLines): array
    {
        $bundleQuantity = (float) ($bundleLine['quantity'] ?? 1);
        $divisor = $bundleQuantity > 0.0 ? $bundleQuantity : 1.0;
        $lines = [];

        foreach ($componentLines as $component) {
            $lines[] = [
                'title' => (string) ($component['title'] ?? ''),
                'quantity' => self::formatQuantity((float) ($component['quantity'] ?? 0) / $divisor),
            ] + ((int) ($component['quantityDecimals'] ?? 0) > 0
                ? ['decimals' => (int) $component['quantityDecimals'], 'unitCode' => $component['unitCode'] ?? null]
                : []);
        }

        return $lines;
    }
}
