<?php

namespace Webrek\Money;

use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Brick\Math\BigNumber;
use Brick\Math\BigRational;
use Brick\Math\Exception\IntegerOverflowException;
use Brick\Math\RoundingMode as DecimalRoundingMode;
use JsonSerializable;
use LogicException;
use Stringable;
use Webrek\Money\Contracts\ExchangeRateProvider;
use Webrek\Money\Exceptions\CurrencyMismatchException;
use Webrek\Money\Exceptions\InvalidAmountException;

/**
 * An immutable monetary amount, stored as an integer number of minor units
 * (e.g. cents) together with its currency. All arithmetic is exact integer
 * work; rounding only ever happens where you explicitly ask for it.
 */
final class Money implements JsonSerializable, Stringable
{
    private function __construct(
        public readonly int $minorAmount,
        public readonly Currency $currency,
    ) {}

    /**
     * Build from an integer number of minor units, e.g. Money::ofMinor(1099, 'USD') === $10.99.
     */
    public static function ofMinor(int $minorAmount, Currency|string $currency): self
    {
        return new self($minorAmount, self::currency($currency));
    }

    /**
     * Build from an amount in major units, e.g. Money::of('10.99', 'USD').
     * A value with more decimals than the currency allows is rounded.
     */
    public static function of(int|float|string $amount, Currency|string $currency, RoundingMode $rounding = RoundingMode::HALF_UP): self
    {
        $currency = self::currency($currency);

        return new self(
            self::scaleToInt(self::normalize($amount), $currency->minorUnit, $rounding),
            $currency,
        );
    }

    public static function zero(Currency|string $currency): self
    {
        return new self(0, self::currency($currency));
    }

    /**
     * Sum a set of money. All items must share a currency.
     *
     * @param  iterable<Money>  $monies
     */
    public static function sum(iterable $monies): self
    {
        $sum = null;

        foreach ($monies as $money) {
            $sum = $sum === null ? $money : $sum->plus($money);
        }

        return $sum ?? throw new InvalidAmountException('Cannot sum an empty set of money.');
    }

    /**
     * The smallest of a set of money. All items must share a currency.
     *
     * @param  iterable<Money>  $monies
     */
    public static function min(iterable $monies): self
    {
        $min = null;

        foreach ($monies as $money) {
            $min = $min === null || $money->isLessThan($min) ? $money : $min;
        }

        return $min ?? throw new InvalidAmountException('Cannot take the minimum of an empty set of money.');
    }

    /**
     * The largest of a set of money. All items must share a currency.
     *
     * @param  iterable<Money>  $monies
     */
    public static function max(iterable $monies): self
    {
        $max = null;

        foreach ($monies as $money) {
            $max = $max === null || $money->isGreaterThan($max) ? $money : $max;
        }

        return $max ?? throw new InvalidAmountException('Cannot take the maximum of an empty set of money.');
    }

    public function getCurrency(): Currency
    {
        return $this->currency;
    }

    public function getMinorAmount(): int
    {
        return $this->minorAmount;
    }

    /**
     * The amount in major units as a string, e.g. "1099" minor => "10.99".
     */
    public function toDecimal(): string
    {
        $scale = $this->currency->minorUnit;
        $sign = $this->minorAmount < 0 ? '-' : '';
        $digits = ltrim((string) $this->minorAmount, '-');

        if ($scale === 0) {
            return $sign . $digits;
        }

        $digits = str_pad($digits, $scale + 1, '0', STR_PAD_LEFT);
        $whole = substr($digits, 0, -$scale);
        $fraction = substr($digits, -$scale);

        return $sign . $whole . '.' . $fraction;
    }

    public function isZero(): bool
    {
        return $this->minorAmount === 0;
    }

    public function isPositive(): bool
    {
        return $this->minorAmount > 0;
    }

    public function isNegative(): bool
    {
        return $this->minorAmount < 0;
    }

    public function plus(self $that): self
    {
        $this->assertSameCurrency($that);

        return new self(self::toNative(BigInteger::of($this->minorAmount)->plus($that->minorAmount)), $this->currency);
    }

    public function minus(self $that): self
    {
        $this->assertSameCurrency($that);

        return new self(self::toNative(BigInteger::of($this->minorAmount)->minus($that->minorAmount)), $this->currency);
    }

