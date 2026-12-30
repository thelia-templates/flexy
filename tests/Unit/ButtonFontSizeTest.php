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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The size of a button is a step of the type scale: read from anywhere else, `--font-size-button-*` changes the
 * typography utilities and leaves the buttons as they were.
 */
final class ButtonFontSizeTest extends TestCase
{
    #[DataProvider('sizes')]
    public function testAButtonReadsItsStepOfTheTypeScale(string $token, string $variable): void
    {
        $themeRoot = \dirname(__DIR__, 2);
        $button = (string) file_get_contents($themeRoot.'/components/Molecules/Button/Base.css');
        $scale = (string) file_get_contents($themeRoot.'/assets/styles/variables.css');

        self::assertMatchesRegularExpression('/^\s*'.preg_quote($token, '/').':\s*var\('.preg_quote($variable, '/').'\);/m', $button);
        self::assertMatchesRegularExpression('/^\s*'.preg_quote($variable, '/').':\s*[\d.]+rem;/m', $scale);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function sizes(): iterable
    {
        yield 'medium' => ['--button-font-size', '--font-size-button-m'];
        yield 'large' => ['--button-font-size--large', '--font-size-button-l'];
        yield 'small' => ['--button-font-size--small', '--font-size-button-s'];
    }
}
