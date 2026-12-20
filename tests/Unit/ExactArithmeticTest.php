<?php

namespace Webrek\Money\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Webrek\Money\Exceptions\InvalidAmountException;
use Webrek\Money\Money;
use Webrek\Money\RoundingMode;

class ExactArithmeticTest extends TestCase
{
    public function test_the_requested_extension_free_runtime_is_really_extension_free(): void
    {
        if (getenv('MONEY_EXPECT_NO_BCMATH') !== '1') {
            $this->markTestSkipped('The extension-free CI job verifies this runtime condition.');
        }

        $this->assertFalse(extension_loaded('bcmath'));
        $this->assertFalse(extension_loaded('gmp'));
    }

    public function test_decimal_string_multiplication_is_exact_with_or_without_bcmath(): void
    {
        $this->assertSame(101, Money::ofMinor(100, 'USD')->times('1.005')->minorAmount);
        $this->assertSame(-101, Money::ofMinor(-100, 'USD')->times('1.005')->minorAmount);
    }

    /** @return iterable<string, array{RoundingMode, int, int}> */
    public static function roundingModes(): iterable
    {
        yield 'up' => [RoundingMode::UP, 3, -3];
        yield 'down' => [RoundingMode::DOWN, 2, -2];
        yield 'ceiling' => [RoundingMode::CEILING, 3, -2];
        yield 'floor' => [RoundingMode::FLOOR, 2, -3];
        yield 'half up' => [RoundingMode::HALF_UP, 3, -3];
        yield 'half down' => [RoundingMode::HALF_DOWN, 2, -2];
        yield 'half even' => [RoundingMode::HALF_EVEN, 2, -2];
    }

    #[DataProvider('roundingModes')]
    public function test_rounding_is_consistent_for_both_signs(RoundingMode $mode, int $positive, int $negative): void
    {
        $this->assertSame($positive, Money::ofMinor(1, 'USD')->times('2.5', $mode)->minorAmount);
        $this->assertSame($negative, Money::ofMinor(-1, 'USD')->times('2.5', $mode)->minorAmount);
        $this->assertSame($positive, Money::ofMinor(5, 'USD')->dividedBy(2, $mode)->minorAmount);
        $this->assertSame($negative, Money::ofMinor(-5, 'USD')->dividedBy(2, $mode)->minorAmount);
    }

    public function test_digits_beyond_twenty_places_are_not_truncated_before_rounding(): void
    {
        $money = Money::ofMinor(1, 'JPY');
        $this->assertSame(1, $money->times('0.500000000000000000000001', RoundingMode::HALF_DOWN)->minorAmount);
        $this->assertSame(1, $money->dividedBy('1.999999999999999999999999', RoundingMode::HALF_DOWN)->minorAmount);
        $this->assertSame(1, $money->percentage('50.000000000000000000000001', RoundingMode::HALF_DOWN)->minorAmount);
        $this->assertSame(1, $money->convertTo('JPY', '0.500000000000000000000001', RoundingMode::HALF_DOWN)->minorAmount);
    }

    public function test_native_integer_boundaries_round_trip_exactly(): void
    {
        $this->assertSame(PHP_INT_MIN, Money::of((string) PHP_INT_MIN, 'JPY')->minorAmount);
        $this->assertSame(PHP_INT_MAX, Money::of((string) PHP_INT_MAX, 'JPY')->minorAmount);
        $this->assertSame((string) PHP_INT_MIN, Money::ofMinor(PHP_INT_MIN, 'JPY')->toDecimal());

        if (PHP_INT_SIZE === 8) {
            $this->assertSame('-92233720368547758.08', Money::ofMinor(PHP_INT_MIN, 'USD')->toDecimal());
            $this->assertSame('USD -92,233,720,368,547,758.08', Money::ofMinor(PHP_INT_MIN, 'USD')->format());
        }
    }

    public function test_an_out_of_range_decimal_is_rejected_instead_of_clamped(): void
    {
        $this->expectException(InvalidAmountException::class);

        Money::of((string) PHP_INT_MAX . '0', 'JPY');
    }

    public function test_rounding_cannot_push_an_amount_past_the_integer_limit(): void
    {
        $this->expectException(InvalidAmountException::class);

        Money::of((string) PHP_INT_MAX . '.5', 'JPY');
    }

    public function test_native_arithmetic_overflow_is_reported_as_an_invalid_amount(): void
    {
        $operations = [
            fn () => Money::ofMinor(PHP_INT_MAX, 'USD')->plus(Money::ofMinor(1, 'USD')),
            fn () => Money::ofMinor(PHP_INT_MIN, 'USD')->minus(Money::ofMinor(1, 'USD')),
            fn () => Money::ofMinor(PHP_INT_MIN, 'USD')->abs(),
            fn () => Money::ofMinor(PHP_INT_MIN, 'USD')->negated(),
            fn () => Money::ofMinor(PHP_INT_MAX, 'USD')->times(2),
        ];

        foreach ($operations as $operation) {
            try {
                $operation();
                $this->fail('Expected out-of-range arithmetic to be rejected.');
            } catch (InvalidAmountException $e) {
                $this->assertStringContainsString('integer range', $e->getMessage());
            }
        }
    }

    public function test_allocation_does_not_overflow_intermediate_products_or_ratio_sums(): void
    {
        $shares = Money::ofMinor(PHP_INT_MAX, 'USD')->allocate(2, 2);
        $half = intdiv(PHP_INT_MAX, 2);
        $this->assertSame([$half + 1, $half], array_map(fn (Money $money): int => $money->minorAmount, $shares));
        $this->assertSame([1, 0], array_map(fn (Money $money): int => $money->minorAmount,
            Money::ofMinor(1, 'USD')->allocate(PHP_INT_MAX, PHP_INT_MAX)));
        $this->assertSame([intdiv(PHP_INT_MIN, 2), intdiv(PHP_INT_MIN, 2)], array_map(fn (Money $money): int => $money->minorAmount,
            Money::ofMinor(PHP_INT_MIN, 'USD')->allocate(2, 2)));
    }

    public function test_negative_allocation_ratios_are_rejected(): void
    {
        $this->expectException(InvalidAmountException::class);

        Money::ofMinor(100, 'USD')->allocate(2, -1);
    }
}
