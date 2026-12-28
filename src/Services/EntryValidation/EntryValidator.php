<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\IncompleteEntries\Services\EntryValidation;

use Carbon\Carbon;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\MessageBag;
use Statamic\Entries\Entry as StatamicEntry;
use Statamic\Exceptions\FieldtypeNotFoundException;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Field;
use Statamic\Fields\Fields;
use Statamic\Fields\Validator;
use Statamic\Fieldtypes\Bard;
use Statamic\Fieldtypes\Grid;
use Statamic\Fieldtypes\Group;
use Statamic\Fieldtypes\Replicator;
use Throwable;

/**
 * Validates an entry against its blueprint the way the Control Panel does on save,
 * and reports which fields are visible under the blueprint's display conditions.
 *
 * Extracted from the Incomplete Published Entries dashboard widget (#275), so the
 * widget, its scheduled scan, and any other caller share one implementation of the
 * Control Panel's validation and condition logic.
 */
class EntryValidator
{
    /**
     * The condition keys in the order the editor tries them, from `KEYS` in Statamic's
     * field-conditions `Validator` (statamic/cms v6.37.0).
     *
     * @var list<string>
     */
    // Coverage reports no executed line for a constant initializer, so Pest marks these untested; ConditionKeyOrderTest asserts the order
    // @pest-mutate-ignore: RemoveArrayItem
    private const array EDITOR_CONDITION_KEYS = [
        'if',
        'if_any',
        'show_when',
        'show_when_any',
        'unless',
        'unless_any',
        'hide_when',
        'hide_when_any',
    ];

    /**
     * @param  CustomConditionEvaluator  $customConditions  Ports of the editor's custom field conditions
     */
    public function __construct(private readonly CustomConditionEvaluator $customConditions) {}

    /**
     * Validate an entry against its blueprint the way the Control Panel validates a save.
     *
     * Only the fields visible under the blueprint's display conditions are validated,
     * so a field an `if` or `unless` condition hides is never reported as missing.
     *
     * @param  StatamicEntry  $entry  Entry being checked against the blueprint
     * @param  Blueprint  $blueprint  Blueprint that defines fields, conditions, and rules
     * @return EntryValidationResult Validation errors, attribute labels, and the visible field handles
     */
    public function validate(
        StatamicEntry $entry,
        Blueprint $blueprint
    ): EntryValidationResult {
        // Gather raw and computed entry data for validation
        $values = $this->extractValues($entry);

        // Set blueprint parent so field resolution works correctly. The collection
        // shares one blueprint instance across its entries, so it may still be
        // parented to whichever entry resolved it last.
        $blueprint->setParent($entry);

        // Coerce legacy or malformed replicator shapes so Statamic preProcess does not throw
        $values = $this->sanitizeMalformedReplicatorValues($blueprint, $values);

        // Preprocess field values (same as CP)
        try {
            $blueprintFields = $blueprint->fields();

            /** @var Fields $fieldsWithValues */
            $fieldsWithValues = $blueprintFields->addValues($values);

            /** @var Fields $fields */
            $fields = $fieldsWithValues->preProcess();
        } catch (Throwable $throwable) {
            // Resolve collection for log context (may be null)
            /** @var \Statamic\Entries\Collection|null $entryCollection */
            $entryCollection = $entry->collection();

            Log::warning(
                'EntryValidator: field preProcess failed; treating entry as failing validation',
                [
                    'message' => $throwable->getMessage(),
                    'entryId' => $entry->id(),
                    // An entry with no collection fails in extractValues before this catch can run, so the collection is never null here
                    // @pest-mutate-ignore: RemoveNullSafeOperator
                    'collection' => $entryCollection?->handle(),
                    'exception' => $throwable::class,
                ]
            );

            // No field values could be read, so no field can be judged visible
            return new EntryValidationResult(
                errors: new MessageBag([
                    '__pre_process__' => [
                        __('Published entry data could not be read for validation. Fix malformed fields in the entry editor.'),
                    ],
                ]),
                attributes: [
                    '__pre_process__' => __('Entry data'),
                ],
                visibleFields: [],
            );
        }

        // Merge title, slug, and published into field values
        /** @var Collection<string, mixed> $fieldValues */
        $fieldValues = $fields->values();

        $mergedValues = $fieldValues->merge([
            'title' => $entry->value('title'),
            'slug' => $entry->slug(),
            'published' => $entry->published(),
        ])->all();

        // Only validate fields that are visible per their conditions (matches CP form submission).
        $visible = $this->filterToVisibleFields($mergedValues, $blueprint);
        $mergedValues = $visible['values'];

        // ---
        // Use merged values for validation without re-running preProcess (avoids Date fieldtype
        // expecting raw input and receiving preProcessed output, e.g. array without 'start').
        // ---
        $blueprintFields = $blueprint->fields();

        /** @var Fields $fields */
        $fields = $blueprintFields->addValues($mergedValues);

        // Resolve collection for validator replacement context
        /** @var \Statamic\Entries\Collection $collection */
        $collection = $entry->collection();

        // Build validator with entry context for replacement rules
        /** @var Validator $fieldsValidator */
        $fieldsValidator = $fields->validator();

        /** @var Validator $statamicValidator */
        $statamicValidator = $fieldsValidator
            ->withReplacements([
                'id' => $entry->id(),
                'collection' => $collection->handle(),
                'site' => $entry->locale(),
            ]);

        // Get underlying Laravel validator instance
        /** @var \Illuminate\Validation\Validator $laravelValidator */
        $laravelValidator = $statamicValidator->validator();

        // Capture validation errors and field labels for messages
        $errors = $laravelValidator->errors();

        // Get attribute names for error message display
        /** @var array<string, string> $attributes */
        $attributes = $statamicValidator->attributes();

        // Free locals before return
        unset(
            $fields,
            $laravelValidator,
            $mergedValues,
            $statamicValidator,
            $values
        );

        // Return errors, attribute names for display, and the visible field handles
        return new EntryValidationResult(
            errors: $errors,
            attributes: $attributes,
            visibleFields: $visible['visible'],
        );
    }

