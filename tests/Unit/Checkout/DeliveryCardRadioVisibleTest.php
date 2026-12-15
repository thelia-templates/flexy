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

namespace FlexyBundle\Tests\Unit\Checkout;

use PHPUnit\Framework\TestCase;

/**
 * The round button of a delivery card is what a keyboard user focuses to pick the carrier: at no width is it
 * taken out of the page, a hidden element cannot be focused.
 */
final class DeliveryCardRadioVisibleTest extends TestCase
{
    public function testTheRoundButtonIsNeitherHiddenNorCollapsedAtAnyWidth(): void
    {
        $css = (string) file_get_contents(\dirname(__DIR__, 3).'/components/Organisms/DeliveryMode/Base.css');

        self::assertNotSame('', $css);
        self::assertStringContainsString('.RadioButton {', $css);
        self::assertDoesNotMatchRegularExpression('/visibility\s*:\s*hidden/', $css);
        self::assertDoesNotMatchRegularExpression('/max-width\s*:\s*0\s*;/', $css);
    }
}
