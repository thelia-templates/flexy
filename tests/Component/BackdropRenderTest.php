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

/** The veil behind the panels that cover the page, and the drawer that uses it. */
final class BackdropRenderTest extends KernelTestCase
{
    private function render(string $component, array $props = []): string
    {
        /** @var ComponentRendererInterface $renderer */
        $renderer = self::getContainer()->get('ux.twig_component.component_renderer');

        return $renderer->createAndRender($component, $props);
    }

    public function testTheVeilIsHiddenFromAssistiveTechnologies(): void
    {
        self::assertMatchesRegularExpression(
            '/<div\s+aria-hidden="true"\s+class="Backdrop"/',
            $this->render('Atoms:Backdrop:Base'),
        );
    }

    public function testTheVeilIsShownWhenOpen(): void
    {
        self::assertStringContainsString('class="Backdrop is-open"', $this->render('Atoms:Backdrop:Base', ['open' => true]));
    }

    public function testTheVeilKeepsTheClassesAndAttributesOfItsHost(): void
    {
        $html = $this->render('Atoms:Backdrop:Base', ['class' => 'Host-overlay', 'data-action' => 'click->host#close']);

        self::assertStringContainsString('class="Backdrop Host-overlay"', $html);
        self::assertStringContainsString('data-action="click-&gt;host#close"', $html);
    }

    public function testTheDrawerClosesOnItsVeil(): void
    {
        self::assertMatchesRegularExpression(
            '/<div\s+aria-hidden="true"\s+class="Backdrop MobileDrawer-overlay"\s+data-action="click-&gt;Molecules--MobileDrawer--base#close"/',
            $this->render('Molecules:MobileDrawer:Base'),
        );
    }
}
