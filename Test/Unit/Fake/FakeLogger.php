<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Test\Unit\Fake;

use Psr\Log\AbstractLogger;

/**
 * Keeps every record, so a test can assert what was logged and that nothing secret was.
 */
class FakeLogger extends AbstractLogger
{
    /** @var list<array{level: mixed, message: string, context: array<mixed>}> */
    public array $records = [];

    /**
     * Keeps the record with its level, message and context.
     *
     * @param mixed $level
     * @param string|\Stringable $message
     * @param array<mixed> $context
     * @return void
     */
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
    }

    /**
     * The records logged at warning level, in order.
     *
     * @return list<array{level: mixed, message: string, context: array<mixed>}>
     */
    public function warnings(): array
    {
        return array_values(array_filter($this->records, fn (array $record): bool => $record['level'] === 'warning'));
    }
}
