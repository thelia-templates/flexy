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

namespace FlexyBundle\Tests\Integration;

use FlexyBundle\Form\CustomerRegisterForm;
use FlexyBundle\Form\GuestAccountCreationForm;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\FormInterface;
use Symfony\UX\TwigComponent\ComponentRendererInterface;
use Thelia\Core\Form\TheliaFormFactory;
use Thelia\Test\IntegrationTestCase;

/**
 * The registration and the guest account creation hold a password to the rule of the core,
 * and the criteria shown under the field ask for the length the server asks for.
 */
final class CustomerPasswordRuleTest extends IntegrationTestCase
{
    /**
     * @return iterable<string, array{string, int}>
     */
    public static function passwords(): iterable
    {
        yield 'four characters' => ['abcd', 4];
        yield 'strong enough for a score, not for the rule' => ['correcthorsebatterystaple', 3];
        yield 'every criterion, accented letters' => ['Sécurisé-2026', 0];
    }

    #[DataProvider('passwords')]
    public function testTheRegistrationAppliesTheRule(string $password, int $unmet): void
    {
        $form = $this->form(CustomerRegisterForm::class);
        $form->submit(['password' => $password]);

        self::assertCount($unmet, $form->get('password')->getErrors());
    }

    #[DataProvider('passwords')]
    public function testTheGuestAccountCreationAppliesTheRule(string $password, int $unmet): void
    {
        $form = $this->form(GuestAccountCreationForm::class);
        $form->submit(['password' => ['first' => $password, 'second' => $password]]);

        self::assertCount($unmet, $form->get('password')->get('first')->getErrors());
    }

    public function testBothFormsAskTheFieldToListTheCriteriaWithTheLengthOfTheShop(): void
    {
        foreach ([
            $this->form(CustomerRegisterForm::class)->get('password'),
            $this->form(GuestAccountCreationForm::class)->get('password')->get('first'),
        ] as $field) {
            $attributes = $field->getConfig()->getOption('attr');

            self::assertTrue($attributes['password_control']);
            self::assertSame(12, $attributes['password_minimum_length']);
        }
    }

    public function testTheCriteriaListShowsTheLengthItIsGiven(): void
    {
        /** @var ComponentRendererInterface $renderer */
        $renderer = self::getContainer()->get('ux.twig_component.component_renderer');

        $html = $renderer->createAndRender('Fields:Input:Password', ['name' => 'password', 'showCriteria' => true, 'minLength' => 16]);

        self::assertStringContainsString('at least 16 characters', $html);
        self::assertStringContainsString('min-length-value="16"', $html);
    }

    /**
     * @param class-string $formClass
     */
    private function form(string $formClass): FormInterface
    {
        return $this->getService(TheliaFormFactory::class)
            ->createForm($formClass, FormType::class, [], ['csrf_protection' => false])
            ->getForm();
    }
}
