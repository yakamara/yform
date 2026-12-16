<?php

/**
 * Content of the history modal: values of a history entry, compared to the current state of the dataset.
 *
 * @var rex_fragment $this
 * @psalm-scope-this rex_fragment
 */

/** @var rex_yform_manager_table $table */
$table = $this->getVar('table');
/** @var array{id: int|string, dataset_id: int|string, action: string, user: string, timestamp: string} $history */
$history = $this->getVar('history');
/** @var rex_yform_manager_dataset|null $dataset the current dataset, null if it does not exist anymore */
$dataset = $this->getVar('dataset');
/** @var string $restoreUrl */
$restoreUrl = $this->getVar('restoreUrl', '');

/** @var array{id: int|string, timestamp: string}|null $previous the history entry before this one, null if there is none */
$previous = $this->getVar('previous');
/** @var array{previous?: string, current?: string} $viewUrls urls of this modal content per comparison */
$viewUrls = $this->getVar('viewUrls', []);
/** @var string $compare "previous": changes made by this entry, "current": differences to the current state of the dataset */
$compare = 'previous' === $this->getVar('compare') && $previous ? 'previous' : 'current';

$historyValues = rex_yform_manager_history::getSnapshotValues((int) $history['id']);
$currentValues = $dataset ? $dataset->getSnapshotData() : null;
$previousValues = $previous ? rex_yform_manager_history::getSnapshotValues((int) $previous['id']) : null;
$historyDate = rex_escape((new DateTime($history['timestamp']))->format('d.m.Y H:i:s'));

// old on the left, new on the right; the differences are marked in the new version
if ('previous' === $compare) {
    $oldValues = $previousValues ?? [];
    $newValues = $historyValues;
    $columns = [rex_escape((new DateTime($previous['timestamp'] ?? ''))->format('d.m.Y H:i:s')), $historyDate];
} else {
    $oldValues = $historyValues;
    $newValues = $currentValues;
    $columns = [$historyDate, rex_i18n::msg('yform_history_dataset_current')];
}

// number of differences per comparison, null if there is nothing to compare with
$countChanges = static function (?array $old, ?array $new) use ($table): ?int {
    if (null === $old || null === $new) {
        return null;
    }

    return array_sum(array_map('count', rex_yform_manager_history::getChanges($old, $new, $table)));
};
$tabs = [
    'previous' => ['label' => rex_i18n::msg('yform_history_diff_to_previous'), 'count' => $countChanges($previousValues, $historyValues), 'enabled' => null !== $previousValues],
    'current' => ['label' => rex_i18n::msg('yform_history_diff_to_current'), 'count' => $countChanges($historyValues, $currentValues), 'enabled' => true],
];

$fields = $table->getValueFields();
$noValue = '<span class="text-muted">–</span>';

$fieldHead = static function (rex_yform_manager_field $field): string {
    return rex_yform_manager_history::getFieldTypeIcon($field) . ' ' . rex_escape(rex_i18n::translate($field->getLabel()));
};
$unknownFieldHead = static function (string $name): string {
    return '<i class="rex-icon fa-question" data-toggle="tooltip" data-placement="top" title="' . rex_escape(rex_i18n::msg('yform_manager_type_name') . ': ' . rex_i18n::msg('yform_manager_type_unknown')) . '"></i> ' . rex_escape($name);
};

$groups = [];