    /**
     * Normalize replicator field values (a replicator or a type built on it) that are not arrays of set rows
     * (each row needs a string `type`).
     * Legacy or imported content sometimes stores plain strings or lists of strings, which would make
     * Statamic's Replicator fieldtype throw during preProcess.
     *
     * @param  array<string, mixed>  $values  Raw merged entry values keyed by field handle (dot paths supported)
     * @return array<string, mixed> Same array with invalid replicator shapes replaced by valid empty lists or rows
     */
    public function sanitizeMalformedReplicatorValues(
        Blueprint $blueprint,
        array $values
    ): array {
        foreach ($blueprint->fields()->all() as $field) {
            /** @var Field $field */
            if ($this->nestedKind($field) !== 'replicator') {
                continue;
            }

            $handle = $this->fieldHandle($field);

            if (! Arr::has($values, $handle)) {
                continue;
            }

            $raw = Arr::get($values, $handle);

            // Anything that is not an array (null, '', a string, another scalar, an
            // object) is not a list of rows
            if (! \is_array($raw)) {
                Arr::set($values, $handle, []);

                continue;
            }

            $normalized = array_values(array_filter(
                $raw,
                static fn ($row): bool => \is_array($row)
                    && isset($row['type'])
                    && \is_string($row['type'])
            ));

            Arr::set($values, $handle, $normalized);
        }

        /** @var array<string, mixed> $values */
        return $values;
    }

