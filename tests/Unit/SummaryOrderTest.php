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

namespace FlexyBundle\Tests\Unit;

use FlexyBundle\Components\Organisms\Summary\Order;
use PHPUnit\Framework\TestCase;

final class SummaryOrderTest extends TestCase
{
    public function testAChildThemeStillReadsTheGoodsOfTheOrderUntaxed(): void
    {
        $summary = (new \ReflectionClass(Order::class))->newInstanceWithoutConstructor();
        $summary->order = ['totalGoodsWithoutTaxes' => '42.5'];

        self::assertSame(42.5, $summary->getGoodsUntaxedTotal());
    }
}
