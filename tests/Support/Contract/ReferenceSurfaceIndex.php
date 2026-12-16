<?php

declare(strict_types=1);

namespace AichaDigital\Larabill\Tests\Support\Contract;

use AichaDigital\Larabill\Enums\InvoiceSerieType;
use AichaDigital\Larabill\Enums\InvoiceStatus;
use AichaDigital\Larabill\Enums\PaymentMethod;
use AichaDigital\Larabill\Enums\TemplateInvoiceType;
use AichaDigital\Larabill\Models\Invoice;
use AichaDigital\Larabill\Services\CustomerCredit;
use AichaDigital\Larabill\Services\GroupedPaymentService;
use AichaDigital\Larabill\Services\InvoiceNumberingService;
use AichaDigital\Larabill\Services\InvoiceSeriesResolver;
use AichaDigital\Larabill\Services\InvoiceService;
use AichaDigital\Larabill\Services\OneOffSaleService;
use AichaDigital\Larabill\Services\PaymentService;
use AichaDigital\Larabill\Services\RecurringBillingService;
use AichaDigital\Larabill\Services\SettlementService;
use AichaDigital\Larabill\Services\VoucherSaleService;
use BackedEnum;
use ReflectionClass;
use ReflectionMethod;
use UnitEnum;

/**
 * The public surface REFERENCE.md describes, one line per entry (AID-2429):
 * every public method declared by the covered services, every case and
 * declared method of the covered enums, and the query scopes of Invoice.
 *
 * Built on the contract snapshot serializer (ServiceContractSerializer), so
 * a signature here is the one the snapshots record: parameter order, types,
 * return type and static-ness. Two deliberate differences, for a reader:
 * class names lose their namespace, and an enum-case default names its
 * case (`PaymentMethod::Card`) where the snapshot only records the class.
 * A by-reference parameter or return is marked with `&`, and an array
 * default is written out (`['mode' => 'strict']`).
 *
 * Pure reflection: no git, no network, no database.
 */
final class ReferenceSurfaceIndex
{
    public const START_MARKER = '<!-- surface-index:start -->';

    public const END_MARKER = '<!-- surface-index:end -->';

    /** @var list<class-string> */
    public const SERVICES = [
        InvoiceService::class,
        InvoiceNumberingService::class,
        InvoiceSeriesResolver::class,
        GroupedPaymentService::class,
        PaymentService::class,
        CustomerCredit::class,
        OneOffSaleService::class,
        VoucherSaleService::class,
        SettlementService::class,
        RecurringBillingService::class,
    ];

    /** @var list<class-string<UnitEnum>> */
    public const ENUMS = [
        PaymentMethod::class,
        InvoiceSerieType::class,
        TemplateInvoiceType::class,
        InvoiceStatus::class,
    ];

    /** @var list<class-string> classes whose `scope*` methods are indexed */
    public const SCOPED_MODELS = [
        Invoice::class,
    ];

    /** Methods PHP declares on every backed enum: not package surface. */
    private const ENUM_BUILTINS = ['cases', 'from', 'tryFrom'];

    /**
     * @param  list<class-string>  $extraServices  test seam: index more classes as services
     * @return list<string> sorted, unique
     */
    public static function fromCode(array $extraServices = []): array
    {
        $serializer = new ServiceContractSerializer;
        $lines      = [];

        foreach ([...self::SERVICES, ...$extraServices] as $class) {
            foreach (self::methodLines($serializer, $class) as $line) {
                $lines[] = $line;
            }
        }

        foreach (self::ENUMS as $enum) {
            foreach ($enum::cases() as $case) {
                $lines[] = self::short($enum).'::'.$case->name.($case instanceof BackedEnum ? ' = '.var_export($case->value, true) : '');
            }

            foreach (self::methodLines($serializer, $enum) as $line) {
                $lines[] = $line;
            }
        }

        foreach (self::SCOPED_MODELS as $model) {
            foreach (self::methodLines($serializer, $model) as $name => $line) {
                if (str_starts_with($name, 'scope') && strlen($name) > 5) {
                    $lines[] = $line;
                }
            }
        }

        $lines = array_values(array_unique($lines));
        sort($lines);

        return $lines;
    }

    /**
     * The lines between the markers of the document, blank lines and code
     * fences ignored.
     *
     * @return list<string>|null null when the markers are missing
     */
    public static function fromDocument(string $markdown): ?array
    {
        $start = strpos($markdown, self::START_MARKER);
        $end   = strpos($markdown, self::END_MARKER);

        if ($start === false || $end === false || $end < $start) {
            return null;
        }

        $block = substr($markdown, $start + strlen(self::START_MARKER), $end - $start - strlen(self::START_MARKER));
        $lines = [];

        foreach (preg_split('/\R/', $block) ?: [] as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '```')) {
                continue;
            }

            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * @param  class-string  $class
     * @return array<string, string> method name => line
     */
    private static function methodLines(ServiceContractSerializer $serializer, string $class): array
    {
        $reflection = new ReflectionClass($class);
        $surface    = $serializer->serialize($class)['publicMethods'];
        $lines      = [];

        /** @var array{returnType: ?string, static: bool, parameters: list<array{name: string, type: ?string, default: mixed}>} $method */
        foreach ($surface as $name => $method) {
            if ($reflection->isEnum() && in_array($name, self::ENUM_BUILTINS, true)) {
                continue;
            }

            $reflected  = new ReflectionMethod($class, $name);
            $parameters = [];
            foreach ($reflected->getParameters() as $index => $parameter) {
                $entry = $method['parameters'][$index];
                $text  = trim(($entry['type'] !== null ? self::short($entry['type']).' ' : '').($parameter->isPassedByReference() ? '&' : '').($parameter->isVariadic() ? '...' : '').$entry['name']);

                if ($parameter->isDefaultValueAvailable()) {
                    $text .= ' = '.self::defaultValue($parameter->getDefaultValue());
                }

                $parameters[] = $text;
            }

            $lines[$name] = ($method['static'] ? 'static ' : '')
                .self::short($class).'::'.($reflected->returnsReference() ? '&' : '').$name.'('.implode(', ', $parameters).')'
                .($method['returnType'] !== null ? ': '.self::short($method['returnType']) : '');
        }

        return $lines;
    }

    private static function defaultValue(mixed $value): string
    {
        return match (true) {
            $value instanceof UnitEnum => self::short($value::class).'::'.$value->name,
            $value === null            => 'null',
            is_array($value)           => ServiceContractSerializer::exportArray($value),
            is_scalar($value)          => var_export($value, true),
            default                    => '['.self::short(get_debug_type($value)).']',
        };
    }

    /** Drop namespaces from every class name in a type or class string. */
    private static function short(string $type): string
    {
        return (string) preg_replace('/(?:[A-Za-z_][A-Za-z0-9_]*\\\\)+([A-Za-z_][A-Za-z0-9_]*)/', '$1', $type);
    }
}
