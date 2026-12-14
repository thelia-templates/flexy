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

use FlexyBundle\Form\CustomerInformationsForm;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\FormInterface;
use Thelia\Core\Form\TheliaFormFactory;
use Thelia\Test\IntegrationTestCase;

/**
 * The second step of the registration does not demand a mobile phone, as the address form of the core:
 * a visitor who only has a landline can create an account.
 */
final class CustomerInformationsCellphoneTest extends IntegrationTestCase
{
    public function testTheMobilePhoneIsNotRequired(): void
    {
        $cellphone = $this->informationsForm()->get('cellphone');

        self::assertFalse($cellphone->getConfig()->getRequired());
    }

    public function testAnEmptyMobilePhoneIsNotAViolation(): void
    {
        $form = $this->informationsForm();
        $form->submit(['phone' => '0102030405', 'cellphone' => '']);

        self::assertCount(0, $form->get('cellphone')->getErrors(true));
        self::assertNull($form->get('cellphone')->getData());
    }

    private function informationsForm(): FormInterface
    {
        return $this->getService(TheliaFormFactory::class)
            ->createForm(CustomerInformationsForm::class, FormType::class, [], ['csrf_protection' => false])
            ->getForm();
    }
}
