<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\IncompleteEntries\Tests\Support\Doubles;

use Statamic\Fieldtypes\Replicator;

/**
 * A field type built on Statamic's replicator under a handle of its own, standing in for a
 * page builder: its rows are replicator rows, but `$field->type()` is not `replicator`.
 */
class TestBuilderFieldtype extends Replicator
{
    /** @var string */
    protected static $handle = 'test_builder';
}