    /**
     * Filter merged values to only include keys for fields that pass their display conditions.
     * Matches CP behavior where only visible fields are submitted and validated.
     *
     * @param  array<string, mixed>  $mergedValues  Preprocessed values merged with title, slug, and published
     * @param  Blueprint  $blueprint  Blueprint whose fields drive condition evaluation
     * @return array{values: array<string, mixed>, visible: list<string>} Values limited to visible field keys
     *                                                                    (and the rows, sets and groups they nest filtered
     *                                                                    by the fields' own conditions), plus the visible
     *                                                                    field handles
     */
    private function filterToVisibleFields(
        array $mergedValues,
        Blueprint $blueprint
    ): array {
        // Resolve all blueprint fields with current values
        $blueprintFields = $blueprint->fields();

        /** @var Fields $fieldsWithValues */
        $fieldsWithValues = $blueprintFields->addValues($mergedValues);

        /** @var Collection<string, Field> $fields */
        $fields = $fieldsWithValues->all();

        // Initialize array to store handles of fields that pass their display conditions
        $visibleHandles = [];

        // Hold the filtered values of fields that nest other fields (visible fields only per row)
        $filteredNestedValues = [];

        // Loop through each blueprint field and determine visibility
        foreach ($fields as $field) {
            // Get field handle for value lookup and key retention
            $handle = $this->fieldHandle($field);

            // Get this field's value from merged entry data
            $value = Arr::get($mergedValues, $handle);

            // ---
            // Nesting field (replicator or a type built on it, grid, group, Bard): only include when the
            // field's own conditions pass (e.g. title_options equals hero); then filter what it holds by
            // the display conditions of the fields inside it.
            // ---

            // Check if the field nests other fields and has an array value
            if (
                // Statamic's preProcess turns an empty nesting value into a list, and a field that nests nothing
                // gets the same visibility check on the other path, so `||` changes no result
                // @pest-mutate-ignore: BooleanAndToBooleanOr
                $this->nestedKind($field) !== null
                && \is_array($value)
            ) {
                // Check if the field's own conditions pass (e.g. title_options equals hero)
                if ($this->fieldPassesConditions($field, $mergedValues)) {
                    // Filter the nested fields to the visible ones only
                    $filteredNestedValues[$handle] = $this->filterNestedFieldValue(
                        $field,
                        $value
                    );

                    // Mark this field as visible (filtered nested values already applied)
                    $visibleHandles[] = $handle;
                }

                // Skip to next field (nesting branch already handled)
                continue;
            }

            // Check if the field passes its display conditions
            if ($this->fieldPassesConditions($field, $mergedValues)) {
                // Mark this field as visible
                $visibleHandles[] = $handle;
            }
        }

        // ---
        // Always keep title, slug, published; keep any key that is a visible field.
        // ---

        // Build list of keys to retain in merged values
        $allowedKeys = array_merge(
            $visibleHandles,
            ['title', 'slug', 'published']
        );

        // Restrict merged values to allowed keys only
        $filtered = Arr::only($mergedValues, $allowedKeys);

        // ---
        // Apply filtered nested values (each row had hidden fields removed).
        // ---

        // Apply each nesting field's filtered values into the result
        foreach ($filteredNestedValues as $handle => $nestedValue) {
            // Apply this field's filtered values to the result
            $filtered[$handle] = $nestedValue;
        }

        // Free locals before return
        unset($fields, $filteredNestedValues);

        // Return merged values restricted to visible fields, and the visible handles
        /** @var array<string, mixed> $filtered */
        return ['values' => $filtered, 'visible' => $visibleHandles];
    }

    /**
     * For a replicator field value (array of rows), filter each row to only include keys for
     * fields that pass their display conditions within that row. Recursively filters the fields
     * nested in a row (a replicator, grid, group or Bard field, e.g. items in a stacked block) so
     * conditional fields like button_url are only validated when visible.
     *
     * @param  array<int, array<string, mixed>>  $rows  Replicator rows (type, enabled, set field values)
     * @param  Field  $field  Parent replicator field from the blueprint
     * @return array<int, array<string, mixed>> Rows with keys removed for set fields that fail display conditions (nested
     *                                          fields filtered recursively)
     */
    public function filterReplicatorRowsToVisibleFields(array $rows, Field $field): array
    {
        // Get fieldtype (e.g. Replicator) to resolve set fields per row
        $fieldtype = $field->fieldtype();

        // ---
        // If fieldtype has no fields() method, return rows unchanged
        // ---

        // Check if the fieldtype does not support resolving set fields. Only replicator
        // fields reach this method, and a replicator fieldtype always has fields(), so
        // the guard never returns and `&&` is indistinguishable from `||`.
        // @pest-mutate-ignore: BooleanOrToBooleanAnd
        // @pest-mutate-ignore: RemoveEarlyReturn
        if (! is_object($fieldtype) || ! method_exists($fieldtype, 'fields')) {
            // Return rows unchanged when fieldtype has no fields
            return $rows;
        }

        // Initialize array to store filtered rows
        $filtered = [];

        // Loop through each replicator row and filter to visible set-field keys
        foreach ($rows as $index => $row) {
            // ---
            // Pass through rows without set type
            // ---

            // Check if the row has no set type
            if (! isset($row['type'])) {
                // Pass row through unchanged (no set type)
                $filtered[$index] = $row;

                // Skip to next row
                continue;
            }

            // Resolve fields for this set type
            $setType = $row['type'];

            // Get all set fields for this type and index
            /** @var Fields $setFieldsCollection */
            $setFieldsCollection = $fieldtype->fields($setType, $index);

            // Store filtered row at original index (type, _id, and enabled are always kept)
            $filtered[$index] = $this->filterRowToVisibleFields(
                $setFieldsCollection,
                $row,
                ['type', '_id', 'enabled']
            );
        }

        // Return filtered rows (visible set-field keys only per row)
        /** @var array<int, array<string, mixed>> $filtered */
        return $filtered;
    }

