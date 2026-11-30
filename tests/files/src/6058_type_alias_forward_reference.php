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
