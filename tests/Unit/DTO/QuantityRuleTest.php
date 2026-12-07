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

namespace FlexyBundle\Tests\Unit\DTO;

use FlexyBundle\DTO\ProductSaleElementDTO;
use FlexyBundle\DTO\QuantityRuleDTO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Thelia\Domain\Catalog\Quantity\QuantityRule;
use Thelia\Domain\Catalog\Quantity\UnitCode;

/**
 * The rule a sale element is sold by, as the selector reads it: a payload without any rule (a
 * core that predates them) sells one at a time, a lot of six starts at six and moves by six,
 * a weight takes its decimals.
 */
#[CoversClass(QuantityRuleDTO::class)]
#[CoversClass(ProductSaleElementDTO::class)]
final class QuantityRuleTest extends TestCase
{
    public function testAPayloadWithoutARuleSellsOneAtATime(): void
    {
        $rule = QuantityRuleDTO::fromArray(['id' => 3, 'quantity' => 10]);

        self::assertSame(1.0, $rule->smallestQuantity());
        self::assertSame('1', $rule->inputStep());
        self::assertFalse($rule->isSoldByMeasure());
        self::assertFalse($rule->offersAList());
        self::assertSame([1.0, 2.0, 3.0], $rule->validQuantitiesUpTo(3));
    }

    public function testValuesNoShopCouldHaveSavedReadAsTheDefault(): void
    {
        $rule = QuantityRuleDTO::fromArray(['minQuantity' => 0, 'quantityStep' => -2, 'quantityDecimals' => 9, 'unitCode' => '']);

        self::assertSame(1.0, $rule->minQuantity);
        self::assertSame(1.0, $rule->step);
        self::assertSame(3, $rule->decimals);
        self::assertNull($rule->unitCode);
    }

    public function testALotOfSixWithAMinimumOfTwoStartsAtSixAndListsItsMultiples(): void
    {
        $rule = QuantityRuleDTO::fromArray(['minQuantity' => 2, 'quantityStep' => 6, 'quantityDecimals' => 0]);

        self::assertSame(6.0, $rule->smallestQuantity());
        self::assertTrue($rule->offersAList());
        // A stock left of 20 holds three lots, and the list stops at the last one.
        self::assertSame([6.0, 12.0, 18.0], $rule->validQuantitiesUpTo(20));
        self::assertSame(18.0, $rule->largestValidQuantityUpTo(20));
        self::assertNull($rule->largestValidQuantityUpTo(5), 'below the smallest lot nothing can be bought');
        self::assertSame([], $rule->validQuantitiesUpTo(5));
    }

    public function testAnUnboundedListStopsAtItsLength(): void
    {
        $rule = QuantityRuleDTO::fromArray(['quantityStep' => 6]);

        $quantities = $rule->validQuantitiesUpTo(\PHP_INT_MAX);

        self::assertCount(QuantityRuleDTO::LIST_LENGTH, $quantities);
        self::assertSame(6.0 * QuantityRuleDTO::LIST_LENGTH, end($quantities));
    }

    public function testAWeightTakesItsDecimalsWithoutAFloatDrift(): void
    {
        $rule = QuantityRuleDTO::fromArray(['minQuantity' => '0.1', 'quantityStep' => '0.1', 'quantityDecimals' => 1, 'unitCode' => 'kg']);

        self::assertTrue($rule->isSoldByMeasure());
        self::assertFalse($rule->offersAList());
        self::assertSame('0.1', $rule->inputStep());
        self::assertSame([0.1, 0.2, 0.3], $rule->validQuantitiesUpTo(0.3));
        self::assertSame(0.3, $rule->largestValidQuantityUpTo(0.35));
        self::assertSame('1.3', $rule->inputValue(1.25 + 0.05));
        self::assertSame('kg', $rule->unitCode);
    }

    public function testOnlyASaleElementSoldByMeasureShowsItsUnit(): void
    {
        if (!enum_exists(UnitCode::class)) {
            self::markTestSkipped('This core has no units.');
        }

        self::assertSame('kg', QuantityRuleDTO::fromArray(['quantityStep' => 0.25, 'quantityDecimals' => 2, 'unitCode' => 'kg'])->unitSymbol());
        self::assertNull(QuantityRuleDTO::fromArray(['unitQuantity' => 0.75, 'referenceUnitQuantity' => 1, 'unitCode' => 'l'])->unitSymbol(), 'a bottle of 0.75 l sold by the piece counts bottles');
    }

