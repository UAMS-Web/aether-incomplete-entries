<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\IncompleteEntries\Tests\Support\Arch;

/**
 * A class that calls a debug function, so the architecture test's debug rule can show its
 * matcher sees one. Never instantiated or called.
 */
final class DebugCallFixture
{
    /**
     * Dump a value, the call the debug rule forbids in `src/`.
     *
     * @param  mixed  $value  Anything
     */
    public function inspect(mixed $value): void
    {
        var_dump($value);
    }
}
