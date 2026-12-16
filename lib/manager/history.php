<?php

/**
 * Helpers for the history of table manager datasets (snapshots, comparison, output).
 *
 * @package redaxo\yform\manager
 */
class rex_yform_manager_history
{
    /**
     * Field types which only log the saving itself. They are ignored when deciding whether a dataset has changed.
     *
     * @var list<string>
     */
    public const IGNORED_FIELD_TYPES = ['datestamp', 'be_user'];

    /** Above this number of words per value the word based diff is skipped. */
    private const DIFF_MAX_WORDS = 2000;

    /** @var array<string, string> */
    private const FIELD_TYPE_ICONS = [
        'be_link' => 'fa-link',
        'be_manager_relation' => 'fa-database',
        'be_media' => 'fa-photo-film',
        'be_table' => 'fa-table',
        'be_user' => 'fa-user',
        'checkbox' => 'fa-square-check',
        'choice' => 'fa-list-check',
        'custom_link' => 'fa-link',
        'date' => 'fa-calendar',
        'datestamp' => 'fa-calendar-day',
        'datetime' => 'fa-calendar-day',
        'email' => 'fa-at',
        'generate_key' => 'fa-key',
        'integer' => 'fa-hashtag',
        'ip' => 'fa-network-wired',
        'number' => 'fa-hashtag',
        'php' => 'fa-code',
        'prio' => 'fa-arrow-up-1-9',
        'signature' => 'fa-signature',
        'time' => 'fa-clock',
        'upload' => 'fa-upload',
        'uuid' => 'fa-key',
    ];

    private const FIELD_TYPE_ICON_DEFAULT = 'fa-font';

    /** @var array<int, array<string, string>> */
    private static array $snapshotValues = [];

    /**
     * Returns the field values stored for a history entry.
     *
     * @return array<string, string>
     */
    public static function getSnapshotValues(int $historyId): array
    {
        if (!isset(self::$snapshotValues[$historyId])) {
            $values = [];
            $rows = rex_sql::factory()->getArray(
                sprintf('SELECT `field`, `value` FROM %s WHERE history_id = :id', rex::getTable('yform_history_field')),
                ['id' => $historyId],
            );
            foreach ($rows as $row) {
                $values[(string) $row['field']] = (string) $row['value'];
            }

            // keep the request cache small, long lists only need the entries next to each other
            if (count(self::$snapshotValues) > 100) {
                self::$snapshotValues = [];
            }
            self::$snapshotValues[$historyId] = $values;
        }

        return self::$snapshotValues[$historyId];
    }

    /**
     * Returns the latest history entry of a dataset.
     *
     * @return array{id: int, action: string}|null
     */
    public static function getLatestSnapshot(string $tableName, int $datasetId): ?array
    {
        $rows = rex_sql::factory()->getArray(
            sprintf('SELECT id, `action` FROM %s WHERE table_name = :table AND dataset_id = :dataset ORDER BY id DESC LIMIT 1', rex::getTable('yform_history')),
            ['table' => $tableName, 'dataset' => $datasetId],
        );

        if (!isset($rows[0])) {
            return null;
        }

        return ['id' => (int) $rows[0]['id'], 'action' => (string) $rows[0]['action']];
    }