if (null === $newValues) {
    // dataset does not exist anymore, so there is nothing to compare with
    $rows = '';
    foreach ($oldValues as $name => $value) {
        $field = $fields[$name] ?? null;
        $rows .= '
            <tr>
                <th>' . ($field ? $fieldHead($field) : $unknownFieldHead($name)) . '</th>
                <td>' . ($field ? rex_yform_manager_history::getFieldListValue($field, $value, $table) : nl2br(rex_escape($value))) . '</td>
            </tr>';
    }

    $groups['values'] = ['icon' => 'fa-clock-rotate-left', 'count' => count($oldValues), 'rows' => $rows, 'open' => true];
    $columns = [$historyDate];
} else {
    $groups = [
        'changed' => ['icon' => 'fa-not-equal', 'count' => 0, 'rows' => '', 'open' => true],
        'automatic' => ['icon' => 'fa-gears', 'count' => 0, 'rows' => '', 'open' => false],
        'added' => ['icon' => 'fa-plus', 'count' => 0, 'rows' => '', 'open' => false],
        'removed' => ['icon' => 'fa-minus', 'count' => 0, 'rows' => '', 'open' => false],
        'unchanged' => ['icon' => 'fa-equals', 'count' => 0, 'rows' => '', 'open' => false],
    ];

    $groupOfField = [];
    foreach (rex_yform_manager_history::compare($oldValues, $newValues, array_keys($fields)) as $group => $names) {
        foreach ($names as $name) {
            $groupOfField[$name] = $group;
        }
    }

    foreach ($fields as $name => $field) {
        if (!isset($groupOfField[$name])) {
            // neither a current nor a historic value
            continue;
        }

        $group = $groupOfField[$name];
        $isChanged = 'changed' === $group;
        if ('unchanged' !== $group && in_array($field->getTypeName(), rex_yform_manager_history::IGNORED_FIELD_TYPES, true)) {
            // differences in fields which only log the saving itself
            $group = 'automatic';
        }
        $hasCurrent = array_key_exists($name, $newValues);
        $hasHistory = array_key_exists($name, $oldValues);

        if ($hasHistory) {
            $historic = rex_yform_manager_history::getFieldListValue($field, $oldValues[$name], $table);
            if ('' === $historic) {
                $historic = $noValue;
            }
        } else {
            $historic = '<em class="text-muted">' . rex_i18n::msg('yform_history_diff_not_yet_existing') . '</em>';
        }

        if (!$hasCurrent) {
            $current = $noValue;
        } elseif ($isChanged && $hasHistory && in_array($field->getTypeName(), ['text', 'textarea'], true)) {
            // word based diff from the historic to the current value
            $current = rex_yform_manager_history::diffToHtml($oldValues[$name], $newValues[$name]);
        } else {
            $current = rex_yform_manager_history::getFieldListValue($field, $newValues[$name], $table);
            if ('' === $current) {
                $current = $noValue;
            } elseif ($isChanged) {
                $current = '<span class="diff">' . $current . '</span>';
            }
        }

        ++$groups[$group]['count'];
        $groups[$group]['rows'] .= '
            <tr>
                <th>' . $fieldHead($field) . '</th>
                <td>' . $historic . '</td>
                <td>' . $current . '</td>
            </tr>';
    }

    // values of fields which do not exist anymore
    foreach ($groupOfField as $name => $group) {
        if (isset($fields[$name])) {
            continue;
        }

        ++$groups['removed']['count'];
        $groups['removed']['rows'] .= '
            <tr>
                <th>' . $unknownFieldHead($name) . '</th>
                <td>' . nl2br(rex_escape($oldValues[$name] ?? '')) . '</td>
                <td><em class="text-muted">' . rex_i18n::msg('yform_history_diff_no_longer_existing') . '</em></td>
            </tr>';
    }
}

$actionClasses = [
    rex_yform_manager_dataset::ACTION_CREATE => 'success',
    rex_yform_manager_dataset::ACTION_UPDATE => 'primary',
    rex_yform_manager_dataset::ACTION_DELETE => 'danger',
    rex_yform_manager_dataset::ACTION_RESTORE => 'warning',
];

?>
<div class="modal-header">
    <button type="button" class="close" data-dismiss="modal" aria-hidden="true">&times;</button>
    <h4 class="modal-title">
        <?= rex_i18n::msg('yform_history_dataset_id') ?>: <?= (int) $history['dataset_id'] ?>
    </h4>
