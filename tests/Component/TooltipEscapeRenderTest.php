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

namespace FlexyBundle\Tests\Component;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\UX\TwigComponent\ComponentRendererInterface;

/**
 * Escape closes an open tooltip (WCAG 1.4.13). Listened for on the wrapper alone, it only worked
 * while the keyboard focus was inside the component: a tooltip opened with the mouse on a trigger
 * that cannot take the focus (a tag, or a button in Safari) kept the focus on the page, and the
 * bubble stayed open. The tooltip listens on the document too.
 */
final class TooltipEscapeRenderTest extends KernelTestCase
{
    public function testEscapeIsListenedForOnTheWrapperAndOnTheDocument(): void
    {
        /** @var ComponentRendererInterface $renderer */
        $renderer = self::getContainer()->get('ux.twig_component.component_renderer');
        $html = $renderer->createAndRender('Molecules:Tooltip:Base', ['tooltip' => 'Delivered in two days']);

        self::assertMatchesRegularExpression('/data-action="[^"]*keydown\.esc-(>|&gt;)Molecules--Tooltip--base#close/', $html);
        self::assertMatchesRegularExpression('/data-action="[^"]*keydown\.esc@document-(>|&gt;)Molecules--Tooltip--base#close/', $html);
    }
}
