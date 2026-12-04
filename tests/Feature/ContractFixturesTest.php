<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RoundlyConsulting\Money\Currencies\IsoCurrencyData;
use RoundlyConsulting\Money\Currency;
use RoundlyConsulting\Money\Discounts\Discount;
use RoundlyConsulting\Money\Discounts\DiscountAllocator;
use RoundlyConsulting\Money\Discounts\DiscountStack;
use RoundlyConsulting\Money\Enums\CurrencyDisplay;
use RoundlyConsulting\Money\Enums\StackingStrategy;
use RoundlyConsulting\Money\Exchange\ExchangeRate;
use RoundlyConsulting\Money\Formatting\DecimalMoneyFormatter;
use RoundlyConsulting\Money\Formatting\FormatOptions;
use RoundlyConsulting\Money\Formatting\IntlMoneyFormatter;
use RoundlyConsulting\Money\Http\Resources\MoneyResource;
use RoundlyConsulting\Money\Math\DecimalString;
use RoundlyConsulting\Money\Math\MinorUnits;
use RoundlyConsulting\Money\Math\Rounder;
use RoundlyConsulting\Money\Money;
use RoundlyConsulting\Money\Parsing\LocalizedMoneyParser;
use RoundlyConsulting\Money\Percentage;
use RoundlyConsulting\Money\Ratio;
use RoundlyConsulting\Money\Support\RoundingModes;
use RoundlyConsulting\Money\Tax\TaxRate;

/*
 * The wire and math contracts the Rust twin (money-for-rust-laravel) copies byte-identical
 * into its tests/goldens/contract/ (./parity.sh --rust --sync money). Each fixture is computed
 * here from the real implementation and must equal the committed file; run with
 * MONEY_WRITE_CONTRACTS=1 to regenerate after a deliberate change.
 */

const CONTRACT_DIR = __DIR__.'/../Fixtures/contract';

/**
 * @param  array<array-key, mixed>  $data
 */
function assertContract(string $name, array $data, bool $icu = false): void
{
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    $path = CONTRACT_DIR.'/'.$name.'.json';

    if (getenv('MONEY_WRITE_CONTRACTS') === '1') {
        if (! is_dir(CONTRACT_DIR)) {
            mkdir(CONTRACT_DIR, 0755, true);
        }

        file_put_contents($path, $json);
    }

    expect(file_exists($path))->toBeTrue("missing contract fixture {$name}.json");

    $committed = (string) file_get_contents($path);

    // ICU-backed fixtures are generated on one ICU release; another release may swap NBSP
    // for NNBSP or add bidi marks, so there they compare whitespace-normalised.
    if ($icu && contractIcuVersion() !== INTL_ICU_VERSION) {
        $comparable = static fn (string $json): string => (string) preg_replace('/^    "icu": "[^"]*",\n/m', '', ws($json));

        expect($comparable($committed))->toBe($comparable($json), "contract fixture {$name}.json drifted");

        return;
    }

    expect($committed)->toBe($json, "contract fixture {$name}.json drifted");
}

/**
 * The ICU release the committed ICU-backed fixtures were generated on.
 */
function contractIcuVersion(): string
{
    $data = json_decode((string) file_get_contents(CONTRACT_DIR.'/locale-data.json'), true, 512, JSON_THROW_ON_ERROR);

    return is_array($data) && is_string($data['icu'] ?? null) ? $data['icu'] : '';
}

/**
 * The outcome of a computation: its value, or the short class name of what it threw.
 *
 * @return array{value: mixed}|array{error: string}
 */
function outcome(Closure $compute): array
{
    try {
        return ['value' => $compute()];
    } catch (Throwable $exception) {
        return ['error' => class_basename($exception)];
    }
}

/** @return list<string> */
function contractModes(): array
{
    return array_map(RoundingModes::toValue(...), RoundingMode::cases());
}

function contractMode(string $mode): RoundingMode
{
    return RoundingModes::fromValue($mode, 'contract');
}

/** @return array<string, Currency> */
function contractCustomCurrencies(): array
{
    return [
        'PTS' => Currency::custom('PTS', 0, 'Loyalty points', 'pts'),
        'BTC' => Currency::custom('BTC', 8, 'Bitcoin', '₿'),
        'ETH' => Currency::custom('ETH', 18, 'Ether', 'Ξ'),
        'XP' => Currency::custom('XP', 0),
    ];
}

