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

use Symfony\UX\TwigComponent\ComponentRendererInterface;
use Thelia\Model\ConfigQuery;
use Thelia\Model\ConsentQuery;
use Thelia\Model\ModuleQuery;
use Thelia\Module\BaseModule;
use Thelia\Test\IntegrationTestCase;

/**
 * The reassurance of the product sheet says what the shop has set up, and nothing else: no return
 * delay on a shop that takes no return, no payment method it does not offer, no link to nowhere.
 * Runs on an installed shop (bin/test-prepare).
 */
final class ShopReassuranceTest extends IntegrationTestCase
{
    public function testAShopThatTakesNoReturnPromisesNone(): void
    {
        ConfigQuery::write('order_return_enabled', '0');

        $html = $this->sheet();

        self::assertStringNotContainsString('Return', $html);
        self::assertStringNotContainsString('refund', strtolower($html));
    }

    public function testTheReturnDelayIsTheOneOfTheShop(): void
    {
        ConfigQuery::write('order_return_enabled', '1');
        ConfigQuery::write('order_return_window_days', '21');

        self::assertStringContainsString('for 21 days', $this->sheet());
        self::assertStringNotContainsString('21 days', $this->sheet(virtual: true));
    }

    public function testOnlyTheActivePaymentMethodsAreNamed(): void
    {
        $html = $this->sheet();
        self::assertStringContainsString('Cheque', $html);
        self::assertStringNotContainsString('Paypal', $html);
        self::assertStringNotContainsString('Free order', $html);

        foreach (ModuleQuery::create()->filterByType(BaseModule::PAYMENT_MODULE_TYPE)->find() as $module) {
            $module->setActivate(BaseModule::IS_NOT_ACTIVATED)->save();
        }

        self::assertStringNotContainsString('Cheque', $this->sheet());
    }

    public function testTheConditionsAreLinkedOnlyWhenAContentHoldsThem(): void
    {
        ConfigQuery::write('terms_conditions_content_id', '');
        $consent = ConsentQuery::create()->findOneByCode('terms_and_conditions');
        $consent?->setContentId(null)->save();

        self::assertStringNotContainsString('<a ', $this->sheet());

        $factory = $this->createFixtureFactory();
        $content = $factory->content($factory->folder(), ['title' => 'Terms of sale']);
        $consent?->setContentId($content->getId())->save();

        $html = $this->sheet();
        self::assertStringContainsString('See conditions', $html);
        self::assertStringNotContainsString('href="#"', $html);
    }

    private function sheet(bool $virtual = false): string
    {
        static::getContainer()->get('twig')->addGlobal('lang_code', 'en');
        $renderer = static::getContainer()->get('ux.twig_component.component_renderer');
        \assert($renderer instanceof ComponentRendererInterface);

        return $renderer->createAndRender('Layouts:ShopReassurance:Base', ['virtual' => $virtual]);
    }
}
