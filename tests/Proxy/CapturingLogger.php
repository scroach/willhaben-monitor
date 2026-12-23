<?php

declare(strict_types=1);

namespace App\Tests\Proxy;

use Psr\Log\AbstractLogger;

final class CapturingLogger extends AbstractLogger
{
    /**
     * @var list<array{level: mixed, message: string, context: array<mixed>}>
     */
    public array $records = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = [
            'level' => $level,
            'message' => (string) $message,
            'context' => $context,
        ];
    }

    /**
     * @return list<string>
     */
    public function messages(): array
    {
        return array_map(
            static fn (array $record): string => $record['message'].' '.json_encode($record['context']),
            $this->records,
        );
    }

    public function contains(string $needle): bool
    {
        foreach ($this->messages() as $message) {
            if (str_contains($message, $needle)) {
                return true;
            }
        }

        return false;
    }
}
