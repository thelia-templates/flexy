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

namespace FlexyBundle\Tests\Component\Checkout;

use PHPUnit\Framework\Attributes\DataProvider;
use Thelia\Test\IntegrationTestCase;
use Twig\Environment;

/**
 * The button that leaves a step says where the click leads, and only the one that places the order speaks of paying.
 */
final class NextStepLabelTest extends IntegrationTestCase
{
    /**
     * @param list<string> $steps
     */
    #[DataProvider('steps')]
    public function testTheLabelNamesTheStepTheClickLeadsTo(array $steps, string $current, string $expected): void
    {
        $label = $this->getService(Environment::class)
            ->createTemplate("{% import '@theme_flexy/checkout-next-label.html.twig' as next_label %}{{ next_label.label(steps, current) }}")
            ->render([
                'steps' => array_map(static fn (string $code): array => ['code' => $code, 'text' => $code, 'link' => '/'.$code, 'translate' => 'login' === $code], $steps),
                'current' => $current,
            ]);

        self::assertSame($expected, trim($label));
    }

    /**
     * @return iterable<string, array{list<string>, string, string}>
     */
    public static function steps(): iterable
    {
        yield 'the cart leads to the delivery' => [['cart', 'delivery', 'payment', 'confirmation'], 'cart', 'Continue to delivery'];
        yield 'a visitor signs in first' => [['cart', 'login', 'delivery', 'payment', 'confirmation'], 'cart', 'Continue'];
        yield 'a virtual cart goes straight to the payment' => [['cart', 'payment', 'confirmation'], 'cart', 'Continue to payment'];
        yield 'a step of a module' => [['cart', 'delivery', 'acme_gift', 'payment', 'confirmation'], 'delivery', 'Continue'];
        yield 'the payment places the order' => [['cart', 'delivery', 'payment', 'confirmation'], 'payment', 'Order and pay'];
        yield 'no steps are known' => [[], 'cart', 'Continue'];
    }
}