    /**
     * Compares two sets of snapshot values.
     *
     * Values missing on one side are fields that were empty (`null`) or did not exist at that time, a history entry cannot tell these cases apart.
     * So a value which is only available in `$new` is reported as "added" (not recorded in the old version).
     * A value which is only available in `$old` is reported as "removed" if the field does not exist anymore, otherwise as "changed".
     *
     * @param array<string, string> $old
     * @param array<string, string> $new
     * @param list<string> $currentFieldNames names of the value fields the table currently has
     * @return array{changed: list<string>, added: list<string>, removed: list<string>, unchanged: list<string>}
     */
    public static function compare(array $old, array $new, array $currentFieldNames): array
    {
        $result = ['changed' => [], 'added' => [], 'removed' => [], 'unchanged' => []];

        foreach ($new as $name => $value) {
            $name = (string) $name;
            if (!array_key_exists($name, $old)) {
                $result['' !== $value ? 'added' : 'unchanged'][] = $name;
            } elseif ($old[$name] !== $value) {
                $result['changed'][] = $name;
            } else {
                $result['unchanged'][] = $name;
            }
        }

        foreach ($old as $name => $value) {
            $name = (string) $name;
            if (array_key_exists($name, $new)) {
                continue;
            }

            if (!in_array($name, $currentFieldNames, true)) {
                $result['removed'][] = $name;
            } elseif ('' !== $value) {
                $result['changed'][] = $name;
            } else {
                $result['unchanged'][] = $name;
            }
        }

        return $result;
    }

    /**
     * Like compare() for the current fields of a table, but without unchanged fields.
     *
     * Differences in fields which only log the saving itself (see IGNORED_FIELD_TYPES) are reported separately as "automatic".
     *
     * @param array<string, string> $old
     * @param array<string, string> $new
     * @return array{changed: list<string>, added: list<string>, removed: list<string>, automatic: list<string>}
     */
    public static function getChanges(array $old, array $new, rex_yform_manager_table $table): array
    {
        $fieldNames = [];
        $automaticFields = [];
        foreach ($table->getValueFields() as $field) {
            $fieldNames[] = $field->getName();
            if (in_array($field->getTypeName(), self::IGNORED_FIELD_TYPES, true)) {
                $automaticFields[] = $field->getName();
            }
        }

        $diff = self::compare($old, $new, $fieldNames);

        $changes = ['changed' => [], 'added' => [], 'removed' => [], 'automatic' => []];
        foreach (['changed', 'added', 'removed'] as $type) {
            foreach ($diff[$type] as $name) {
                $changes[in_array($name, $automaticFields, true) ? 'automatic' : $type][] = $name;
            }
        }

        return $changes;
    }

    /**
     * Checks for differences, ignoring the fields which only log the saving itself (see IGNORED_FIELD_TYPES).
     *
     * @param array<string, string> $old
     * @param array<string, string> $new
     */
    public static function hasRelevantChanges(array $old, array $new, rex_yform_manager_table $table): bool
    {
        $changes = self::getChanges($old, $new, $table);

        return [] !== $changes['changed'] || [] !== $changes['added'] || [] !== $changes['removed'];
    }

    /**
     * Short textual summary of a comparison for list columns, e.g. "3 (+1 new, −1 removed, +1 automatic)".
     *
     * @param array{changed: list<string>, added: list<string>, removed: list<string>, automatic: list<string>} $changes
     */
    public static function formatChanges(array $changes): string
    {
        $details = [];
        if ([] !== $changes['added']) {
            $details[] = '+' . count($changes['added']) . ' ' . rex_i18n::msg('yform_history_diff_added');
        }
        if ([] !== $changes['removed']) {
            $details[] = '−' . count($changes['removed']) . ' ' . rex_i18n::msg('yform_history_diff_removed');
        }
        if ([] !== $changes['automatic']) {
            $details[] = '+' . count($changes['automatic']) . ' ' . rex_i18n::msg('yform_history_diff_automatic');
        }

        $title = implode(', ', array_merge($changes['changed'], $changes['added'], $changes['removed'], $changes['automatic']));

        return '<span data-toggle="tooltip" data-placement="top" title="' . rex_escape($title) . '">' . count($changes['changed']) . ([] !== $details ? ' (' . implode(', ', $details) . ')' : '') . '</span>';
    }

