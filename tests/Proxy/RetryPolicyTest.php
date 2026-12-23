<?php

declare(strict_types=1);

namespace App\Tests\Proxy;

use App\Proxy\RetryPolicy;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class RetryPolicyTest extends TestCase
{
    public function testAttemptCountingGivesUpAfterMaxAttempts(): void
    {
        $sleeps = [];
        $attempts = [];
        $policy = new RetryPolicy(3, static function (float $seconds) use (&$sleeps): void {
            $sleeps[] = $seconds;
        });

        $caught = null;
        try {
            $policy->run(
                static function (int $attempt) use (&$attempts): never {
                    $attempts[] = $attempt;
                    throw new \RuntimeException('boom');
                },
                static function (): void {
                },
            );
        } catch (\RuntimeException $exception) {
            $caught = $exception;
        }

        $this->assertNotNull($caught);
        $this->assertSame('Retry attempts exhausted.', $caught->getMessage());
        $this->assertInstanceOf(\RuntimeException::class, $caught->getPrevious());
        $this->assertSame([1, 2, 3], $attempts);
        $this->assertSame([5.0, 10.0], $sleeps);
    }

    public function test403And429WaitLongerThanOtherFailures(): void
    {
        foreach ([403, 429] as $status) {
            $sleeps = [];
            $policy = new RetryPolicy(2, static function (float $seconds) use (&$sleeps): void {
                $sleeps[] = $seconds;
            });

            try {
                $policy->run(
                    static function () use ($status): never {
                        throw RequestException::create(
                            new Request('POST', 'https://www.immobilienscout24.at/portal/graphql'),
                            new Response($status),
                        );
                    },
                    static function (): void {
                    },
                );
                $this->fail('Expected retry exhaustion.');
            } catch (\RuntimeException) {
            }

            // 403/429 waits 30 * attempt, not 5 * attempt.
            $this->assertSame([30.0], $sleeps);
            $this->assertSame(30.0, $policy->delaySeconds(1, $status));
            $this->assertSame(60.0, $policy->delaySeconds(2, $status));
            $this->assertSame(5.0, $policy->delaySeconds(1, 500));
            $this->assertSame(5.0, $policy->delaySeconds(1, null));
        }
    }

    public function testReturnsOnSuccessAfterRetryWithInjectedSleep(): void
    {
        $sleeps = [];
        $policy = new RetryPolicy(3, static function (float $seconds) use (&$sleeps): void {
            $sleeps[] = $seconds;
        });
        $failures = 0;

        $result = $policy->run(
            static function (int $attempt) use (&$failures): string {
                if ($attempt < 2) {
                    $failures++;
                    throw new \RuntimeException('transient');
                }

                return 'ok';
            },
            static function (): void {
            },
        );

        $this->assertSame('ok', $result);
        $this->assertSame(1, $failures);
        $this->assertSame([5.0], $sleeps);
    }

    public function testPauseUsesInjectedRandomAndSleep(): void
    {
        $sleeps = [];
        $policy = new RetryPolicy(3, static function (float $seconds) use (&$sleeps): void {
            $sleeps[] = $seconds;
        }, new FixedRandomSource([0.5]));

        $policy->pause(2.0, 4.0);

        $this->assertSame([3.0], $sleeps);
    }

    public function testRejectsInvalidMaxAttempts(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new RetryPolicy(0);
    }
}
