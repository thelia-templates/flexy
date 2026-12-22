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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\UX\TwigComponent\ComponentRendererInterface;
use Thelia\Core\HttpFoundation\Session\Session;

/**
 * The add-to-cart confirmation as the server renders it: a dialog never rendered open, a live
 * region present from the start, and the value that tells the controller to open it.
 */
final class AddToCartToastRenderTest extends KernelTestCase
{
    private function render(array $props = []): string
    {
        /** @var ComponentRendererInterface $renderer */
        $renderer = self::getContainer()->get('ux.twig_component.component_renderer');

        // The links and the visual of the card are built from the current request and its session.
        $request = Request::create('https://localhost/');
        $request->setSession(new Session(new MockArraySessionStorage()));
        $requestStack = self::getContainer()->get('request_stack');
        $requestStack->push($request);

        try {
            // Rendered outside a template: a live component then needs an id of its own.
            return $renderer->createAndRender('Organisms:AddToCartToast:Base', ['id' => 'add-to-cart-toast', ...$props]);
        } finally {
            $requestStack->pop();
        }
    }

    private function dialog(string $html): string
    {
        preg_match('/<dialog[^>]*>/', $html, $dialog);

        self::assertNotEmpty($dialog, 'the confirmation renders its dialog');

        return $dialog[0];
    }

    public function testNothingAddedLeavesTheConfirmationClosed(): void
    {
        $html = $this->render();

        self::assertStringContainsStringIgnoringCase('data-Organisms--AddToCartToast--base-open-value="false"', $html);
        self::assertDoesNotMatchRegularExpression('/\sopen[\s>=]/', $this->dialog($html));
    }

    public function testAnAddedProductAsksTheControllerToOpenIt(): void
    {
        $html = $this->render(['pseId' => 12, 'title' => 'Chair']);

        self::assertStringContainsStringIgnoringCase('data-Organisms--AddToCartToast--base-open-value="true"', $html);
        self::assertDoesNotMatchRegularExpression('/\sopen[\s>=]/', $this->dialog($html), 'the server never renders the dialog open');
    }

    public function testTheDialogIsNamedByItsMessageAndIsNotTheLiveRegion(): void
    {
        $html = $this->render(['pseId' => 12, 'title' => 'Chair']);
        $dialog = $this->dialog($html);

        self::assertStringContainsString('aria-labelledby="AddToCartToast-message"', $dialog);
        self::assertStringNotContainsString('role=', $dialog);
        self::assertMatchesRegularExpression('/<p[^>]*id="AddToCartToast-message"/', $html);
    }

    public function testTheLiveRegionIsThereFromTheStartAndLeftAloneByTheRenders(): void
    {
        self::assertMatchesRegularExpression(
            '/<span class="sr-only" role="status" aria-live="polite" data-live-ignore/',
            $this->render(),
        );
    }
}
