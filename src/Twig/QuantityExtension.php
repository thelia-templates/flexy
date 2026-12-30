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

use FlexyBundle\DTO\QuantityRuleDTO;
use FlexyBundle\Service\ReferenceUnitPrices;
use Thelia\Domain\Catalog\Quantity\LineQuantityFormatter;
use Thelia\Domain\Catalog\Quantity\QuantityFormatter;
use Thelia\Domain\Catalog\Quantity\QuantityScale;
use Thelia\Domain\Catalog\Quantity\UnitCode;
use Thelia\Domain\Localization\Service\LangService;
use Thelia\Domain\OrderApproval\DTO\OrderApprovalLineView;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * The price per unit of reference of a quantity, in the language of the session: the Twig
 * global `lang_code` is assigned by the page parser only, and a component re-rendered on its
 * own has none. `format_quantity` is the core's: the two other functions are for the quantities
 * that do not come with their decimals.
 */
final class QuantityExtension extends AbstractExtension
{
    public function __construct(
        private readonly ReferenceUnitPrices $referenceUnitPrices,
        private readonly LangService $langService,
        private readonly QuantityFormatter $quantityFormatter = new QuantityFormatter(),
        private readonly LineQuantityFormatter $lineQuantityFormatter = new LineQuantityFormatter(),
    ) {
    }

    public function getFunctions(): array
    {
        return [
            // {{ reference_unit_price(displayedPrice, quantityRule) }}: {price, per} or null.
            new TwigFunction('reference_unit_price', fn (float|int|string|null $displayedPrice, ?QuantityRuleDTO $rule): ?array => $this->referenceUnitPrices->of(
                is_numeric($displayedPrice) ? (float) $displayedPrice : null,
                $rule,
                $this->langService->getLocale(),
            )),
            // {{ component_quantity(component.quantity, component.decimals, component.unitCode) }}: what a bundle holds.
            new TwigFunction('component_quantity', $this->componentQuantity(...)),
            // {% set quantities = line_quantities(approval.lines) %}: lines that name their sale element only.
            new TwigFunction('line_quantities', $this->lineQuantities(...)),
        ];
    }

    /**
     * A quantity written with fewer decimals than it holds would be rounded.
     */
    public function componentQuantity(float|int|string $quantity, ?int $decimals = null, ?string $unitCode = null): string
    {
        $written = rtrim(number_format((float) $quantity, QuantityScale::MAXIMUM_DECIMALS, '.', ''), '0');

        return $this->quantityFormatter->format(
            (float) $quantity,
            max(\strlen($written) - 1 - (int) strpos($written, '.'), (int) $decimals),
            UnitCode::tryFrom((string) $unitCode),
            $this->langService->getLocale(),
        );
    }

    /**
     * Written by the core, as the e-mail of an order to approve writes them.
     *
     * @param iterable<OrderApprovalLineView|array<string, mixed>> $lines
     *
     * @return array<int, string> by line id
     */
    public function lineQuantities(iterable $lines): array
    {
        $lines = array_map(static fn (object|array $line): array => (array) $line, [...$lines]);
        $saleElements = $this->lineQuantityFormatter->saleElementsOf(array_column($lines, 'productSaleElementsId'));
        $quantities = [];

        foreach ($lines as $line) {
            $quantities[(int) $line['id']] = $this->lineQuantityFormatter->format(
                (float) $line['quantity'],
                $saleElements[(int) $line['productSaleElementsId']] ?? null,
                (string) $this->langService->getLocale(),
            );
        }

        return $quantities;
    }
}