    /**
     * Which kind of nesting field this is, by the class of its fieldtype rather than by its handle,
     * so a fieldtype built on another one (a page builder on the replicator) is judged as its parent is.
     *
     * @param  Field  $field  Blueprint or set field
     * @return 'bard'|'grid'|'group'|'replicator'|null The kind, or null when the field nests no other fields
     */
    private function nestedKind(Field $field): ?string
    {
        // A field of a type nobody registered is not a nesting field. Statamic's own preProcess reports it,
        // and this check also runs before that, where an exception would escape the entry's error handling
        try {
            $fieldtype = $field->fieldtype();
        } catch (FieldtypeNotFoundException) {
            return null;
        }

        // Bard extends the replicator but holds a ProseMirror document, so it is asked first
        if ($fieldtype instanceof Bard) {
            return 'bard';
        }

        if ($fieldtype instanceof Replicator) {
            return 'replicator';
        }

        if ($fieldtype instanceof Grid) {
            return 'grid';
        }

        return $fieldtype instanceof Group ? 'group' : null;
    }

    /**
     * Filter the value of a nesting field to the fields visible under their display conditions.
     *
     * @param  Field  $field  The nesting field
     * @param  array<array-key, mixed>  $value  Its value
     * @return array<array-key, mixed> The value, unchanged when the field nests no other fields
     */
    public function filterNestedFieldValue(Field $field, array $value): array
    {
        /** @var array<int, array<string, mixed>> $value */
        return match ($this->nestedKind($field)) {
            'replicator' => $this->filterReplicatorRowsToVisibleFields($value, $field),
            'bard' => $this->filterBardNodesToVisibleFields($value, $field),
            'grid' => $this->filterGridRowsToVisibleFields($value, $field),
            'group' => $this->filterGroupValueToVisibleFields($value, $field),
            default => $value,
        };
    }

    /**
     * Filter the set nodes of a Bard value to the fields visible within each set. The text nodes
     * around them hold no fields and pass through.
     *
     * @param  array<array-key, mixed>  $nodes  ProseMirror nodes; a set keeps its field values under `attrs.values`
     * @param  Field  $field  The Bard field
     * @return array<array-key, mixed> The nodes, with hidden field values removed from each set
     */
    private function filterBardNodesToVisibleFields(array $nodes, Field $field): array
    {
        /** @var Bard $fieldtype */
        $fieldtype = $field->fieldtype();

        foreach ($nodes as $index => $node) {
            // Only a set node holding a typed set of values carries fields; anything else is left as it is
            $setType = data_get($node, 'type') === 'set' ? data_get($node, 'attrs.values.type') : null;
            if (! \is_string($setType)) {
                continue;
            }

            /** @var array<string, mixed> $values */
            $values = data_get($node, 'attrs.values');

            // The node's position in the document is the row index Statamic builds the set's fields with
            /** @var Fields $setFields */
            $setFields = $fieldtype->fields($setType, $index);

            data_set($nodes[$index], 'attrs.values', $this->filterRowToVisibleFields($setFields, $values, ['type', '_id', 'enabled']));
        }

        return $nodes;
    }

    /**
     * Filter each row of a grid to the fields visible within it.
     *
     * @param  array<array-key, mixed>  $rows  Grid rows
     * @param  Field  $field  The grid field
     * @return array<array-key, mixed> The rows, with hidden field values removed from each
     */
    private function filterGridRowsToVisibleFields(array $rows, Field $field): array
    {
        /** @var Grid $fieldtype */
        $fieldtype = $field->fieldtype();

        foreach ($rows as $index => $row) {
            // A row that is not a list of field values holds nothing to filter
            if (! \is_array($row)) {
                continue;
            }

            /** @var Fields $rowFields */
            $rowFields = $fieldtype->fields($index);

            $rows[$index] = $this->filterRowToVisibleFields($rowFields, $row, ['_id']);
        }

        return $rows;
    }

    /**
     * Filter the values of a group to the fields visible within it.
     *
     * @param  array<array-key, mixed>  $values  The group's field values
     * @param  Field  $field  The group field
     * @return array<array-key, mixed> The values, with hidden field values removed
     */
    private function filterGroupValueToVisibleFields(array $values, Field $field): array
    {
        /** @var Group $fieldtype */
        $fieldtype = $field->fieldtype();

        /** @var Fields $groupFields */
        $groupFields = $fieldtype->fields();

        return $this->filterRowToVisibleFields($groupFields, $values, []);
    }

