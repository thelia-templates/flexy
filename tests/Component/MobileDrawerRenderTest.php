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
 * The drawer panel as the server renders it: plain content, never a dialog nor inert, since the
 * same markup is inline content past its breakpoint. The controller makes it a modal dialog
 * while it is open as a bottom sheet, from the name it is given here.
 */
final class MobileDrawerRenderTest extends KernelTestCase
{
    private function panel(array $props = []): string
    {
        /** @var ComponentRendererInterface $renderer */
        $renderer = self::getContainer()->get('ux.twig_component.component_renderer');

        preg_match('/<div[^>]*data-Molecules--MobileDrawer--base-target="drawer"[^>]*>/i', $renderer->createAndRender('Molecules:MobileDrawer:Base', $props), $panel);

        self::assertNotEmpty($panel, 'the drawer renders its panel');

        return $panel[0];
    }

    public function testThePanelIsNeitherInertNorADialogAsRendered(): void
    {
        $panel = $this->panel(['label' => 'Filters']);

        self::assertDoesNotMatchRegularExpression('/\sinert[\s>=]/', $panel);
        self::assertStringNotContainsString('role=', $panel);
        self::assertStringNotContainsString('aria-modal', $panel);
    }

    public function testThePanelLocksThePageWhileItCoversIt(): void
    {
        self::assertMatchesRegularExpression('/\sdata-page-lock[\s>]/', $this->panel());
    }

    public function testThePanelCarriesTheNameItIsGivenForTheController(): void
    {
        self::assertStringContainsString('data-drawer-label="Filters"', $this->panel(['label' => 'Filters']));
    }

    public function testATitleToPointAtWinsOverALabel(): void
    {
        $panel = $this->panel(['label' => 'Filters', 'labelledby' => 'filtersTitle']);

        self::assertStringContainsString('data-drawer-labelledby="filtersTitle"', $panel);
        self::assertStringNotContainsString('data-drawer-label=', $panel);
    }

    public function testAPanelGivenNoNameCarriesNone(): void
    {
        self::assertStringNotContainsString('data-drawer-label', $this->panel());
    }
}
