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

namespace FlexyBundle\Tests\Unit\Twig;

use FlexyBundle\Service\ReferenceUnitPrices;
use FlexyBundle\Twig\QuantityExtension;
use PHPUnit\Framework\TestCase;
use Thelia\Domain\Localization\Service\LangService;

/**
 * `{{ quantity|format_quantity(decimals, unitCode) }}` is the core's: a filter of the same name
 * declared by the theme would replace it on every page, e-mails and PDF included, since Twig keeps
 * the last one registered.
 */
final class FormatQuantityTest extends TestCase
{
    public function testTheThemeLeavesTheFilterToTheCore(): void
    {
        $extension = new QuantityExtension(new ReferenceUnitPrices(), self::createStub(LangService::class));

        self::assertSame([], $extension->getFilters());
        self::assertSame(['reference_unit_price', 'component_quantity', 'line_quantities'], array_map(static fn ($function): string => $function->getName(), $extension->getFunctions()));
    }
}