    public function testTheRuleRoundTripsThroughTheArrayALivePropHolds(): void
    {
        $rule = new QuantityRuleDTO(2.0, 0.25, 2, 0.75, 1.0, 'l');

        self::assertEquals($rule, QuantityRuleDTO::fromArray($rule->toArray()));
    }

    /**
     * @return iterable<string, array{float, float, int}>
     */
    public static function rules(): iterable
    {
        yield 'default' => [1, 1, 0];
        yield 'a minimum of two by six' => [2, 6, 0];
        yield 'a minimum of three by two' => [3, 2, 0];
        yield 'a quarter of a kilogram from one and a tenth' => [1.1, 0.25, 2];
        yield 'a gram from a third of a kilogram' => [0.333, 0.001, 3];
    }

    #[DataProvider('rules')]
    public function testTheSmallestQuantityIsTheOneOfTheCore(float $minimum, float $step, int $decimals): void
    {
        if (!class_exists(QuantityRule::class)) {
            self::markTestSkipped('This core has no quantity rules.');
        }

        self::assertSame(
            (new QuantityRule($minimum, $step, $decimals))->smallestQuantity(),
            (new QuantityRuleDTO($minimum, $step, $decimals))->smallestQuantity(),
        );
    }

    public function testASaleElementOfTheFrontApiCarriesItsRuleAndADecimalStock(): void
    {
        $saleElement = ProductSaleElementDTO::fromArray([
            'id' => 12,
            'quantity' => 37.5,
            'minQuantity' => 2,
            'quantityStep' => 6,
            'quantityDecimals' => 0,
            'unitQuantity' => 0.75,
            'referenceUnitQuantity' => 1,
            'unitCode' => 'l',
        ]);

        self::assertSame(37.5, $saleElement->quantity);
        self::assertSame(6.0, $saleElement->quantityRule->smallestQuantity());
        self::assertSame(0.75, $saleElement->quantityRule->unitQuantity);
        self::assertSame('l', $saleElement->quantityRule->unitCode);
        self::assertSame(1.0, (new ProductSaleElementDTO())->quantityRule->smallestQuantity());
    }

    public function testTheMaximumCapsTheQuantitiesOffered(): void
    {
        $rule = QuantityRuleDTO::fromArray(['quantityStep' => 6, 'maxQuantity' => 40]);

        self::assertSame(36.0, $rule->largestQuantity());
        self::assertSame(36.0, $rule->largestValidQuantityUpTo(100));
        self::assertSame(30.0, $rule->largestValidQuantityUpTo(35));
        self::assertSame([6.0, 12.0, 18.0, 24.0, 30.0, 36.0], $rule->validQuantitiesUpTo(\PHP_INT_MAX));
        self::assertNull(QuantityRuleDTO::fromArray([])->largestQuantity());
    }

    public function testOnlyTheConstraintsThatDifferFromOneByOneAreTold(): void
    {
        $plain = QuantityRuleDTO::fromArray([]);
        $lot = QuantityRuleDTO::fromArray(['quantityStep' => 6]);
        $wholesale = QuantityRuleDTO::fromArray(['minQuantity' => 7, 'quantityStep' => 6]);

        self::assertFalse($plain->constrainsTheMinimum());
        self::assertFalse($plain->constrainsTheStep());
        self::assertFalse($lot->constrainsTheMinimum());
        self::assertTrue($lot->constrainsTheStep());
        self::assertTrue($wholesale->constrainsTheMinimum());
        self::assertSame(12.0, $wholesale->smallestQuantity());
    }

    public function testCartonsAreTypedWhenEveryQuantitySoldIsAWholeNumberOfThem(): void
    {
        $rule = QuantityRuleDTO::fromArray(['minQuantity' => 7, 'quantityStep' => 12, 'packagingQuantity' => 12, 'maxQuantity' => 50]);

        self::assertTrue($rule->entersPackages());
        self::assertSame(1, $rule->packagesPerStep());
        self::assertSame(1, $rule->smallestPackages());
        self::assertSame(4, $rule->largestPackagesUpTo(\PHP_INT_MAX));
        self::assertSame(2, $rule->largestPackagesUpTo(30));
        self::assertNull($rule->largestPackagesUpTo(11));
        self::assertSame(24.0, $rule->quantityOfPackages(2));
        self::assertSame(12.0, $rule->initialQuantity());
        self::assertSame(2, $rule->packagesIn(24));
    }

