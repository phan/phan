<?php

// A type alias can be used before it is declared or imported in the same doc comment.

namespace NS6058;

/**
 * @phpstan-type Spend array{total: int}
 */
class SpendQuery {}

/**
 * @phpstan-type Report array{spend: Spend, row: Row}
 * @phpstan-type Row array{id: int}
 * @phpstan-import-type Spend from SpendQuery
 * @phpstan-type Broken array{missing: MissingAlias}
 */
final class HealthQuery
{
    /** @return Report */
    public function get(): array
    {
        return ['spend' => ['total' => 1], 'row' => ['id' => 1]];
    }

    /** @return Broken */
    public function broken(): array  // must still be reported
    {
        return [];
    }

    public function test(): void
    {
        $report = $this->get();
        '@phan-debug-var $report';
        echo \intdiv($report['row'], 2);  // must still be reported
    }
}

// One alias, used before it is declared; and the key of an array shape that has the name of an alias is not a reference to it
/**
 * @return Payload
 * @phan-type Payload = array{id: int}
 */
function payload(): array
{
    return ['id' => 1];
}

/**
 * @phpstan-type ReportRow array{Totals: int, 'Totals2': string}
 * @phpstan-type Totals list<ReportRow>
 */
class Totals
{
    /** @return Totals */
    public function get(): array
    {
        return [];
    }
}

function test_payload(Totals $totals): void
{
    $p = payload();
    '@phan-debug-var $p';
    $t = $totals->get();
    '@phan-debug-var $t';
}

// An alias imported from a class that is declared later, which uses an alias before declaring it
/**
 * @phpstan-import-type SupplierReport from Supplier
 */
class Consumer
{
    /** @return SupplierReport */
    public function get(): array
    {
        return ['row' => ['id' => 1]];
    }
}

/**
 * @phpstan-type SupplierReport array{row: SupplierRow}
 * @phpstan-type SupplierRow array{id: int}
 */
class Supplier {}

function test_consumer(Consumer $consumer): void
{
    $report = $consumer->get();
    '@phan-debug-var $report';
}