function contractCurrency(string $code): Currency
{
    return contractCustomCurrencies()[$code] ?? Currency::of($code);
}

it('pins the bundled ISO 4217 table', function (): void {
    assertContract('iso4217', array_map(static fn (Currency $currency): array => [
        'code' => $currency->code,
        'numeric' => $currency->numericCode,
        'exponent' => $currency->exponent,
        'name' => $currency->name,
        'symbol' => $currency->symbol,
    ], IsoCurrencyData::load()));
});

it('pins the money JSON shape', function (): void {
    $cases = [
        ['1050', 'EUR'], ['-50', 'EUR'], ['0', 'EUR'], ['5', 'EUR'], ['-5', 'EUR'], ['1234', 'JPY'],
        ['-1234', 'BHD'], ['1', 'BHD'], [str_repeat('9', 38), 'USD'], ['-'.str_repeat('9', 65), 'EUR'],
        ['123456789', 'BTC'], ['1', 'ETH'], ['1200', 'PTS'],
    ];

    $payloads = [
        ['minor' => '1050', 'currency' => 'EUR'],
        ['minor' => 1050, 'currency' => 'EUR'],
        ['decimal' => '10.50', 'currency' => 'EUR'],
        ['decimal' => '10.5', 'currency' => 'eur'],
        ['minor' => '1050', 'decimal' => '10.50', 'currency' => 'EUR'],
        ['minor' => '1050', 'decimal' => '10.51', 'currency' => 'EUR'],
        ['minor' => '10.50', 'currency' => 'EUR'],
        ['minor' => 10.5, 'currency' => 'EUR'],
        ['decimal' => '10.555', 'currency' => 'EUR'],
        ['decimal' => 10.5, 'currency' => 'EUR'],
        ['minor' => '1050'],
        ['currency' => 'EUR'],
        ['minor' => '1050', 'currency' => 'XYZ'],
        ['minor' => '007', 'currency' => 'EUR'],
        ['minor' => '-0', 'currency' => 'EUR'],
        ['minor' => '+5', 'currency' => 'EUR'],
        ['minor' => '1'.str_repeat('0', 65), 'currency' => 'EUR'],
    ];

    assertContract('money-json', [
        'serialize' => array_map(static function (array $case): array {
            $money = Money::ofMinor($case[0], contractCurrency($case[1]));

            return ['minor' => $case[0], 'currency' => $case[1], 'json' => $money->toArray(), 'string' => (string) $money];
        }, $cases),
        'deserialize' => array_map(static fn (array $payload): array => [
            'payload' => $payload,
            ...outcome(static fn (): array => Money::fromArray($payload)->toArray()),
        ], $payloads),
    ]);
});

it('pins the money resource', function (): void {
    if (! extension_loaded('intl')) {
        $this->markTestSkipped('ext-intl is not loaded: the resource formats with the fallback formatter.');
    }

    app()->setLocale('en');

    assertContract('money-resource', array_map(static fn (array $case): array => [
        'minor' => $case[0],
        'currency' => $case[1],
        'resource' => (new MoneyResource(Money::ofMinor($case[0], $case[1])))->toArray(request()),
    ], [['1050', 'EUR'], ['-123456', 'USD'], ['1234', 'JPY'], ['0', 'BHD'], ['123456789012', 'CZK']]), icu: true);
});

