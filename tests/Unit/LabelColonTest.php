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
use Symfony\Component\Finder\Finder;

/**
 * A colon takes a space before it in French and none in English: a template prints it with
 * the `label_colon` message, never as a character of its own.
 */
final class LabelColonTest extends TestCase
{
    public function testNoTemplateWritesTheColonOfALabelItself(): void
    {
        $theme = \dirname(__DIR__, 2);
        $written = [];

        foreach ((new Finder())->files()->in($theme)->exclude(['tests', 'vendor', 'node_modules', 'var'])->name('*.html.twig') as $file) {
            foreach (explode("\n", $file->getContents()) as $number => $line) {
                if (preg_match('/\}\}(<\/\w+>)? ?:(?=[ <])|\'\s?: \' ?(~|\}\})/u', $line)) {
                    $written[] = $file->getRelativePathname().':'.($number + 1);
                }
            }
        }

        self::assertSame([], $written);
    }
}