</div>
<div class="modal-body yform-history-diff">
    <?php
    // the timestamp is the heading of the history column, so it is only repeated here if no comparison table is visible
    $timestampInTable = false;
    foreach ($groups as $data) {
        $timestampInTable = $timestampInTable || ('' !== $data['rows'] && $data['open']);
    }
    ?>
    <dl class="yform-history-meta">
        <?php if (!$timestampInTable): ?>
            <div>
                <dt><?= rex_i18n::msg('yform_history_timestamp') ?></dt>
                <dd><?= $historyDate ?></dd>
            </div>
        <?php endif ?>
        <div>
            <dt><?= rex_i18n::msg('yform_history_action') ?></dt>
            <dd><span class="label label-<?= $actionClasses[$history['action']] ?? 'default' ?>"><?= rex_i18n::msg('yform_history_action_' . $history['action']) ?></span></dd>
        </div>
        <div>
            <dt><?= rex_i18n::msg('yform_history_user') ?></dt>
            <dd><?= rex_escape($history['user']) ?></dd>
        </div>
    </dl>

    <?php if (null === $currentValues): ?>
        <?= rex_view::warning(rex_i18n::msg('yform_history_dataset_deleted')) ?>
    <?php endif ?>

    <ul class="nav nav-tabs">
        <?php foreach ($tabs as $mode => $tab): ?>
            <?php $badge = null !== $tab['count'] ? ': <strong>' . $tab['count'] . '</strong>' : '' ?>
            <li class="<?= $mode === $compare ? 'active' : '' ?><?= $tab['enabled'] ? '' : 'disabled' ?>">
                <?php if ($tab['enabled'] && isset($viewUrls[$mode])): ?>
                    <a href="<?= rex_escape($viewUrls[$mode]) ?>" class="yform-history-view" data-pjax="false"><?= $tab['label'] . $badge ?></a>
                <?php else: ?>
                    <a><?= $tab['label'] . $badge ?></a>
                <?php endif ?>
            </li>
        <?php endforeach ?>
    </ul>

    <?php foreach ($groups as $group => $data): ?>
        <?php $collapseId = 'yform-history-diff-' . $group ?>
        <div class="panel panel-default">
            <header class="panel-heading"<?= '' !== $data['rows'] ? ' data-toggle="collapse" data-target="#' . $collapseId . '"' : '' ?>>
                <div class="panel-title">
                    <i class="rex-icon <?= $data['icon'] ?>"></i>
                    <?= rex_i18n::msg('yform_history_diff_headline_' . $group . ('added' === $group && 'previous' === $compare ? '_previous' : '')) ?>
                    <span class="badge"><?= $data['count'] ?></span>
                </div>
            </header>
            <?php if ('' !== $data['rows']): ?>
                <div id="<?= $collapseId ?>" class="panel-collapse collapse<?= $data['open'] ? ' in' : '' ?>">
                    <table class="table yform-history-diff-table yform-history-diff-<?= $group ?>">
                        <thead>
                            <tr>
                                <th class="rex-table-width-7"><?= rex_i18n::msg('yform_tablefield') ?></th>
                                <?php foreach ($columns as $column): ?>
                                    <th><?= $column ?></th>
                                <?php endforeach ?>
                            </tr>
                        </thead>
                        <tbody><?= $data['rows'] ?></tbody>
                    </table>
                </div>
            <?php endif ?>
        </div>
    <?php endforeach ?>
</div>
<div class="modal-footer">
    <?php if ('' !== $restoreUrl): ?>
        <a href="<?= rex_escape($restoreUrl) ?>" class="btn btn-warning pull-left" data-confirm="<?= rex_escape(rex_i18n::msg('yform_history_restore_confirm')) ?>">
            <i class="rex-icon fa-undo"></i> <?= rex_i18n::msg(null === $currentValues ? 'yform_history_restore_deleted' : 'yform_history_restore_this') ?>
        </a>
    <?php endif ?>
    <button type="button" class="btn btn-default" data-dismiss="modal"><?= rex_i18n::msg('form_abort') ?></button>
</div>