it('pins the arithmetic and rounding reference', function (): void {
    $modes = contractModes();

    $rounder = [];

    foreach ([2, 3, 4, 10, -4] as $denominator) {
        foreach (range(-25, 25) as $numerator) {
            $results = [];

            foreach ($modes as $mode) {
                $results[$mode] = Rounder::divide((string) $numerator, (string) $denominator, contractMode($mode));
            }

            $rounder[] = ['numerator' => (string) $numerator, 'denominator' => (string) $denominator, 'results' => $results];
        }
    }

    $perMode = static function (Closure $compute) use ($modes): array {
        $results = [];

        foreach ($modes as $mode) {
            $results[$mode] = outcome(static fn (): mixed => $compute(contractMode($mode)));
        }

        return $results;
    };

    $ofMajor = [];

    foreach (['10.555', '-10.555', '10.545', '0.005', '-0.005', '1.2345', '999.999', '0.5', '-2.5', '7', '+010.500', '1e3', '1,5', ''] as $amount) {
        foreach (['EUR', 'JPY', 'BHD'] as $code) {
            $ofMajor[] = [
                'amount' => $amount,
                'currency' => $code,
                'exact' => outcome(static fn (): string => Money::ofMajor($amount, $code)->minor()),
                'rounded' => $perMode(static fn (RoundingMode $mode): string => Money::ofMajor($amount, $code, $mode)->minor()),
            ];
        }
    }

    $minors = ['1050', '-1050', '1', '-1', '5', '15', '25', '-25', '333', '12345', '0', str_repeat('9', 30)];

    $multiply = [];

    foreach (['1.19', '0.5', '3', '-1.5', '0.333', '2.675', '0', '1.005'] as $factor) {
        foreach ($minors as $minor) {
            $multiply[] = ['minor' => $minor, 'factor' => $factor, 'results' => $perMode(static fn (RoundingMode $mode): string => Money::ofMinor($minor, 'EUR')->multiply($factor, $mode)->minor())];
        }
    }

    $divide = [];

    foreach (['3', '7', '-3', '0.3', '2', '0', '1.5'] as $divisor) {
        foreach ($minors as $minor) {
            $divide[] = ['minor' => $minor, 'divisor' => $divisor, 'results' => $perMode(static fn (RoundingMode $mode): string => Money::ofMinor($minor, 'EUR')->divide($divisor, $mode)->minor())];
        }
    }

    $ratioFactor = [];

    foreach ([['1', '3'], ['2', '3'], ['-5', '7'], ['10854', '10000']] as [$numerator, $denominator]) {
        foreach ($minors as $minor) {
            $ratioFactor[] = [
                'minor' => $minor,
                'numerator' => $numerator,
                'denominator' => $denominator,
                'results' => $perMode(static fn (RoundingMode $mode): string => Money::ofMinor($minor, 'EUR')->multiply(Ratio::of($numerator, $denominator), $mode)->minor()),
            ];
        }
    }

    $percentage = [];

    foreach (['8.5', '19', '33.333333', '0.5', '100', '0', '12.3456789', '-5'] as $percent) {
        foreach ($minors as $minor) {
            $percentage[] = ['minor' => $minor, 'percent' => $percent, 'results' => $perMode(static fn (RoundingMode $mode): string => Money::ofMinor($minor, 'EUR')->percentage($percent, $mode)->minor())];
        }
    }

    $ofScaled = [];

    foreach ([['1234567', 3], ['1234567', 6], ['-1234565', 3], ['105', 1], ['1000', 3], ['5', 0], ['5', 37]] as [$value, $scale]) {
        foreach (['EUR', 'JPY', 'BHD'] as $code) {
            $ofScaled[] = [
                'value' => $value,
                'scale' => $scale,
                'currency' => $code,
                'exact' => outcome(static fn (): string => Money::ofScaled($value, $scale, $code)->minor()),
                'rounded' => $perMode(static fn (RoundingMode $mode): string => Money::ofScaled($value, $scale, $code, $mode)->minor()),
            ];
        }
    }

    $toScaled = [];

    foreach (['1055', '-1055', '1050', '1', '-1', '999999'] as $minor) {
        foreach ([0, 1, 4, 36] as $scale) {
            $toScaled[] = ['minor' => $minor, 'scale' => $scale, 'results' => $perMode(static fn (RoundingMode $mode): string => Money::ofMinor($minor, 'EUR')->toScaled($scale, $mode))];
        }
    }

    $roundTo = [];

    foreach (['1234', '-1234', '1250', '-1275', '2', '0'] as $minor) {
        foreach (['5', '50', '25', '0', '-5'] as $increment) {
            $roundTo[] = ['minor' => $minor, 'increment' => $increment, 'results' => $perMode(static fn (RoundingMode $mode): string => Money::ofMinor($minor, 'CHF')->roundTo($increment, $mode)->minor())];
        }
    }

    $allocate = [];

    foreach ([
        ['100', ['1', '1', '1']], ['-100', ['1', '1', '1']], ['5', ['3', '7']], ['1', ['1', '1']],
        ['1000', ['0.5', '0.25', '0.25']], ['999', ['1', '0', '2']], ['7', ['0', '0']], ['7', []],
        ['7', ['-1', '2']], ['0', ['1', '2']], ['101', ['33.3', '33.3', '33.4']], ['10', ['1', '1', '1', '1', '1', '1']],
    ] as [$minor, $ratios]) {
        $allocate[] = ['minor' => $minor, 'ratios' => $ratios, ...outcome(static fn (): array => array_map(static fn (Money $part): string => $part->minor(), Money::ofMinor($minor, 'EUR')->allocate(...$ratios)))];
    }

    $split = [];

    foreach ([['100', 3], ['-100', 3], ['1', 4], ['10', 1], ['10', 0], ['10', 10001], ['17', 5]] as [$minor, $parts]) {
        $split[] = ['minor' => $minor, 'parts' => $parts, ...outcome(static fn (): array => array_map(static fn (Money $part): string => $part->minor(), Money::ofMinor($minor, 'EUR')->split($parts)))];
    }

    $ratios = [];

    foreach ([['1', '3'], ['2', '4'], ['-6', '4'], ['1.0854', '1'], ['17', '200'], ['0', '5'], ['5', '0'], ['0.1', '0.3'], ['1', '-3']] as [$numerator, $denominator]) {
        $ratios[] = [
            'numerator' => $numerator,
            'denominator' => $denominator,
            'ratio' => outcome(static fn (): string => (string) Ratio::of($numerator, $denominator)),
            'exact' => outcome(static fn (): ?string => Ratio::of($numerator, $denominator)->toExactDecimal()),
            'decimal' => $perMode(static fn (RoundingMode $mode): string => Ratio::of($numerator, $denominator)->toDecimal(4, $mode)),
        ];
    }

    $percentages = [];

    foreach (['8.5', '19', '0.0000001', '-1', '100.000000', '33.333333'] as $percent) {
        $percentages[] = [
            'percent' => $percent,
            'value' => outcome(static fn (): string => Percentage::of($percent)->value()),
            'basis_points' => outcome(static fn (): int => Percentage::of($percent)->basisPoints()),
            'ratio' => outcome(static fn (): string => (string) Percentage::of($percent)->toRatio()),
        ];
    }

    foreach ([['17', '200'], ['1', '3'], ['1', '8']] as [$numerator, $denominator]) {
        $percentages[] = [
            'from_ratio' => [$numerator, $denominator],
            'value' => outcome(static fn (): string => Percentage::fromRatio(Ratio::of($numerator, $denominator))->value()),
        ];
    }

    $tax = [];

    foreach (['19', '20', '8.5', '0', '7.7'] as $rate) {
        foreach (['1000', '999', '1', '-1000', '119', '12345'] as $minor) {
            $taxRate = TaxRate::of($rate);
            $money = Money::ofMinor($minor, 'EUR');

            $tax[] = [
                'rate' => $rate,
                'minor' => $minor,
                'tax_on_net' => $perMode(static fn (RoundingMode $mode): string => $taxRate->taxOnNet($money, $mode)->minor()),
                'net_from_gross' => $perMode(static fn (RoundingMode $mode): string => $taxRate->netFromGross($money, $mode)->minor()),
                'tax_in_gross' => $taxRate->taxInGross($money)->minor(),
                'gross_from_net' => $taxRate->grossFromNet($money)->minor(),
            ];
        }
    }

    $convert = [];

    foreach ([['EUR', 'USD', '1.0854'], ['EUR', 'JPY', '179.70'], ['JPY', 'EUR', '0.0055648'], ['USD', 'BHD', '0.376'], ['BHD', 'EUR', '2.4255']] as [$from, $to, $rate]) {
        foreach (['1050', '-1050', '1', '5', '123456789', '0'] as $minor) {
            $exchangeRate = ExchangeRate::fromDecimal($from, $to, $rate, now());

            $convert[] = [
                'from' => $from,
                'to' => $to,
                'rate' => $rate,
                'minor' => $minor,
                'results' => $perMode(static fn (RoundingMode $mode): string => $exchangeRate->convert(Money::ofMinor($minor, $from), $mode)->minor()),
                'inverse' => $exchangeRate->invert()->decimal(),
            ];
        }
    }

    $average = [];

    foreach ([['1', '2'], ['1', '2', '2'], ['-1', '-2'], ['10', '11', '11', '11'], ['5']] as $values) {
        $average[] = ['minors' => $values, 'results' => $perMode(static fn (RoundingMode $mode): string => Money::average(array_map(static fn (string $value): Money => Money::ofMinor($value, 'EUR'), $values), $mode)->minor())];
    }

    $minorUnits = [];

    foreach ([['1050', 2], ['-5', 2], ['0', 3], ['7', 0], ['123', 36]] as [$minor, $scale]) {
        $minorUnits[] = [
            'minor' => $minor,
            'scale' => $scale,
            'decimal' => MinorUnits::toDecimal($minor, $scale),
            'trimmed' => MinorUnits::toDecimal($minor, $scale, true),
        ];
    }

    assertContract('arithmetic', [
        'modes' => $modes,
        'rounder' => $rounder,
        'of_major' => $ofMajor,
        'multiply' => $multiply,
        'multiply_ratio' => $ratioFactor,
        'divide' => $divide,
        'percentage' => $percentage,
        'of_scaled' => $ofScaled,
        'to_scaled' => $toScaled,
        'round_to' => $roundTo,
        'allocate' => $allocate,
        'split' => $split,
        'ratios' => $ratios,
        'percentages' => $percentages,
        'tax' => $tax,
        'convert' => $convert,
        'average' => $average,
        'minor_units' => $minorUnits,
    ]);
});

