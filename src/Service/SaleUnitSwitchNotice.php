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

use Propel\Runtime\ActiveQuery\Criteria;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Thelia\Core\Event\Cart\CartSaleUnitSwitchedEvent;
use Thelia\Domain\Localization\Service\LangService;
use Thelia\Model\ProductI18nQuery;

/**
 * What a switch of sale unit did to the cart, told to the visitor on the next page.
 *
 * The core leaves a summary in the session flash bag under CartSaleUnitSwitchedEvent::FLASH_KEY: the
 * lines it removed, the quantities it brought down, the lines now at the price of the new unit and
 * the codes that name no promotion there. A line carries ids and a reference, not a title: the
 * titles are read here, in the language of the page, and the reference stands in for a product that
 * has none. Reading the bag empties it, so the notice is told once; the session of a visitor who
 * has none is not started by the reading, the core's session answers an empty bag.
 *
 * A core older than the summary never writes the key: there is nothing to tell.
 */
final readonly class SaleUnitSwitchNotice
{
    public function __construct(
        private RequestStack $requestStack,
        private LangService $langService,
    ) {
    }

    /**
     * Takes the summaries out of the flash bag; null when the page is fetched ahead of a click (the
     * page that is really opened must find them) or when there is nothing to tell.
     *
     * @return array{removed: list<string>, reduced: list<array{product: string, from: string, to: string}>, repriced: list<string>, removedCoupons: list<string>}|null
     */
    public function consume(): ?array
    {
        $request = $this->requestStack->getMainRequest();

        if (null === $request || PrefetchRequest::is($request) || !$request->hasSession()) {
            return null;
        }

        $session = $request->getSession();

        if (!$session instanceof FlashBagAwareSessionInterface) {
            return null;
        }

        return $this->describe($session->getFlashBag()->get(self::flashKey()));
    }

    /**
     * @param array<mixed> $summaries the entries of the flash bag, one per switch since the last page
     *
     * @return array{removed: list<string>, reduced: list<array{product: string, from: string, to: string}>, repriced: list<string>, removedCoupons: list<string>}|null
     */
    public function describe(array $summaries): ?array
    {
        $summaries = array_values(array_filter($summaries, \is_array(...)));
        $titles = $this->titlesOf($summaries);
        $notice = ['removed' => [], 'reduced' => [], 'repriced' => [], 'removedCoupons' => []];

        foreach ($summaries as $summary) {
            foreach (self::lines($summary, 'removed') as $line) {
                $notice['removed'][] = $this->nameOf($line, $titles);
            }

            foreach (self::lines($summary, 'reduced') as $line) {
                $notice['reduced'][] = [
                    'product' => $this->nameOf($line, $titles),
                    'from' => BundleLines::formatQuantity(self::number($line, 'previous_quantity')),
                    'to' => BundleLines::formatQuantity(self::number($line, 'quantity')),
                ];
            }

            foreach (self::lines($summary, 'repriced') as $line) {
                $notice['repriced'][] = $this->nameOf($line, $titles);
            }

            foreach (\is_array($summary['removed_coupons'] ?? null) ? $summary['removed_coupons'] : [] as $code) {
                if (\is_string($code) && '' !== $code) {
                    $notice['removedCoupons'][] = $code;
                }
            }
        }

        $notice['removedCoupons'] = array_values(array_unique($notice['removedCoupons']));

        return [] === $notice['removed'] && [] === $notice['reduced'] && [] === $notice['repriced'] && [] === $notice['removedCoupons'] ? null : $notice;
    }

    private static function flashKey(): string
    {
        return \defined(CartSaleUnitSwitchedEvent::class.'::FLASH_KEY') ? CartSaleUnitSwitchedEvent::FLASH_KEY : 'thelia.cart.sale_unit_switch';
    }

    /**
     * @param array<mixed> $summary
     *
     * @return list<array<mixed>>
     */
    private static function lines(array $summary, string $key): array
    {
        return \is_array($summary[$key] ?? null) ? array_values(array_filter($summary[$key], \is_array(...))) : [];
    }

    /**
     * @param array<mixed> $line
     */
    private static function number(array $line, string $key): float
    {
        return is_numeric($line[$key] ?? null) ? (float) $line[$key] : 0.0;
    }

    /**
     * @param array<mixed>       $line
     * @param array<int, string> $titles
     */
    private function nameOf(array $line, array $titles): string
    {
        $productId = \is_int($line['product_id'] ?? null) ? $line['product_id'] : 0;
        $reference = \is_string($line['ref'] ?? null) ? $line['ref'] : '';

        return $titles[$productId] ?? $reference;
    }

    /**
     * The titles of the products the lines name, in the language of the page; a product with no title
     * in it is left out, and its reference is told instead.
     *
     * @param list<array<mixed>> $summaries
     *
     * @return array<int, string>
     */
    private function titlesOf(array $summaries): array
    {
        $productIds = [];

        foreach ($summaries as $summary) {
            foreach (['removed', 'reduced', 'repriced'] as $key) {
                foreach (self::lines($summary, $key) as $line) {
                    if (\is_int($line['product_id'] ?? null)) {
                        $productIds[$line['product_id']] = $line['product_id'];
                    }
                }
            }
        }

        if ([] === $productIds) {
            return [];
        }

        $titles = [];

        foreach (ProductI18nQuery::create()->filterById(array_values($productIds), Criteria::IN)->filterByLocale($this->langService->getLocale())->find() as $translation) {
            if ('' !== trim((string) $translation->getTitle())) {
                $titles[(int) $translation->getId()] = (string) $translation->getTitle();
            }
        }

        return $titles;
    }
}