    public function testACartonOfSeveralStepsIsOnlyShownSinceHalfACartonIsSoldToo(): void
    {
        $bySix = QuantityRuleDTO::fromArray(['quantityStep' => 6, 'packagingQuantity' => 12]);
        $byThePiece = QuantityRuleDTO::fromArray(['packagingQuantity' => 12]);

        self::assertTrue($bySix->hasPackaging());
        self::assertFalse($bySix->entersPackages(), '6 and 18 are sold: they are no whole number of cartons');
        self::assertSame(6.0, $bySix->initialQuantity());
        self::assertSame(1, $bySix->packagesIn(12));
        self::assertNull($bySix->packagesIn(18), 'eighteen is a carton and a half');
        self::assertFalse($byThePiece->entersPackages());
    }

    public function testAStepOfSeveralCartonsMovesBySeveralCartons(): void
    {
        $rule = QuantityRuleDTO::fromArray(['quantityStep' => 24, 'packagingQuantity' => 12]);

        self::assertTrue($rule->entersPackages());
        self::assertSame(2, $rule->packagesPerStep());
        self::assertSame(2, $rule->smallestPackages());
        self::assertSame(4, $rule->largestPackagesUpTo(50));
    }

    public function testACartonThatHoldsNoWholeNumberOfStepsIsOnlyShown(): void
    {
        $rule = QuantityRuleDTO::fromArray(['quantityStep' => 4, 'packagingQuantity' => 6]);

        self::assertTrue($rule->hasPackaging());
        self::assertFalse($rule->entersPackages());
        self::assertNull($rule->smallestPackages());
        self::assertSame(4.0, $rule->initialQuantity());
    }

    public function testCartonsSoldByMeasureCountInTheDecimalsOfTheRule(): void
    {
        $rule = QuantityRuleDTO::fromArray(['quantityStep' => 2.5, 'quantityDecimals' => 2, 'packagingQuantity' => 2.5]);

        self::assertTrue($rule->entersPackages());
        self::assertSame(7.5, $rule->quantityOfPackages(3));
        self::assertSame(3, $rule->packagesIn(7.5));
        self::assertSame('2.50', $rule->packagingInputValue());
    }

    public function testWhatALineAlreadyHoldsLeavesTheStepsThatBringItToAQuantitySold(): void
    {
        $rule = QuantityRuleDTO::fromArray(['minQuantity' => 24, 'quantityStep' => 6, 'maxQuantity' => 48]);

        self::assertSame(24.0, $rule->forAnAdditionTo(0.0)->smallestQuantity());
        self::assertSame(6.0, $rule->forAnAdditionTo(24.0)->smallestQuantity());
        self::assertSame([6.0, 12.0, 18.0], $rule->forAnAdditionTo(30.0)->validQuantitiesUpTo(18.0));
        self::assertSame(18.0, $rule->forAnAdditionTo(6.0)->smallestQuantity(), 'six held of a minimum of 24 needs 18 more');
        self::assertSame(18.0, $rule->forAnAdditionTo(30.0)->largestQuantity(), 'thirty held of a maximum of 48 leave 18');
        self::assertNull($rule->forAnAdditionTo(48.0)->largestQuantity());
    }

    public function testALineOffTheStepIsOfferedWhatBringsItBackToAQuantitySold(): void
    {
        $rule = QuantityRuleDTO::fromArray(['minQuantity' => 6, 'quantityStep' => 6, 'maxQuantity' => 48]);
        $addition = $rule->forAnAdditionTo(7.0);

        self::assertSame(5.0, $addition->smallestQuantity());
        self::assertSame([5.0, 11.0, 17.0], $addition->validQuantitiesUpTo(\PHP_INT_MAX, 3));
        self::assertSame(41.0, $addition->largestQuantity(), 'seven held of a maximum of 48 leave 41');
        self::assertSame(0.25, QuantityRuleDTO::fromArray(['minQuantity' => 0.5, 'quantityStep' => 0.5, 'quantityDecimals' => 2])->forAnAdditionTo(1.25)->smallestQuantity());
    }

    public function testCartonsAreTypedOnlyOnALineThatHoldsWholeSteps(): void
    {
        $rule = QuantityRuleDTO::fromArray(['quantityStep' => 12, 'packagingQuantity' => 12]);

        self::assertTrue($rule->forAnAdditionTo(24.0)->entersPackages());
        self::assertFalse($rule->forAnAdditionTo(7.0)->entersPackages(), 'five pieces bring seven to a carton: no whole carton');
    }

    public function testThePackagingTravelsThroughTheLivePropArray(): void
    {
        $rule = QuantityRuleDTO::fromArray(['maxQuantity' => 48, 'packagingQuantity' => 12, 'packagingCode' => 'carton', 'packagingLabel' => 'Karton']);

        self::assertEquals($rule, QuantityRuleDTO::fromArray($rule->toArray()));
        self::assertSame('Karton', $rule->packagingName());
    }
}