it('pins the discount stack', function (): void {
    $eur = static fn (string $minor): Money => Money::ofMinor($minor, 'EUR');

    $scenarios = [
        'sequential' => [DiscountStack::of(Discount::percentage(10), Discount::fixed($eur('500'))->withPriority(5), Discount::percentage('12.5')), '10000', null],
        'additive' => [DiscountStack::of(Discount::percentage(10), Discount::percentage(20))->using(StackingStrategy::Additive), '9999', null],
        'best_of' => [DiscountStack::of(Discount::percentage(10), Discount::fixed($eur('1500')), Discount::freeShipping())->using(StackingStrategy::BestOf), '10000', '990'],
        'exclusive_wins' => [DiscountStack::of(Discount::percentage(5), Discount::percentage(30)->exclusive(), Discount::fixed($eur('100'))), '10000', null],
        'exclusive_loses' => [DiscountStack::of(Discount::percentage(20), Discount::percentage(25), Discount::fixed($eur('100'))->exclusive()), '10000', null],
        'capped_stack' => [DiscountStack::of(Discount::percentage(50), Discount::freeShipping(), Discount::fixed($eur('300'))->cappedAt($eur('200')))->capTotalAt($eur('5000')), '10000', '1000'],
        'clamped' => [DiscountStack::of(Discount::fixed($eur('8000')), Discount::fixed($eur('5000'))), '10000', null],
        'shipping_dropped' => [DiscountStack::of(Discount::freeShipping(), Discount::percentage('33.333333')), '1000', null],
        'zero_base' => [DiscountStack::of(Discount::percentage(10)), '0', '0'],
    ];

    $results = [];

    foreach ($scenarios as $name => [$stack, $subtotal, $shipping]) {
        $breakdown = $stack->apply($eur($subtotal), $shipping === null ? null : $eur($shipping));

        $results[] = [
            'scenario' => $name,
            'subtotal' => $breakdown->subtotal->minor(),
            'subtotal_discount' => $breakdown->subtotalDiscount->minor(),
            'shipping' => $breakdown->shipping->minor(),
            'shipping_discount' => $breakdown->shippingDiscount->minor(),
            'total' => $breakdown->total()->minor(),
            'applied' => array_map(static fn ($row): array => [$row->target->value, $row->amount->minor()], $breakdown->applied),
        ];
    }

    $allocator = new DiscountAllocator;

    $allocations = [];

    foreach ([['1000', ['3000', '5000', '2000']], ['1', ['1', '1', '1']], ['999', ['333', '333', '333']], ['0', ['0', '0']], ['10', ['0', '0']]] as [$discount, $lines]) {
        $allocations[] = ['discount' => $discount, 'lines' => $lines, ...outcome(static fn (): array => array_map(static fn (Money $share): string => $share->minor(), $allocator->allocate($eur($discount), ...array_map($eur, $lines))))];
    }

    assertContract('discounts', ['stacks' => $results, 'allocations' => $allocations]);
});

