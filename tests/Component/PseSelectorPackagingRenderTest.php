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

use FlexyBundle\DTO\QuantityRuleDTO;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\UX\TwigComponent\ComponentRendererInterface;

final class PseSelectorPackagingRenderTest extends KernelTestCase
{
    public function testTheMaximumOfTheRuleBoundsTheStepperWithoutAnyStockToCount(): void
    {
        $crawler = $this->render([
            'quantityRule' => QuantityRuleDTO::fromArray(['maxQuantity' => 10]),
            'currentPse' => ['id' => 7, 'quantity' => 0, 'isPromo' => false, 'price' => 10.0, 'promoPrice' => 10.0],
            'stockManaged' => false,
            'remainingStock' => 10,
        ], quantity: '1');

        self::assertSame('10', $crawler->filter('input[name="thelia_cart_add[quantity]"]')->attr('max'));
    }

    public function testCartonsAreTypedAndTheFormReceivesTheUnitsTheyHold(): void
    {
        $crawler = $this->render([
            'quantityRule' => QuantityRuleDTO::fromArray(['quantityStep' => 12, 'packagingQuantity' => 12, 'packagingCode' => 'carton', 'packagingLabel' => 'carton']),
            'enteredPackages' => 2,
        ], quantity: '24');

        $stepper = $crawler->filter('.PseSelector .ButtonQuantity');
        $typed = $stepper->filter('input[data-molecules--button--quantity-target="input"]');
        $posted = $stepper->filter('input[data-molecules--button--quantity-target="output"]');

        self::assertSame('2', $typed->attr('value'));
        self::assertNull($typed->attr('name'), 'the cartons typed are never posted');
        self::assertSame('1', $typed->attr('min'));
        self::assertSame('1', $stepper->attr('data-molecules--button--quantity-step-value'));
        self::assertSame('thelia_cart_add[quantity]', $posted->attr('name'));
        self::assertSame('hidden', $posted->attr('type'));
        self::assertSame('24', $posted->attr('value'));
        self::assertSame('12', $stepper->attr('data-molecules--button--quantity-packaging-value'));
        self::assertSame('carton', trim($stepper->filter('.ButtonQuantity__unit')->text()));
        self::assertStringContainsString('2 × carton = 24', $crawler->filter('.PseSelector-packaging')->text());
        self::assertCount(0, $crawler->filter('select[name="thelia_cart_add[quantity]"]'));
    }

    public function testTheLargestNumberOfCartonsIsTheLastOneTheStockLeftFills(): void
    {
        $crawler = $this->render([
            'quantityRule' => QuantityRuleDTO::fromArray(['quantityStep' => 12, 'packagingQuantity' => 12]),
            'enteredPackages' => 1,
            'remainingStock' => 40,
        ], quantity: '12');

        self::assertSame('3', $crawler->filter('input[data-molecules--button--quantity-target="input"]')->attr('max'));
    }

    public function testWhenNoCartonCanBeTypedTheSizeOfACartonIsShown(): void
    {
        $crawler = $this->render([
            'quantityRule' => QuantityRuleDTO::fromArray(['packagingQuantity' => 10, 'packagingLabel' => 'carton']),
        ], quantity: '1');

        self::assertSame('thelia_cart_add[quantity]', $crawler->filter('input[data-molecules--button--quantity-target="input"]')->attr('name'));
        self::assertStringContainsString('1 carton = 10', $crawler->filter('.PseSelector-packaging')->text());
    }

    public function testARefusedQuantityComesWithTheOneTheCartWouldTakeInOneClick(): void
    {
        $crawler = $this->render(['quantityRule' => QuantityRuleDTO::fromArray(['minQuantity' => 12]), 'suggestedQuantity' => 12.0], quantity: '5', error: 'The smallest quantity you can order is 12.');

        $button = $crawler->filter('[role="alert"] .SnackBar-button button');

        self::assertCount(1, $button);
        self::assertSame('Add 12', trim($button->text()));
        self::assertSame('button', $button->attr('type'));
        self::assertSame('live#action', $button->attr('data-action'));
        self::assertSame('addSuggestedQuantity', $button->attr('data-live-action-param'));
        self::assertSame('12', $button->attr('data-live-quantity-param'));
        self::assertCount(0, $crawler->filter('[role="alert"]')->reduce(static fn (Crawler $alert): bool => null !== $alert->attr('button:data-action')));
    }

    public function testARefusalWithoutSuggestionHasNoButton(): void
    {
        $crawler = $this->render(['quantityRule' => QuantityRuleDTO::fromArray(['minQuantity' => 12])], quantity: '5', error: 'The smallest quantity you can order is 12.');

        self::assertCount(0, $crawler->filter('[role="alert"] .SnackBar-button'));
    }

    public function testAQuantityRaisedByTheCartIsTold(): void
    {
        $crawler = $this->render(['quantityNotice' => 'The quantity was raised to 18.'], quantity: '1');

        self::assertSame('The quantity was raised to 18.', trim($crawler->filter('.PseSelector-notice[role="status"]')->text()));
    }

    /**
     * @param array<string, mixed> $props
     */
    private function render(array $props, string $quantity, ?string $error = null): Crawler
    {
        $builder = self::getContainer()->get(FormFactoryInterface::class)
            ->createNamedBuilder('thelia_cart_add', FormType::class, ['quantity' => $quantity], ['csrf_protection' => false]);

        foreach (['product', 'product_sale_elements_id', 'quantity', 'append', 'newness'] as $field) {
            $builder->add($field, TextType::class);
        }

        $form = $builder->getForm();

        if (null !== $error) {
            $form->get('quantity')->addError(new FormError($error));
        }

        self::getContainer()->get('twig')->addGlobal('lang_code', 'en');

        /** @var ComponentRendererInterface $renderer */
        $renderer = self::getContainer()->get('ux.twig_component.component_renderer');

        return new Crawler($renderer->createAndRender('Organisms:PseSelector:Base', [
            'form' => $form->createView(),
            'currentPse' => ['id' => 7, 'quantity' => 20, 'availableQuantity' => 20, 'isPromo' => false, 'price' => 10.0, 'promoPrice' => 10.0],
            'stockManaged' => true,
            'remainingStock' => 20.0,
            ...$props,
        ]));
    }
}
