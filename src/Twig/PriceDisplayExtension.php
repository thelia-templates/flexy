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

namespace FlexyBundle\Twig;

use FlexyBundle\DTO\DisplayedPrice;
use FlexyBundle\DTO\DisplayedPriceTier;
use FlexyBundle\Service\PriceDisplay;
use FlexyBundle\Service\TaxDisplay;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Form\FormView;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * The templates' door onto PriceDisplay: they ask which display applies, hand it the figures
 * the core published, and print what comes back with the mention component. None of them
 * chooses between a taxed and an untaxed amount on its own.
 */
class PriceDisplayExtension extends AbstractExtension
{
    public function __construct(
        private readonly PriceDisplay $priceDisplay,
        #[Autowire(service: 'translator')]
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('tax_mention', [$this, 'taxMention']),
        ];
    }

    /**
     * The mention of a figure, translated, as plain text: for the places that write it inside
     * a sentence or an attribute (a label, an aria-valuetext), where the mention component
     * and its markup cannot go. One wording for every place a price is told.
     */
    public function taxMention(TaxDisplay|DisplayedPrice|string $of): string
    {
        $display = match (true) {
            $of instanceof DisplayedPrice => $of->display,
            $of instanceof TaxDisplay => $of,
            default => TaxDisplay::from($of),
        };

        return $this->translator->trans($display->mention());
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('visitor_tax_display', [$this, 'visitorTaxDisplay']),
            new TwigFunction('displayed_price', [$this, 'displayedPrice']),
            new TwigFunction('price_tiers', [$this, 'priceTiers']),
            new TwigFunction('price_with_answers', [$this, 'priceWithAnswers']),
            new TwigFunction('price_tiers_with_answers', [$this, 'priceTiersWithAnswers']),
            new TwigFunction('order_total', [$this, 'orderTotal']),
        ];
    }

    public function visitorTaxDisplay(): TaxDisplay
    {
        return $this->priceDisplay->forVisitor();
    }

    /**
     * What a placed order cost, in the display it was placed under.
     *
     * @param array<string, mixed> $order
     */
    public function orderTotal(array $order): DisplayedPrice
    {
        return $this->priceDisplay->orderTotal($this->priceDisplay->forOrder($order), $order);
    }

    /**
     * The tiers of a price list in the display of the buyer, for the table of tiers of a product sheet.
     *
     * @param list<array<string, mixed>> $priceTiers
     *
     * @return list<DisplayedPriceTier>
     */
    public function priceTiers(TaxDisplay $display, array $priceTiers): array
    {
        return $this->priceDisplay->tiers($display, $priceTiers);
    }

    public function displayedPrice(TaxDisplay $display, ?float $untaxed, ?float $taxed): ?DisplayedPrice
    {
        return $this->priceDisplay->choose($display, $untaxed, $taxed);
    }

    /**
     * A unit price of the product sheet once the answers given in the add-to-cart form are counted (a paid
     * option, an engraving). The theme works nothing out: a module whose field has a price gives, in the
     * `price_with_answers` variable of its view, a closure
     * (float $price, bool $taxed, ?float $chargedPrice): float.
     *
     * @param ?DisplayedPrice $chargedPrice the price charged, when the one asked for is the struck one: a
     *                                      surcharge in percent follows the price charged
     */
    public function priceWithAnswers(FormView $form, ?DisplayedPrice $price, ?DisplayedPrice $chargedPrice = null): ?DisplayedPrice
    {
        foreach ($form->children as $field) {
            $answered = $field->vars['price_with_answers'] ?? null;

            if (null !== $price && $answered instanceof \Closure) {
                $price = new DisplayedPrice($answered($price->amount, $price->display->isTaxed(), $chargedPrice?->amount), $price->display);
            }
        }

        return $price;
    }

    /**
     * @param list<DisplayedPriceTier> $tiers
     *
     * @return list<DisplayedPriceTier>
     */
    public function priceTiersWithAnswers(FormView $form, array $tiers): array
    {
        return array_map(
            fn (DisplayedPriceTier $tier): DisplayedPriceTier => new DisplayedPriceTier($tier->minQuantity, $this->priceWithAnswers($form, $tier->price) ?? $tier->price),
            $tiers,
        );
    }
}