    /**
     * Keep the keys of one row, grid row or group that belong to a visible field, and filter what each
     * visible nesting field inside it holds in the same way.
     *
     * @param  Fields  $rowFields  The fields the row holds
     * @param  array<array-key, mixed>  $row  The row's values
     * @param  list<string>  $alwaysKept  Keys kept whatever the fields say (set type, row id)
     * @return array<array-key, mixed> The row with the values of hidden fields removed
     */
    private function filterRowToVisibleFields(Fields $rowFields, array $row, array $alwaysKept): array
    {
        /** @var Collection<string, Field> $setFields */
        $setFields = $rowFields->all();

        // Conditions read the row's values by field handle
        /** @var array<string, mixed> $context */
        $context = $row;

        // Always keep the given keys; add handles that pass conditions
        $visibleHandles = $alwaysKept;

        // Loop through the fields and collect handles that pass conditions
        foreach ($setFields as $setField) {
            // Check if this field passes its conditions for this row
            if ($this->fieldPassesConditions($setField, $context)) {
                // Add this field's handle to visible set
                $visibleHandles[] = $this->fieldHandle($setField);
            }
        }

        // Keep only visible keys in this row
        $filteredRow = Arr::only($row, $visibleHandles);

        // Recursively filter the values of nesting fields (e.g. items in a stacked block).
        foreach ($setFields as $setField) {
            // Get field handle for row value lookup
            $handle = $this->fieldHandle($setField);

            // Check if this handle is not in the visible set (skip non-visible fields).
            // Strict, so numeric-string handles such as 10 and 1e1 stay distinct.
            if (! \in_array($handle, $visibleHandles, true)) {
                // Skip to next field (this one is not visible)
                continue;
            }

            // Get this field's value from the row
            $nestedValue = $row[$handle] ?? null;

            // Check if this field holds an array that may nest more fields
            if (\is_array($nestedValue)) {
                // Recursively filter it and assign result
                $filteredRow[$handle] = $this->filterNestedFieldValue($setField, $nestedValue);
            }
        }

        return $filteredRow;
    }

    /**
     * Return a field's handle as a string.
     *
     * @param  Field  $field  Blueprint or set field
     * @return string The field handle
     */
    public function fieldHandle(Field $field): string
    {
        // A blueprint can declare a numeric handle, and Field stores it unconverted
        $handleValue = $field->handle();

        return \is_scalar($handleValue) ? (string) $handleValue : '';
    }

    /**
     * Evaluate whether a field passes its display conditions (server-side, matches CP logic).
     *
     * @param  Field  $field  Blueprint field to evaluate
     * @param  array<string, mixed>  $values  Current context values (merged entry data)
     * @return bool True when the field is visible per its conditions
     */
    public function fieldPassesConditions(Field $field, array $values): bool
    {
        // Get display conditions from field config (if/unless/hide_when)
        $conditions = $field->conditions();

        // The editor judges a field on one block only: the first key in its order
        // that carries a value, the rest being ignored (#527)
        $blockKey = $this->editorConditionKey($conditions);

        // No block carries a value; the field is always visible
        if ($blockKey === null) {
            return true;
        }

        $nested = $conditions[$blockKey];

        // Show when the block passes vs show when it fails (unless/hide_when)
        $showOnPass = ! str_contains($blockKey, 'unless') && ! str_contains($blockKey, 'hide_when');

        // A block that is one string is a custom condition with no target field,
        // `custom ` prefix optional, which the editor evaluates on the sibling
        // values alone; a name it has no function for reads as hidden (#508)
        if (\is_string($nested)) {
            $name = str_starts_with($nested, 'custom ') ? substr($nested, \strlen('custom ')) : $nested;
            $passes = $this->evaluateCustomCondition($this->fieldHandle($field), $name, null, $values);

            return $showOnPass ? $passes : ! $passes;
        }

        // A block that is neither a string nor an array is malformed; skip it
        if (! \is_array($nested)) {
            return true;
        }

        /** @var array<string, string> $nested */
        // Evaluate block: any condition passes (OR) or all conditions pass (AND)
        $passes = str_contains($blockKey, '_any')
            ? $this->passesAnyConditions($nested, $values)
            : $this->passesAllConditions($nested, $values);

        // Invert for unless/hide_when
        return $showOnPass ? $passes : ! $passes;
    }

    /**
     * The condition key the editor judges a field on, or null when it has none.
     *
     * Mirrors `getConditions()` in Statamic's field-conditions `Validator`, which
     * takes the first key of its fixed order whose value is truthy in JavaScript
     * and ignores the others. So `null`, `false`, `''` and `0` are passed over,
     * while an empty array and the string `'0'` are taken, as JavaScript reads them.
     *
     * @param  array<array-key, mixed>  $conditions  The field's condition blocks, as Field::conditions() returns them
     * @return string|null The key to evaluate, or null when no block carries a value
     */
    private function editorConditionKey(array $conditions): ?string
    {
        return array_find(
            self::EDITOR_CONDITION_KEYS,
            fn (string $key): bool => \array_key_exists($key, $conditions)
                && ! \in_array($conditions[$key], [null, false, '', 0, 0.0], true)
        );
    }

