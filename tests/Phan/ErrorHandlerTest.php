<?php

declare(strict_types=1);

namespace Phan\Tests;

/**
 * Tests Phan's error handler (phan_error_handler() in src/Phan/Bootstrap.php)
 */
final class ErrorHandlerTest extends TestBase
{
    /**
     * A warning of a call that is silenced with `@` must not terminate Phan.
     * (Since PHP 8.0, error_reporting() is not 0 inside of `@`)
     */
    public function testSilencedWarningDoesNotTerminate(): void
    {
        $missing = __DIR__ . '/this_file_does_not_exist_' . \getmypid();
        // If the error handler treated this as a crash, the test run would end here.
        $this->assertFalse(@\file_get_contents($missing));
        $this->assertFalse(@\unlink($missing));
        $this->assertFalse(@\scandir($missing));
    }

    /**
     * The level of the error decides: inside of `@`, error_reporting() still includes the fatal error types.
     */
    public function testErrorReportingInsideSilencedExpression(): void
    {
        $level = @(static function (): int {
            return \error_reporting();
        })();
        $this->assertSame(0, $level & \E_WARNING);
        $this->assertSame(0, $level & \E_NOTICE);
        $this->assertSame(0, $level & \E_DEPRECATED);
    }
}
