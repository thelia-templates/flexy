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
 * The HeaderHighlights module renders its band with semantic classes only and leaves the styling to the theme: a theme
 * that styles none of them prints the photo in a corner and every text twice, the desktop and the mobile copy.
 */
final class HeaderHighlightsStyleTest extends TestCase
{
    private const string STYLESHEET = '/components/Organisms/HeaderHighlights/Base.css';

    /**
     * @return iterable<string, array{string}>
     */
    public static function classesOfTheModule(): iterable
    {
        foreach (['Hero', 'Hero--split', 'Hero-item', 'Hero-item--lead', 'Hero-image', 'Hero-contain', 'Hero-title', 'Hero-desc', 'Hero-desktop', 'Hero-mobile'] as $class) {
            yield $class => [$class];
        }
    }

    #[DataProvider('classesOfTheModule')]
    public function testEveryClassOfTheModuleIsStyled(string $class): void
    {
        self::assertMatchesRegularExpression('/\.'.preg_quote($class, '/').'\b/', $this->stylesheet());
    }

    public function testOneCopyOfTheWordingIsHiddenAtEachWidth(): void
    {
        $css = $this->stylesheet();

        self::assertMatchesRegularExpression('/\.Hero-mobile\s*\{\s*display:\s*none;/', $css);
        self::assertMatchesRegularExpression('/\.Hero-desktop\s*\{\s*display:\s*none;/', $css);
    }

    public function testTheStylesheetIsPartOfTheBuild(): void
    {
        $app = (string) file_get_contents(\dirname(__DIR__, 2).'/assets/styles/app.css');

        self::assertStringContainsString('components/Organisms/HeaderHighlights/Base.css', $app);
    }

    private function stylesheet(): string
    {
        $path = \dirname(__DIR__, 2).self::STYLESHEET;
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }
}