it('pins float to decimal conversion', function (): void {
    $floats = ['1.1', '0.1', '0.3', '1e-7', '123456.789', '9007199254740991', '9007199254740992', '-2.5', '1e15', '1.5e-10', '0.30000000000000004', '100', '-0.000001', '1e300'];

    assertContract('float-decimals', array_map(static fn (string $float): array => [
        'float' => $float,
        ...outcome(static fn (): string => DecimalString::fromFloat((float) $float)),
    ], $floats));
});

it('pins the intl formatter for the shipped locales', function (): void {
    if (! extension_loaded('intl')) {
        $this->markTestSkipped('ext-intl is not loaded.');
    }

    $formatter = new IntlMoneyFormatter;
    $currencies = ['EUR', 'USD', 'GBP', 'JPY', 'BHD', 'CHF', 'CZK', 'AED', 'HUF', 'CAD', 'AUD', 'PLN', 'PTS', 'BTC', 'ETH', 'XP'];
    $amounts = ['0', '1', '-1', '5', '1050', '-1050', '123456', '100000', '99999999', '-123456750', '1234567890123456789', str_repeat('9', 38)];
    $options = [
        'default' => null,
        'code' => FormatOptions::code(),
        'none' => FormatOptions::none(),
        'whole' => FormatOptions::whole(),
        'no_grouping' => new FormatOptions(grouping: false),
        'digits_0' => new FormatOptions(fractionDigits: 0),
        'digits_0_half_even' => new FormatOptions(fractionDigits: 0, rounding: RoundingMode::HalfEven),
        'digits_4' => new FormatOptions(fractionDigits: 4),
        'none_whole' => new FormatOptions(display: CurrencyDisplay::None, trimTrailingZeros: true),
    ];

    $cases = [];

    foreach (['en', 'en_US', 'sk', 'sk_SK'] as $locale) {
        foreach ($currencies as $code) {
            foreach ($amounts as $minor) {
                $names = in_array($code, ['EUR', 'USD', 'JPY', 'AED', 'PTS', 'ETH'], true) ? array_keys($options) : ['default', 'code', 'none'];

                foreach ($names as $name) {
                    $cases[] = [
                        'locale' => $locale,
                        'currency' => $code,
                        'minor' => $minor,
                        'options' => $name,
                        'formatted' => $formatter->format(Money::ofMinor($minor, contractCurrency($code)), $locale, $options[$name]),
                    ];
                }
            }
        }
    }

    assertContract('formatting-intl', $cases, icu: true);
});

