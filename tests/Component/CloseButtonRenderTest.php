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

/** The cross shared by the modal and the drawer, and what each host passes on to it. */
final class CloseButtonRenderTest extends KernelTestCase
{
    private function button(string $component, array $props = []): string
    {
        /** @var ComponentRendererInterface $renderer */
        $renderer = self::getContainer()->get('ux.twig_component.component_renderer');

        preg_match('/<button[^>]*class="CloseButton[^>]*>/', $renderer->createAndRender($component, $props), $button);

        self::assertNotEmpty($button, 'the close button is rendered');

        return $button[0];
    }

    public function testTheCrossIsAPlainButtonNamedClose(): void
    {
        $button = $this->button('Atoms:CloseButton:Base');

        self::assertStringContainsString('type="button"', $button);
        self::assertStringContainsString('aria-label="Close"', $button);
    }

    public function testTheCrossCanBeNamedAfterWhatItCloses(): void
    {
        self::assertStringContainsString('aria-label="Close the filters"', $this->button('Atoms:CloseButton:Base', ['label' => 'Close the filters']));
    }

    public function testAHostNameReplacesTheDefaultOne(): void
    {
        $button = $this->button('Atoms:CloseButton:Base', ['aria-label' => 'Close the cart']);

        self::assertSame(1, substr_count($button, 'aria-label='));
        self::assertStringContainsString('aria-label="Close the cart"', $button);
    }

    public function testTheCrossOfAPanelThatScrollsSitsInItsBar(): void
    {
        /** @var ComponentRendererInterface $renderer */
        $renderer = self::getContainer()->get('ux.twig_component.component_renderer');

        foreach ([
            'Molecules:Modal:Base' => ['id' => 'confirmDelete'],
            'Molecules:MobileDrawer:Base' => [],
        ] as $component => $props) {
            self::assertMatchesRegularExpression(
                '/<div class="CloseBar[^"]*">\s*<button[^>]*class="CloseButton /',
                $renderer->createAndRender($component, $props),
                $component,
            );
        }
    }

    public function testTheDrawerBarKeepsTheClassOfTheFormerHeader(): void
    {
        /** @var ComponentRendererInterface $renderer */
        $renderer = self::getContainer()->get('ux.twig_component.component_renderer');

        self::assertStringContainsString('<div class="CloseBar MobileDrawer-header">', $renderer->createAndRender('Molecules:MobileDrawer:Base'));
    }

    public function testTheModalCrossKeepsItsClassTheFocusAndTheAction(): void
    {
        $button = $this->button('Molecules:Modal:Base', ['id' => 'confirmDelete']);

        self::assertStringContainsString('class="CloseButton Modal-close"', $button);
        self::assertMatchesRegularExpression('/\sautofocus[\s>]/', $button);
        self::assertStringContainsString('data-action="click-&gt;Molecules--Modal--base#close"', $button);
    }

    public function testTheDrawerCrossKeepsItsClassAndTheAction(): void
    {
        $button = $this->button('Molecules:MobileDrawer:Base');

        self::assertStringContainsString('class="CloseButton MobileDrawer-close"', $button);
        self::assertStringContainsString('data-action="click-&gt;Molecules--MobileDrawer--base#close"', $button);
    }
}
