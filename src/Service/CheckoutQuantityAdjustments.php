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

use FlexyBundle\EventListener\QuantityAdjustedFlashListener;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Thelia\Domain\Checkout\Exception\CartQuantitiesAdjustedException;
use Thelia\Domain\Localization\Service\LangService;
use Thelia\Model\ProductSaleElementsQuery;

/**
 * @phpstan-type AdjustedLine array{product: string, requested: float, quantity: float|null, decimals: int, unitCode: string|null, message: string}
 */
final readonly class CheckoutQuantityAdjustments
{
    public const FLASH_KEY = 'flexy.checkout_quantities_adjusted';

    public function __construct(
        private RequestStack $requestStack,
        private LangService $langService,
    ) {
    }

    public function remember(CartQuantitiesAdjustedException $adjusted): void
    {
        $session = $this->session();

        if (null === $session || !method_exists($adjusted, 'violationDetails')) {
            return;
        }

        $lines = $this->lines($adjusted->violationDetails()['lines']);

        if ([] === $lines) {
            return;
        }

        $flashBag = $session->getFlashBag();
        $told = array_map(static fn (array $line): string => $line['title']."\0".$line['message'], $lines);
        $kept = array_values(array_filter(
            $flashBag->get(QuantityAdjustedFlashListener::FLASH_KEY),
            static fn (mixed $flash): bool => !\is_array($flash) || !\in_array(($flash['product'] ?? '')."\0".($flash['message'] ?? ''), $told, true),
        ));

        if ([] !== $kept) {
            $flashBag->set(QuantityAdjustedFlashListener::FLASH_KEY, $kept);
        }

        $flashBag->set(self::FLASH_KEY, array_map(static function (array $line): array {
            unset($line['title']);

            return $line;
        }, $lines));
    }

    /**
     * @param array<mixed> $details
     *
     * @return list<array{title: string, product: string, requested: float, quantity: float|null, decimals: int, unitCode: string|null, message: string}>
     */
    private function lines(array $details): array
    {
        $saleElementIds = array_values(array_unique(array_filter(array_map(
            static fn (mixed $line): int => \is_array($line) ? (int) ($line['productSaleElementsId'] ?? 0) : 0,
            $details,
        ))));

        $saleElements = [];

        foreach ([] === $saleElementIds ? [] : ProductSaleElementsQuery::create()->filterById($saleElementIds)->joinWithProduct()->find() as $saleElement) {
            $saleElements[(int) $saleElement->getId()] = $saleElement;
        }

        $locale = $this->langService->getLocale();
        $lines = [];

        foreach ($details as $line) {
            if (!\is_array($line) || !\is_string($line['message'] ?? null)) {
                continue;
            }

            $saleElement = $saleElements[(int) ($line['productSaleElementsId'] ?? 0)] ?? null;
            $product = $saleElement?->getProduct();
            $title = null === $product ? '' : (string) $product->setLocale($locale)->getTitle();

            $requested = (float) ($line['requested'] ?? 0);
            $quantity = null === ($line['quantity'] ?? null) ? null : (float) $line['quantity'];

            $lines[] = [
                'title' => $title,
                'product' => '' !== $title || null === $product ? $title : (string) $product->getRef(),
                'requested' => $requested,
                'quantity' => $quantity,
                'decimals' => max((int) ($saleElement?->getQuantityDecimals() ?? 0), self::decimalsOf($requested), self::decimalsOf($quantity ?? 0.0)),
                'unitCode' => $saleElement?->getUnitCode(),
                'message' => $line['message'],
            ];
        }

        return $lines;
    }

    private static function decimalsOf(float $quantity): int
    {
        $written = rtrim(rtrim(number_format($quantity, 3, '.', ''), '0'), '.');
        $point = strpos($written, '.');

        return false === $point ? 0 : \strlen($written) - $point - 1;
    }

    private function session(): ?FlashBagAwareSessionInterface
    {
        $request = $this->requestStack->getMainRequest();

        if (null === $request || !$request->hasSession()) {
            return null;
        }

        $session = $request->getSession();

        return $session instanceof FlashBagAwareSessionInterface ? $session : null;
    }
}