    public function times(int|float|string $multiplier, RoundingMode $rounding = RoundingMode::HALF_UP): self
    {
        $product = BigDecimal::of($this->minorAmount)->multipliedBy(self::normalize($multiplier));

        return new self(self::roundToInt($product, $rounding), $this->currency);
    }

    public function dividedBy(int|float|string $divisor, RoundingMode $rounding = RoundingMode::HALF_UP): self
    {
        $divisor = self::normalize($divisor);

        if (self::isZeroString($divisor)) {
            throw new InvalidAmountException('Cannot divide money by zero.');
        }

        $quotient = BigRational::of($this->minorAmount)->dividedBy($divisor);

        return new self(self::roundToInt($quotient, $rounding), $this->currency);
    }

    /**
     * A percentage of this amount, e.g. $price->percentage(16) for 16% tax.
     */
    public function percentage(int|float|string $percent, RoundingMode $rounding = RoundingMode::HALF_UP): self
    {
        $amount = BigRational::of($this->minorAmount)->multipliedBy(self::normalize($percent))->dividedBy(100);

        return new self(self::roundToInt($amount, $rounding), $this->currency);
    }

    /**
     * Convert to another currency using an explicit rate (units of the target
     * currency per one unit of this currency).
     */
    public function convertTo(Currency|string $to, int|float|string $rate, RoundingMode $rounding = RoundingMode::HALF_UP): self
    {
        $to = self::currency($to);
        $targetMajor = BigDecimal::of($this->toDecimal())->multipliedBy(self::normalize($rate));

        return new self(self::roundToInt($targetMajor->withPointMovedRight($to->minorUnit), $rounding), $to);
    }

    /**
     * Convert to another currency, resolving the rate from a provider.
     */
    public function convert(Currency|string $to, ExchangeRateProvider $rates, RoundingMode $rounding = RoundingMode::HALF_UP): self
    {
        $to = self::currency($to);

        return $this->convertTo($to, $rates->rate($this->currency->code, $to->code), $rounding);
    }

    public function abs(): self
    {
        return new self(self::toNative(BigInteger::of($this->minorAmount)->abs()), $this->currency);
    }

    public function negated(): self
    {
        return new self(self::toNative(BigInteger::of($this->minorAmount)->negated()), $this->currency);
    }

    /**
     * Split the amount across the given integer ratios with no minor units lost.
     * The remainder is handed out one unit at a time, largest ratio first.
     *
     * @return list<self>
     */
    public function allocate(int ...$ratios): array
    {
        if ($ratios === []) {
            throw new InvalidAmountException('Cannot allocate without at least one ratio.');
        }

        $total = BigInteger::zero();

        foreach ($ratios as $ratio) {
            if ($ratio < 0) {
                throw new InvalidAmountException('Allocation ratios must not be negative.');
            }

            $total = $total->plus($ratio);
        }

        if ($total->isZero()) {
            throw new InvalidAmountException('The sum of allocation ratios must be positive.');
        }

        $remainder = $this->minorAmount;
        $shares = [];

        foreach ($ratios as $ratio) {
            $share = self::toNative(BigInteger::of($this->minorAmount)->multipliedBy($ratio)->quotient($total));
            $shares[] = $share;
            $remainder -= $share;
        }

        // Hand the leftover units to the largest ratios first for stable, fair splits.
        $order = array_keys($ratios);
        usort($order, fn (int $a, int $b): int => $ratios[$b] <=> $ratios[$a]);

        $step = $remainder <=> 0;

        for ($i = 0; $remainder !== 0; $i++) {
            $shares[$order[$i % count($order)]] += $step;
            $remainder -= $step;
        }

        return array_map(fn (int $share): self => new self($share, $this->currency), $shares);
    }

    /**
     * Split into N equal parts with no minor units lost.
     *
     * @return list<self>
     */
    public function split(int $parts): array
    {
        if ($parts < 1) {
            throw new InvalidAmountException('Cannot split money into fewer than one part.');
        }

        return $this->allocate(...array_fill(0, $parts, 1));
    }

    public function compareTo(self $that): int
    {
        $this->assertSameCurrency($that);

        return $this->minorAmount <=> $that->minorAmount;
    }

