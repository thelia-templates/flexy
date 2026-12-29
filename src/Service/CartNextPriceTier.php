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

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpFoundation\RequestStack;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Core\Security\SecurityContext;
use Thelia\Domain\Cart\DTO\PricedCartLine;
use Thelia\Domain\Cart\Service\CartLineSupplementProviderInterface;
use Thelia\Domain\Catalog\Product\ProductTaxedPriceResolver;
use Thelia\Domain\Pricing\PriceVisibility\PriceTierPublisher;
use Thelia\Model\CartItem;
use Thelia\Model\Currency;
use Thelia\Model\Customer;

/**
 * The next quantity tier of the price list that prices a line of the cart, for the lines that can announce one:
 * how many more units make the unit price drop below what the line pays now, and to what.
 *
 * The tiers are the ones the core publishes for the buyer (PriceTierPublisher, the `priceTiers` of the front
 * API): nothing is priced here. They are read once for all the lines of the cart.
 *
 * The units missing are counted as the cart prices the tier: on the units of the combination its lines hold
 * together (CartLinePricer), gifts, packs, subscriptions and quoted lines left out.
 */
final readonly class CartNextPriceTier
{
    /**
     * @param iterable<CartLineSupplementProviderInterface> $supplementProviders
     */
    public function __construct(
        private PriceTierPublisher $tierPublisher,
        private SecurityContext $securityContext,
        private RequestStack $requestStack,
        private ProductTaxedPriceResolver $taxedPriceResolver,
        #[AutowireIterator(CartLineSupplementProviderInterface::TAG)]
        private iterable $supplementProviders = [],
    ) {
    }

    /**
     * @param iterable<CartItem> $lines
     *
     * @return array<int, array{missing: int, quantity: int, price: float, taxedPrice: float|null}> by line id, `quantity` the one the tier starts from; a line with no next tier is absent
     */
    public function forLines(iterable $lines): array
    {
        $candidates = [];
        $saleElementsIds = [];
        $unitsBySaleElement = [];

        foreach ($lines as $line) {
            if ($this->countsTowardsTheTier($line)) {
                $saleElementsId = (int) $line->getProductSaleElementsId();
                $unitsBySaleElement[$saleElementsId] = ($unitsBySaleElement[$saleElementsId] ?? 0.0) + (float) $line->getQuantity();
            }

            if (!$this->canAnnounce($line)) {
                continue;
            }

            $candidates[] = $line;
            $saleElementsIds[(int) $line->getProductSaleElementsId()] = (int) $line->getProductSaleElementsId();
        }

        if ([] === $candidates) {
            return [];
        }

        $currency = $this->currency();
        $customer = $this->customer();
        // Without a product, the publisher reads the sale elements of the whole cart at once and leaves the taxes out.
        $tiers = $this->tierPublisher->forProduct(null, array_values($saleElementsIds), $currency, $customer);
        $next = [];
        $announcing = [];

        foreach ($candidates as $line) {
            $quantity = floor($unitsBySaleElement[(int) $line->getProductSaleElementsId()] ?? (float) $line->getQuantity());
            $currentPrice = $this->atStoredPrecision($line->getRealPrice());

            // The tiers are published in order of quantity and a tier may raise the price: the one announced is the
            // nearest above the quantity that lowers what the line pays now.
            foreach ($tiers[(int) $line->getProductSaleElementsId()] ?? [] as $tier) {
                if ($tier['minQuantity'] <= $quantity || $this->atStoredPrecision($tier['price']) >= $currentPrice) {
                    continue;
                }

                $next[(int) $line->getId()] = [
                    'missing' => (int) ($tier['minQuantity'] - $quantity),
                    'quantity' => (int) $tier['minQuantity'],
                    'price' => $tier['price'],
                    'taxedPrice' => null,
                ];
                $announcing[(int) $line->getId()] = $line;

                break;
            }
        }

        $announcing = array_diff_key($announcing, $this->supplemented($announcing, $currency, $customer));
        $this->taxedPriceResolver->preload(array_map(static fn (CartItem $line): int => (int) $line->getProductId(), $announcing));
        $next = array_intersect_key($next, $announcing);

        foreach ($announcing as $lineId => $line) {
            $next[$lineId]['taxedPrice'] = $this->taxedPriceResolver->taxedPrice((int) $line->getProductId(), $next[$lineId]['price'], $currency);
        }

        return $next;
    }

    /**
     * The lines a module adds an amount to. The tiers do not hold it and what it comes to at the next one is not
     * known, so such a line announces no price rather than a wrong one.
     *
     * @param array<int, CartItem> $lines by line id
     *
     * @return array<int, true> by line id
     */
    private function supplemented(array $lines, Currency $currency, ?Customer $customer): array
    {
        if ([] === $lines) {
            return [];
        }

        $priced = array_map(
            static fn (CartItem $line): PricedCartLine => new PricedCartLine($line, (float) $line->getPrice(), (float) $line->getPromoPrice(), (bool) $line->getPromo()),
            $lines,
        );
        $supplements = [];

        foreach ($this->supplementProviders as $provider) {
            foreach ($provider->supplementsOf($priced, $currency, $customer) as $lineId => $supplement) {
                $supplements[$lineId] = ($supplements[$lineId] ?? 0.0) + $supplement;
            }
        }

        return array_map(static fn (): bool => true, array_filter($supplements, static fn (float $supplement): bool => 0.0 !== $supplement));
    }

    /**
     * A gift, a pack, a subscription and a line sold by measure carry no tier of the quantity: the price of the first
     * is the shop's, the second is one price for its composition, the third a plan's, and "2 more" means nothing for
     * a fraction.
     */
    private function canAnnounce(CartItem $line): bool
    {
        if (!$this->countsTowardsTheTier($line)) {
            return false;
        }

        $quantity = (float) $line->getQuantity();

        return $quantity >= 0.0 && floor($quantity) === $quantity;
    }

    /**
     * The lines the cart prices on the tiers of the price list. A quoted line keeps the price agreed on.
     */
    private function countsTowardsTheTier(CartItem $line): bool
    {
        if ($line->getIsOffered() || null !== $line->getBundleComposition()) {
            return false;
        }

        if (method_exists($line, 'getSubscriptionPlanId') && null !== $line->getSubscriptionPlanId()) {
            return false;
        }

        return !method_exists($line, 'getQuoteItemId') || null === $line->getQuoteItemId();
    }

    // Both prices are compared at the precision they are stored in, so a float that drifts does not hide a tier.
    private function atStoredPrecision(float $price): float
    {
        return (float) \sprintf('%.6f', $price);
    }

    private function currency(): Currency
    {
        $session = $this->requestStack->getCurrentRequest()?->hasSession() ? $this->requestStack->getSession() : null;

        return $session instanceof Session ? $session->getCurrency() : Currency::getDefaultCurrency();
    }

    private function customer(): ?Customer
    {
        $customer = $this->securityContext->getCustomerUser();

        return $customer instanceof Customer ? $customer : null;
    }
}
