<?php

declare(strict_types=1);

namespace App\Tests\Proxy;

use App\Proxy\RetryBudget;
use PHPUnit\Framework\TestCase;

final class RetryBudgetTest extends TestCase
{
    public function testDefaults(): void
    {
        $budget = new RetryBudget();

        $this->assertSame(5, $budget->getMaxAttempts());
        $this->assertSame(60, $budget->getMaxSeconds());
    }

    public function testStopsAtMaxAttempts(): void
    {
        $budget = new RetryBudget(3, 60);

        $this->assertTrue($budget->canAttempt(0, 0));
        $this->assertTrue($budget->canAttempt(2, 10));
        $this->assertFalse($budget->canAttempt(3, 10));
    }

    public function testStopsAtMaxSeconds(): void
    {
        $budget = new RetryBudget(5, 60);

        $this->assertTrue($budget->canAttempt(1, 59.9));
        $this->assertFalse($budget->canAttempt(1, 60));
        $this->assertFalse($budget->canAttempt(1, 61));
    }

    public function testRejectsInvalidConfiguration(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new RetryBudget(0, 60);
    }
}