it('pins the decimal formatter with the default fallback config', function (): void {
    $formatter = new DecimalMoneyFormatter;
    $options = [
        'default' => null,
        'code' => FormatOptions::code(),
        'none' => FormatOptions::none(),
        'whole' => FormatOptions::whole(),
        'no_grouping' => new FormatOptions(grouping: false),
        'digits_0' => new FormatOptions(fractionDigits: 0),
    ];

    $cases = [];

    foreach (['EUR', 'USD', 'JPY', 'BHD', 'PTS', 'BTC'] as $code) {
        foreach (['0', '-1', '1050', '-123456750', '1234567890123456789'] as $minor) {
            foreach ($options as $name => $option) {
                $cases[] = [
                    'currency' => $code,
                    'minor' => $minor,
                    'options' => $name,
                    'formatted' => $formatter->format(Money::ofMinor($minor, contractCurrency($code)), 'en', $option),
                ];
            }
        }
    }

    assertContract('formatting-decimal', $cases);
});

it('pins the en and sk locale data the Rust formatter embeds', function (): void {
    if (! extension_loaded('intl')) {
        $this->markTestSkipped('ext-intl is not loaded.');
    }

    $data = ['icu' => INTL_ICU_VERSION];

    foreach (['en', 'sk'] as $locale) {
        $decimal = new NumberFormatter($locale, NumberFormatter::DECIMAL);
        $currency = new NumberFormatter($locale, NumberFormatter::CURRENCY);
        $symbols = [];

        foreach (IsoCurrencyData::load() as $iso) {
            $formatter = new NumberFormatter($locale, NumberFormatter::CURRENCY);
            $formatter->setTextAttribute(NumberFormatter::CURRENCY_CODE, $iso->code);
            $symbols[$iso->code] = (string) $formatter->getSymbol(NumberFormatter::CURRENCY_SYMBOL);
        }

        $data[$locale] = [
            'decimal_separator' => $decimal->getSymbol(NumberFormatter::DECIMAL_SEPARATOR_SYMBOL),
            'grouping_separator' => $decimal->getSymbol(NumberFormatter::GROUPING_SEPARATOR_SYMBOL),
            'minus_sign' => $decimal->getSymbol(NumberFormatter::MINUS_SIGN_SYMBOL),
            'grouping_size' => $decimal->getAttribute(NumberFormatter::GROUPING_SIZE),
            'secondary_grouping_size' => $decimal->getAttribute(NumberFormatter::SECONDARY_GROUPING_SIZE),
            'decimal_pattern' => $decimal->getPattern(),
            'currency_pattern' => $currency->getPattern(),
            'symbols' => $symbols,
        ];
    }

    assertContract('locale-data', $data, icu: true);
});