    /**
     * Return true only when every condition in the map passes against the given values.
     *
     * @param  array<string, string>  $conditions  Map of field handle => rhs (e.g. 'not empty')
     * @param  array<string, mixed>  $values  Current context values
     * @return bool True when all conditions pass
     */
    private function passesAllConditions(array $conditions, array $values): bool
    {
        return array_all($conditions, fn (string $rhs, string $fieldHandle): bool => $this->evaluateCondition($fieldHandle, $rhs, $values));
    }

    /**
     * Return true when at least one condition in the map passes against the given values.
     *
     * @param  array<string, string>  $conditions  Map of field handle => rhs
     * @param  array<string, mixed>  $values  Current context values
     * @return bool True when at least one condition passes
     */
    private function passesAnyConditions(array $conditions, array $values): bool
    {
        return array_any($conditions, fn (string $rhs, string $fieldHandle): bool => $this->evaluateCondition($fieldHandle, $rhs, $values));
    }

    /**
     * Evaluate a single condition (field handle => rhs string) against values.
     *
     * @param  string  $fieldHandle  Field handle for the left-hand value
     * @param  string  $rhs  Right-hand side (e.g. "empty", "equals true", "not empty")
     * @param  array<string, mixed>  $values  Current context values
     * @return bool True when the condition passes
     */
    public function evaluateCondition(string $fieldHandle, string $rhs, array $values): bool
    {
        // Left-hand side: value for the field from the current context
        $lhs = Arr::get($values, $fieldHandle);

        // Normalize right-hand side by trimming whitespace
        $rhs = trim($rhs);

        // ---
        // Literals
        // ---

        // Check if the right-hand side is a bare "null", "true" or "false" literal
        if (
            // Strict and loose comparison of two non-numeric strings agree, so the flag changes no result
            // @pest-mutate-ignore: TrueToFalse
            \in_array($rhs, ['null', 'true', 'false'], true)
        ) {
            // Compare the way the editor's loose `==` does (#508)
            return $this->passesLiteralComparison($lhs, $rhs, equal: true);
        }

        // ---
        // Empty / not empty
        // ---

        // Determine whether the left-hand side is considered empty
        $empty = in_array($lhs, [null, '', []], true);

        // Check if the condition is "empty"
        if ($rhs === 'empty') {
            // Return whether lhs is empty
            return $empty;
        }

        // ---
        // equals (e.g. "equals true", "equals scheduled")
        // ---

        // Check if the condition is "equals <value>"
        if (preg_match('/^equals\s+(.+)$/s', $rhs, $m)) {
            // Extract and trim the target value from the match
            $target = trim($m[1]);

            // Check if the target is "empty" (the editor tests emptiness, not the word)
            if ($target === 'empty') {
                // Return whether lhs is empty
                return $empty;
            }

            // Check if the target is a "null", "true" or "false" literal
            if (
                // Strict and loose comparison of two non-numeric strings agree, so the flag changes no result
                // @pest-mutate-ignore: TrueToFalse
                \in_array($target, ['null', 'true', 'false'], true)
            ) {
                // Compare the way the editor's loose `==` does (#508)
                return $this->passesLiteralComparison($lhs, $target, equal: true);
            }

            // The editor hides a field when the value it compares is an object or array (#525)
            if (\is_array($lhs) || \is_object($lhs)) {
                return false;
            }

            // Compare lhs to target (loose)
            return $lhs == $target;
        }

        // Check if the condition is "not <value>" (e.g. "not empty")
        if (preg_match('/^not\s+(.+)$/s', $rhs, $m)) {
            // Extract and trim the target value from the match
            $target = trim($m[1]);

            // Check if the target is "empty" (special case for "not empty")
            if ($target === 'empty') {
                // Special case: not empty
                return ! $empty;
            }

            // Check if the target is a "null", "true" or "false" literal
            // Strict and loose comparison of two non-numeric strings agree, so the flag changes no result
            // @pest-mutate-ignore: TrueToFalse
            if (\in_array($target, ['null', 'true', 'false'], true)) {
                // Compare the way the editor's loose `!=` does (#508)
                return $this->passesLiteralComparison($lhs, $target, equal: false);
            }

            // The editor hides a field when the value it compares is an object or array (#525)
            if (\is_array($lhs) || \is_object($lhs)) {
                return false;
            }

            // Compare lhs to target (not equal, loose)
            return $lhs != $target;
        }

        // Check if the condition is "contains_any" (comma-separated options)
        if (preg_match('/^contains_any\s+(.+)$/s', $rhs, $m)) {
            // Parse comma-separated options and trim each
            $options = array_map(trim(...), explode(',', $m[1]));

            // Check if the left-hand side is an array (intersect with options)
            if (\is_array($lhs)) {
                /** @var array<array-key, scalar> $lhs */
                // True when lhs array intersects any option
                return array_intersect($lhs, $options) !== [];
            }

            // Coerce lhs to string for matching (null and scalars only; array branch returned above)
            $lhsString = \is_scalar($lhs) || $lhs === null ? (string) $lhs : '';

            // Treat lhs as string and check if it matches any option (regex)
            return (bool) preg_match('/'.implode('|', array_map(preg_quote(...), $options)).'/i', $lhsString);
        }

        // Check if the condition is "contains" (single value or substring)
        if (preg_match('/^contains\s+(.+)$/s', $rhs, $m)) {
            // Extract and trim the needle from the match
            $needle = trim($m[1]);

            // Check if the left-hand side is an array (needle in array)
            if (\is_array($lhs)) {
                // True when needle is in lhs array
                return \in_array($needle, $lhs);
            }

            // Coerce lhs to string for substring check (null and scalars only; array branch returned above)
            $lhsString = \is_scalar($lhs) || $lhs === null ? (string) $lhs : '';

            // True when lhs string contains needle
            return str_contains($lhsString, $needle);
        }

        // Check if the condition is a custom one registered in resources/js/conditions
        if (preg_match('/^custom\s+(.*)$/s', $rhs, $m)) {
            return $this->evaluateCustomCondition($fieldHandle, $m[1], $lhs, $values);
        }

        // The editor reads a bare value as `equals`, so an object or array hides the field (#525)
        if (\is_array($lhs) || \is_object($lhs)) {
            return false;
        }

        // Default: loose equality
        return $lhs == $rhs;
    }

