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

use PHPUnit\Framework\TestCase;

/**
 * A number field without a `max` (a sale element sold without a stock limit) is sized by the browser from its content,
 * far wider than the stepper has room for: the field of the stepper must be allowed to shrink, with a width of its own,
 * or it squeezes the add to cart button beside it.
 */
final class ButtonQuantityFieldStyleTest extends TestCase
{
    public function testTheQuantityFieldHasAWidthOfItsOwnAndMayShrink(): void
    {
        $css = (string) file_get_contents(\dirname(__DIR__, 2).'/components/Molecules/Button/Base.css');

        self::assertSame(1, preg_match('/^\.ButtonQuantity input \{(?<rule>.*?)^\}/ms', $css, $match), 'the rule of the field is there');
        self::assertMatchesRegularExpression('/^\s*min-width:\s*0;/m', $match['rule']);
        self::assertMatchesRegularExpression('/^\s*width:\s*[1-9][\d.]*rem;/m', $match['rule']);
    }
}
