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

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\UX\TwigComponent\ComponentRendererInterface;

/**
 * The required star was bare text in the label: no selector could reach it, and a child theme
 * had to copy the field to restyle one character. It now sits in a tag of its own, hidden from
 * screen readers, which already announce the `required` attribute of the field.
 */
final class RequiredMarkRenderTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{string, string, array<string, mixed>}>
     */
    public static function fields(): iterable
    {
        yield 'text field' => ['Fields:Input:Base', 'Input-required', ['name' => 'email']];
        yield 'password field' => ['Fields:Input:Password', 'Input-required', ['name' => 'password']];
        yield 'text area' => ['Fields:TextArea:Base', 'TextArea-required', ['name' => 'message']];
        yield 'select' => ['Fields:Select:Base', 'Select-required', ['id' => 'country', 'choices' => [['value' => '1', 'label' => 'A']]]];
        yield 'checkbox' => ['Fields:Checkbox:Base', 'Checkbox-required', ['id' => 'terms']];
    }

    /**
     * @param array<string, mixed> $props
     */
    #[DataProvider('fields')]
    public function testARequiredFieldPutsItsStarInATag(string $component, string $class, array $props): void
    {
        $html = $this->render($component, $props + ['label' => 'Label', 'required' => true]);

        self::assertStringContainsString('Label <span class="'.$class.'" aria-hidden="true">*</span>', $html);
    }

    /**
     * @param array<string, mixed> $props
     */
    #[DataProvider('fields')]
    public function testAnOptionalFieldHasNoStar(string $component, string $class, array $props): void
    {
        $html = $this->render($component, $props + ['label' => 'Label']);

        self::assertStringContainsString('Label', $html);
        self::assertStringNotContainsString($class, $html);
    }

    /**
     * @param array<string, mixed> $props
     */
    private function render(string $component, array $props): string
    {
        /** @var ComponentRendererInterface $renderer */
        $renderer = self::getContainer()->get('ux.twig_component.component_renderer');

        return $renderer->createAndRender($component, $props);
    }
}