    /**
     * Compare a value with a `null`, `true` or `false` literal as the editor does.
     *
     * Statamic's condition validator turns an empty string into null, hides the
     * field when the value is an object or array, and otherwise applies
     * JavaScript's loose `==`: null equals only null, a boolean equals itself,
     * and a number or string is read as a number against 1 or 0, so `'1'`
     * equals `true` and `'on'` equals neither.
     *
     * @param  mixed  $lhs  The value of the field the condition is keyed on
     * @param  string  $literal  `null`, `true` or `false`
     * @param  bool  $equal  True for `==` (`equals` or a bare literal), false for `!=` (`not`)
     * @return bool True when the condition passes
     */
    private function passesLiteralComparison(mixed $lhs, string $literal, bool $equal): bool
    {
        // The editor hides a field when the value it compares is an object or array
        if (\is_array($lhs) || \is_object($lhs)) {
            return false;
        }

        // The editor reads an unanswered field as null
        if ($lhs === '') {
            $lhs = null;
        }

        $matches = match (true) {
            // null equals only null; true and false never equal null
            $literal === 'null', $lhs === null => $literal === 'null' && $lhs === null,
            // A boolean compares as itself
            \is_bool($lhs) => $lhs === ($literal === 'true'),
            // A number or string compares as a number against 1 or 0
            default => $this->jsNumber($lhs) === ($literal === 'true' ? 1.0 : 0.0),
        };

        return $equal ? $matches : ! $matches;
    }

    /**
     * Read a scalar as JavaScript's `Number()` does, NAN where it reads NaN.
     */
    private function jsNumber(mixed $value): float
    {
        // An int or float that falls through is read as its numeric string and gives the same number, so neither `&&` nor a missing return changes a result
        // @pest-mutate-ignore: BooleanOrToBooleanAnd
        // @pest-mutate-ignore: RemoveEarlyReturn
        if (\is_int($value) || \is_float($value)) {
            // The declared float return type widens an int, so the cast changes no result
            // @pest-mutate-ignore: RemoveDoubleCast
            return (float) $value;
        }

        // The editor trims a string value before comparing it
        // Only a numeric-literal string reaches here (null, boolean, array, object, int and float return earlier), so the cast and the fallback cannot differ
        // @pest-mutate-ignore: RemoveStringCast
        // @pest-mutate-ignore: EmptyStringToNotEmpty
        $string = trim(\is_scalar($value) ? (string) $value : '');

        // Coverage reports no executed line for this match head, so Pest marks the mutant untested; the arms are asserted one by one
        // @pest-mutate-ignore: TrueToFalse
        return match (true) {
            // Number('') is 0
            $string === '' => 0.0,
            preg_match('/^[+-]?(\d+\.?\d*|\.\d+)(e[+-]?\d+)?$/i', $string) === 1 => (float) $string,
            // The declared float return type widens an int, so the cast changes no result
            // @pest-mutate-ignore: RemoveDoubleCast
            preg_match('/^0x[0-9a-f]+$/i', $string) === 1 => (float) hexdec($string),
            // The declared float return type widens an int, so the cast changes no result
            // @pest-mutate-ignore: RemoveDoubleCast
            preg_match('/^0b[01]+$/i', $string) === 1 => (float) bindec($string),
            // The declared float return type widens an int, so the cast changes no result
            // @pest-mutate-ignore: RemoveDoubleCast
            preg_match('/^0o[0-7]+$/i', $string) === 1 => (float) octdec($string),
            // Anything else, Infinity included, can equal neither 1 nor 0
            default => NAN,
        };
    }