    public function isEqualTo(self $that): bool
    {
        return $this->currency->is($that->currency) && $this->minorAmount === $that->minorAmount;
    }

    public function isGreaterThan(self $that): bool
    {
        return $this->compareTo($that) > 0;
    }

    public function isGreaterThanOrEqualTo(self $that): bool
    {
        return $this->compareTo($that) >= 0;
    }

    public function isLessThan(self $that): bool
    {
        return $this->compareTo($that) < 0;
    }

    public function isLessThanOrEqualTo(self $that): bool
    {
        return $this->compareTo($that) <= 0;
    }

    /**
     * A locale-independent representation, e.g. "USD 1,234.56".
     */
    public function format(): string
    {
        $decimal = $this->toDecimal();
        $sign = str_starts_with($decimal, '-') ? '-' : '';
        $decimal = ltrim($decimal, '-');

        [$whole, $fraction] = array_pad(explode('.', $decimal), 2, '');
        $whole = preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $whole);

        return $this->currency->code . ' ' . $sign . $whole . ($fraction !== '' ? '.' . $fraction : '');
    }

    /**
     * Locale-aware formatting via ext-intl, falling back to format() when the
     * intl extension is unavailable.
     */
    public function formatTo(string $locale): string
    {
        if (! extension_loaded('intl')) {
            return $this->format();
        }

        $formatter = new \NumberFormatter($locale, \NumberFormatter::CURRENCY);

        return (string) $formatter->formatCurrency((float) $this->toDecimal(), $this->currency->code);
    }

    /**
     * @return array{amount: string, minorAmount: int, currency: string}
     */
    public function jsonSerialize(): array
    {
        return [
            'amount' => $this->toDecimal(),
            'minorAmount' => $this->minorAmount,
            'currency' => $this->currency->code,
        ];
    }

    public function __toString(): string
    {
        return $this->toDecimal() . ' ' . $this->currency->code;
    }

    private static function currency(Currency|string $currency): Currency
    {
        return $currency instanceof Currency ? $currency : new Currency($currency);
    }

    private function assertSameCurrency(self $that): void
    {
        if (! $this->currency->is($that->currency)) {
            throw CurrencyMismatchException::between($this->currency, $that->currency);
        }
    }

    /**
     * Normalise any numeric input to a canonical decimal string.
     */
    private static function normalize(int|float|string $amount): string
    {
        if (is_int($amount)) {
            return (string) $amount;
        }

        if (is_float($amount)) {
            if (! is_finite($amount)) {
                throw InvalidAmountException::for((string) $amount);
            }

            $amount = rtrim(rtrim(sprintf('%.14F', $amount), '0'), '.');

            return $amount === '' || $amount === '-' ? '0' : $amount;
        }

        $amount = trim($amount);

        if (preg_match('/^[+-]?\d+(\.\d+)?$/', $amount) !== 1) {
            throw InvalidAmountException::for($amount);
        }

        return ltrim($amount, '+');
    }

    private static function scaleToInt(string $decimal, int $scale, RoundingMode $rounding): int
    {
        return self::roundToInt(BigDecimal::of($decimal)->withPointMovedRight($scale), $rounding);
    }

    private static function roundToInt(BigNumber $amount, RoundingMode $rounding): int
    {
        return self::toNative($amount->toScale(0, self::decimalRoundingMode($rounding)));
    }

    private static function toNative(BigNumber $amount): int
    {
        try {
            return $amount->toInt();
        } catch (IntegerOverflowException $e) {
            throw new InvalidAmountException('The amount exceeds the supported integer range.', 0, $e);
        }
    }

    private static function decimalRoundingMode(RoundingMode $rounding): DecimalRoundingMode
    {
        // Brick 0.14 uses HALF_UP-style enum names; 1.x uses HalfUp.
        $name = strtolower(str_replace('_', '', $rounding->name));

        foreach (DecimalRoundingMode::cases() as $candidate) {
            if (strtolower(str_replace('_', '', $candidate->name)) === $name) {
                return $candidate;
            }
        }

        throw new LogicException('Unsupported decimal rounding mode.');
    }

    private static function isZeroString(string $decimal): bool
    {
        return BigDecimal::of($decimal)->isZero();
    }
}
