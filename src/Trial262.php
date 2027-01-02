<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\IncompleteEntries;

// Scratch code for one trial run of UAMS-Web/patches-pest-plugin-mutate#263. Never merged.
final class Trial262
{
    public static function count(int $n): int
    {
        $i = 0;

        while ($i < $n) {
            $i++;
        }

        return $i;
    }

    public static function isOn(): bool
    {
        return true;
    }
}
// Changed so the run has a file to mutate: set.
// Changed so the run has a file to mutate: unset.