    /**
     * Evaluate a `custom <name>:<params>` condition the way the editor does.
     *
     * The name ends at the first colon and the params run to the next one, each
     * split on commas and trimmed, as Statamic's condition validator parses them. A
     * name {@see CustomConditionEvaluator} does not port reads as hidden, which is
     * what the editor does with an unregistered one, and is logged so it is seen.
     *
     * @param  string  $fieldHandle  The field the condition is keyed on
     * @param  string  $condition  The condition after `custom `, e.g. `selectionCount:lt,6`
     * @param  mixed  $target  The value of the field the condition is keyed on
     * @param  array<string, mixed>  $values  Current context values
     * @return bool True when the condition passes
     */
    private function evaluateCustomCondition(string $fieldHandle, string $condition, mixed $target, array $values): bool
    {
        $parts = explode(':', $condition);
        $name = $parts[0];
        $params = ($parts[1] ?? '') === '' ? [] : array_map(trim(...), explode(',', $parts[1]));

        $passes = $this->customConditions->evaluate($name, $params, $target, $values);

        if ($passes === null) {
            Log::warning(
                'EntryValidator: custom field condition has no server-side port; treating the field as hidden',
                [
                    'condition' => $name,
                    'field' => $fieldHandle,
                ]
            );

            return false;
        }

        return $passes;
    }

    /**
     * Extract entry values for validation (mirrors ExtractsFromEntryFields).
     *
     * @param  StatamicEntry  $entry  Entry whose data and origin chain supply values
     * @return array<string, mixed> Merged data and computed values, plus structure parent and dated `date` when
     *                              the collection requires them
     */
    public function extractValues(
        StatamicEntry $entry
    ): array {
        // Merge data from this entry and all origins (localization chain)
        $values = collect();

        // Start with this entry and walk origins
        $target = $entry;

        // Loop through this entry and all origins to merge data (localization chain)
        while ($target !== null) {
            // Resolve this target's raw and computed data collections
            /** @var Collection<string, mixed> $targetData */
            $targetData = $target->data();

            /** @var Collection<string, mixed> $targetComputedData */
            $targetComputedData = $target->computedData();

            // Merge this target's data and computed data into values (later overrides earlier)
            $values = $targetData->merge($targetComputedData)->merge($values);

            // Move to origin for next iteration
            /** @var StatamicEntry|null $target */
            $target = $target->origin();
        }

        // Convert collection to plain array for validation
        /** @var array<string, mixed> $values */
        $values = $values->all();

        // ---
        // Add structure parent when entry is in a structure
        // ---

        // Check if the entry belongs to a structure (add parent for validation)
        if ($entry->hasStructure()) {
            // Resolve structure parent entry (may be null when entry is a root)
            /** @var StatamicEntry|null $structureParent */
            $structureParent = $entry->parent();

            // Set parent to structure parent id (filter null)
            $values['parent'] = array_filter([$structureParent?->id()]);

            // ---
            // Use explicit parent value when revisions are enabled
            // ---

            // Check if revisions are enabled and entry has an explicit parent value
            if (
                $entry->revisionsEnabled()
                && ($parent = $entry->get('parent')) !== null
            ) {
                // Override parent with explicit stored value
                $values['parent'] = [$parent];
            }
        }

        // ---
        // Add date in format expected by blueprint when collection is dated
        // ---

        // Resolve collection to check whether it is dated
        /** @var \Statamic\Entries\Collection $collection */
        $collection = $entry->collection();

        // Check if the collection is dated (add date in blueprint-expected format)
        if ($collection->dated()) {
            // Resolve the entry date for formatting
            /** @var Carbon $entryDate */
            $entryDate = $entry->date();

            // Get date as Y-m-d H:i:s
            $datetime = $entryDate->toDateTimeString();

            // Use date-only when entry has no time
            $datetime = $entry->hasTime() ? $datetime : substr($datetime, 0, 10);

            // Add date to values for validation
            $values['date'] = $datetime;
        }

        // Capture result before unsetting
        $result = $values;

        // Free locals before return
        unset($target, $values);

        // Return merged entry values for validation
        return $result;
    }
}
