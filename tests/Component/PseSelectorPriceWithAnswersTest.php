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
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\UX\TwigComponent\ComponentRendererInterface;

/** The price of the sheet counts what a field added by a module charges for its answer. */
final class PseSelectorPriceWithAnswersTest extends KernelTestCase
{
    public function testThePriceOfAnAnswerIsCountedInThePriceAndInTheStruckOne(): void
    {
        $html = $this->render(static fn (float $price, bool $taxed): float => $price + ($taxed ? 6.0 : 5.0));

        self::assertStringContainsString('€18.00', $html);
        self::assertStringContainsString('€30.00', $html);
        self::assertStringNotContainsString('€12.00', $html);
    }

    public function testAShareOfThePriceFollowsTheOneCharged(): void
    {
        $html = $this->render(static fn (float $price, bool $taxed, ?float $chargedPrice = null): float => $price + ($chargedPrice ?? $price) * 0.5);

        self::assertStringContainsString('€18.00', $html);
        self::assertStringContainsString('€30.00', $html);
        self::assertStringNotContainsString('€36.00', $html);
    }

    public function testWithoutAnswerWithAPriceThePriceIsTheOneOfTheProduct(): void
    {
        self::assertStringContainsString('€12.00', $this->render(null));
    }

    private function render(?\Closure $priceWithAnswers): string
    {
        /** @var FormFactoryInterface $forms */
        $forms = self::getContainer()->get('form.factory');
        $form = $forms->createNamedBuilder('cart_add', FormType::class, null, ['csrf_protection' => false]);

        foreach (['product', 'product_sale_elements_id', 'append', 'newness', 'quantity', 'engraving'] as $field) {
            $form->add($field, HiddenType::class);
        }

        $view = $form->getForm()->createView();

        if (null !== $priceWithAnswers) {
            $view['engraving']->vars['price_with_answers'] = $priceWithAnswers;
        }

        self::getContainer()->get('twig')->addGlobal('lang_code', 'en');

        /** @var ComponentRendererInterface $renderer */
        $renderer = self::getContainer()->get('ux.twig_component.component_renderer');

        return $renderer->createAndRender('Organisms:PseSelector:Base', [
            'form' => $view,
            'currentPse' => [
                'id' => 7,
                'isPromo' => true,
                'untaxedPrice' => 20.0,
                'price' => 24.0,
                'promoUntaxedPrice' => 10.0,
                'promoPrice' => 12.0,
            ],
            'stockManaged' => false,
        ]);
    }
}