    /**
     * Returns the value of a field formatted for output (HTML).
     */
    public static function getFieldListValue(rex_yform_manager_field $field, string $value, rex_yform_manager_table $table): string
    {
        $class = 'rex_yform_value_' . $field->getTypeName();

        if (in_array($field->getTypeName(), ['text', 'textarea'], true) || !is_callable([$class, 'getListValue'])) {
            return nl2br(rex_escape($value));
        }

        try {
            $listValue = (string) $class::getListValue([
                'value' => $value,
                'subject' => $value,
                'field' => $field->getName(),
                'params' => [
                    'field' => $field->toArray(),
                    'fields' => $table->getFields(),
                ],
            ]);
        } catch (Throwable $e) {
            $listValue = '';
        }

        // some types need the data list for their output and return nothing without it
        if ('' === $listValue && '' !== $value) {
            return rex_escape($value);
        }

        return $listValue;
    }

    /**
     * Returns an icon (HTML) representing the type of a field.
     */
    public static function getFieldTypeIcon(rex_yform_manager_field $field): string
    {
        $type = (string) $field->getTypeName();
        $icon = self::FIELD_TYPE_ICONS[$type] ?? self::FIELD_TYPE_ICON_DEFAULT;

        if ('choice' === $type && 1 == $field->getElement('expanded')) {
            $icon = 1 == $field->getElement('multiple') ? 'fa-square-check' : 'fa-circle-dot';
        }

        return '<i class="rex-icon ' . $icon . '" data-toggle="tooltip" data-placement="top" title="' . rex_escape(rex_i18n::msg('yform_manager_type_name') . ': ' . $type) . '"></i>';
    }

    /**
     * Word based diff of two texts. Returns HTML showing `$new` with words missing in `$old` marked as inserted (`<ins>`) and words only available in `$old` marked as deleted (`<del>`).
     */
    public static function diffToHtml(string $old, string $new): string
    {
        $oldWords = preg_split('/\s+/', $old, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $newWords = preg_split('/\s+/', $new, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if (count($oldWords) > self::DIFF_MAX_WORDS || count($newWords) > self::DIFF_MAX_WORDS) {
            return '<ins>' . nl2br(rex_escape($new)) . '</ins>';
        }

        $html = [];
        foreach (self::diff($oldWords, $newWords) as $part) {
            if (!is_array($part)) {
                $html[] = rex_escape($part);
                continue;
            }

            if ([] !== $part['d']) {
                $html[] = '<del>' . rex_escape(implode(' ', $part['d'])) . '</del>';
            }
            if ([] !== $part['i']) {
                $html[] = '<ins>' . rex_escape(implode(' ', $part['i'])) . '</ins>';
            }
        }

        return implode(' ', $html);
    }

    /**
     * Diff of two word lists, based on "simplediff" by Paul Butler (https://github.com/paulgb/simplediff, zlib/libpng license).
     *
     * @param list<string> $old
     * @param list<string> $new
     * @return list<string|array{d: list<string>, i: list<string>}> unchanged words as strings, differences as arrays with the deleted (d) and inserted (i) words
     */
    public static function diff(array $old, array $new): array
    {
        if ([] === $old && [] === $new) {
            return [];
        }

        $matrix = [];
        $maxLength = 0;
        $oldStart = 0;
        $newStart = 0;

        foreach ($old as $oldIndex => $word) {
            foreach (array_keys($new, $word, true) as $newIndex) {
                $length = ($matrix[$oldIndex - 1][$newIndex - 1] ?? 0) + 1;
                $matrix[$oldIndex][$newIndex] = $length;

                if ($length > $maxLength) {
                    $maxLength = $length;
                    $oldStart = $oldIndex + 1 - $length;
                    $newStart = $newIndex + 1 - $length;
                }
            }

            // only the previous row is needed
            unset($matrix[$oldIndex - 1]);
        }

        if (0 === $maxLength) {
            return [['d' => $old, 'i' => $new]];
        }

        return array_merge(
            self::diff(array_slice($old, 0, $oldStart), array_slice($new, 0, $newStart)),
            array_slice($new, $newStart, $maxLength),
            self::diff(array_slice($old, $oldStart + $maxLength), array_slice($new, $newStart + $maxLength)),
        );
    }
}