it('pins the localized parser for the shipped locales', function (): void {
    if (! extension_loaded('intl')) {
        $this->markTestSkipped('ext-intl is not loaded.');
    }

    $parser = app(LocalizedMoneyParser::class);
    $inputs = [
        '1 234,50 €', "1\u{00A0}234,50\u{00A0}€", "1\u{202F}234,50 €", '1,234.50', '1.234,50', '(1,234.50)', '(1 234,50 €)',
        'EUR 10', '10 EUR', 'eur 10', '€10.50', '10,50 €', '€ 10', '$5', '5 $', 'US$5', 'CA$5', '£3', '¥100', 'kr 10', 'Kč 100',
        '-5', '5-', '+5', '−5', '--5', '-(5)', '(5', '10.555', '10,555', 'abc', '', '1,23,456.00', '12,345.50', "12'345.50", '12 345,5',
        '1 2 3', '١٢', '1.2.3', '10 USD', 'USD 10', 'XYZ 10', 'EUR 10 USD', 'PTS 5', 'pts 5', '0', '0,00', '1234567890123456789012.34',
    ];

    $cases = [];

    foreach (['en', 'sk'] as $locale) {
        foreach ([null, 'EUR', 'USD', 'CAD', 'JPY'] as $currency) {
            foreach ($inputs as $input) {
                $cases[] = [
                    'locale' => $locale,
                    'currency' => $currency,
                    'input' => $input,
                    ...outcome(static function () use ($parser, $input, $currency, $locale): array {
                        $money = $parser->parse($input, $currency, $locale);

                        return ['minor' => $money->minor(), 'currency' => $money->currency()->code];
                    }),
                ];
            }
        }
    }

    assertContract('parsing', $cases, icu: true);
});

it('pins the rates table schema on sqlite', function (): void {
    if (DB::connection()->getDriverName() !== 'sqlite') {
        $this->markTestSkipped('The schema contract is the SQLite one.');
    }

    $table = 'money_exchange_rates';

    $indexes = array_map(static fn (array $index): array => [
        'name' => $index['name'],
        'columns' => $index['columns'],
        'unique' => (bool) $index['unique'],
        'primary' => (bool) $index['primary'],
    ], Schema::getIndexes($table));
    usort($indexes, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

    $foreignKeys = array_map(static fn (array $key): array => [
        'columns' => $key['columns'],
        'foreign_table' => $key['foreign_table'],
        'foreign_columns' => $key['foreign_columns'],
        'on_update' => strtolower((string) $key['on_update']),
        'on_delete' => strtolower((string) $key['on_delete']),
    ], Schema::getForeignKeys($table));

    assertContract('schema.sqlite', [$table => [
        'columns' => array_map(static fn (array $column): array => [
            'name' => $column['name'],
            'type' => strtolower((string) $column['type']),
            'nullable' => (bool) $column['nullable'],
            'default' => $column['default'],
            'auto_increment' => (bool) $column['auto_increment'],
        ], Schema::getColumns($table)),
        'indexes' => $indexes,
        'foreign_keys' => $foreignKeys,
    ]]);
});
