<?php

/** @var rex_yform_manager $this */

$subfunc = rex_request('subfunc', 'string');
$datasetId = rex_request('data_id', 'int', 0);
$filterDataset = rex_request('filter_dataset', 'bool');
$historyId = rex_request('history_id', 'int');
$_csrf_key ??= '';

$historySearchId = rex_request('historySearchId', 'int', 0);
$historySearchDate = trim(rex_request('historySearchDate', 'string', ''));
$historySearchUser = trim(rex_request('historySearchUser', 'string', ''));
$historySearchAction = trim(rex_request('historySearchAction', 'string', ''));

$table = $this->table;
$tableName = $table->getTableName();
$historyTable = rex::getTable('yform_history');
$csrfToken = rex_csrf_token::factory($_csrf_key);

$dataset = null;
if ($datasetId > 0) {
    $dataset = rex_yform_manager_dataset::getRaw($datasetId, $tableName);
} else {
    $filterDataset = false;
}

// history of a single dataset: additionally shows the revisions and the changes of every entry
$isDatasetHistory = $filterDataset;

$sql = rex_sql::factory();

$filterWhere = '';
if ($isDatasetHistory) {
    $filterWhere = ' AND h.dataset_id = ' . $datasetId;
} elseif ($historySearchId > 0) {
    $filterWhere .= ' AND h.dataset_id = ' . $historySearchId;
}

if ('' !== $historySearchDate) {
    $historyDateObject = DateTime::createFromFormat('Y-m-d', $historySearchDate);
    if (!$historyDateObject) {
        $historyDateObject = new DateTime();
    }
    $historyDateObject->modify('+1 day');
    $filterWhere .= ' AND h.`timestamp` < ' . $sql->escape($historyDateObject->format('Y-m-d'));
}

if ('' !== $historySearchUser) {
    $filterWhere .= ' AND h.`user` = ' . $sql->escape($historySearchUser);
}

if ('' !== $historySearchAction) {
    $filterWhere .= ' AND h.`action` = ' . $sql->escape($historySearchAction);
}

if ('restore' === $subfunc && $dataset && $historyId && $csrfToken->isValid()) {
    if ($dataset->restoreSnapshot($historyId)) {
        echo rex_view::success(rex_i18n::msg('yform_history_restore_success'));
    } else {
        $error = '<ul>';
        foreach ($dataset->getMessages() as $msg) {
            $error .= '<li>' . rex_i18n::translate($msg) . '</li>';
        }
        $error .= '</ul>';

        echo rex_view::error(rex_i18n::msg('yform_history_restore_error') . '<br/>' . $error);
    }
}

if (rex::getUser()->isAdmin() && in_array($subfunc, ['delete_old', 'delete_all'], true) && $csrfToken->isValid()) {
    $where = $filterWhere;
    if ('delete_old' === $subfunc) {
        $where = ' AND h.`timestamp` < DATE_SUB(NOW(), INTERVAL 3 MONTH)';
    }

    $sql->setQuery(
        sprintf('
            DELETE h, hf
            FROM %s h
            LEFT JOIN %s hf ON hf.history_id = h.id
            WHERE h.table_name = ? %s
        ', $historyTable, rex::getTable('yform_history_field'), $where),
        [$tableName],
    );

    echo rex_view::success(rex_i18n::msg('yform_history_delete_success'));
}

// after a restore the dataset may exist (again)
$datasetExists = $dataset && $dataset->exists();

if ($isDatasetHistory && !$datasetExists) {
    echo rex_view::warning(rex_i18n::msg('yform_history_dataset_deleted'));
}

// the previous entry is determined per row, so it does not depend on sorting, paging and search
$columns = sprintf(
    'h.id as hid, h.dataset_id, h.id as title, h.`action`, h.`user`, h.`timestamp`,
    (SELECT MAX(p.id) FROM %s p WHERE p.table_name = h.table_name AND p.dataset_id = h.dataset_id AND p.id < h.id) as previous_hid',
    $historyTable,
);
if ($isDatasetHistory) {
    $columns = sprintf(
        '(SELECT COUNT(*) FROM %s r WHERE r.table_name = h.table_name AND r.dataset_id = h.dataset_id AND r.id <= h.id) as revision, %s',
        $historyTable,
        $columns,
    );
}

$listQuery = 'SELECT
        ' . $columns . '
    FROM ' . $historyTable . ' h
    WHERE
        h.`table_name` = ' . $sql->escape($tableName) .
    $filterWhere;

$userQuery = 'SELECT
        distinct `user`
    FROM ' . $historyTable . ' h
    WHERE
        `table_name` = ' . $sql->escape($tableName);

$list = rex_list::factory($listQuery, defaultSort: [
    'hid' => 'desc',
    'timestamp' => 'desc',
]);
$list->addTableAttribute('class', 'yform-history-list');

$users = $sql->getArray($userQuery);
$users = array_combine(array_column($users, 'user'), array_column($users, 'user'));

$list->addParam('table_name', $tableName);
$list->addParam('func', 'history');
$list->addParam('_csrf_token', $csrfToken->getValue());

if ($isDatasetHistory) {
    $list->addParam('filter_dataset', 1);
    $list->addParam('data_id', $datasetId);
}

if ($historySearchId > 0) {
    $list->addParam('historySearchId', $historySearchId);
}

if ('' !== $historySearchDate) {
    $list->addParam('historySearchDate', $historySearchDate);
}

if ('' !== $historySearchUser) {
    $list->addParam('historySearchUser', $historySearchUser);
}

if ('' !== $historySearchAction) {
    $list->addParam('historySearchAction', $historySearchAction);
}

$list->setColumnLabel('hid', rex_i18n::msg('yform_id'));
$list->setColumnLabel('dataset_id', rex_i18n::msg('yform_history_dataset_id'));
$list->setColumnLabel('title', rex_i18n::msg('yform_history_dataset'));
$list->setColumnFormat('title', 'custom', static function (array $params) {
    $result = rex_sql::factory()->getArray('select * from ' . rex::getTable('yform_history_field') . ' where history_id=:history_id and field IN ("title", "titel", "name", "last_name") LIMIT 1', [
        'history_id' => $params['value'],
    ]);
    $title = '[no title found]';
    if (isset($result[0])) {
        $title = $result[0]['value'];
        if (mb_strlen($title) > 50) {
            $title = mb_substr($title, 0, 50) . '…';
        }
    }
    return rex_escape($title);
});

$list->setColumnLabel('action', rex_i18n::msg('yform_history_action'));
$list->setColumnFormat('action', 'custom', static function (array $params) {
    static $classes = [
        rex_yform_manager_dataset::ACTION_CREATE => 'success',
        rex_yform_manager_dataset::ACTION_UPDATE => 'primary',
        rex_yform_manager_dataset::ACTION_DELETE => 'danger',
        rex_yform_manager_dataset::ACTION_RESTORE => 'warning',
    ];
    $class = $classes[$params['subject']] ?? 'default';
    return sprintf('<span class="label label-%s">%s</span>', $class, rex_i18n::msg('yform_history_action_' . $params['subject']));
});

$list->setColumnLabel('user', rex_i18n::msg('yform_history_user'));

$list->setColumnLabel('timestamp', rex_i18n::msg('yform_history_timestamp'));
$list->setColumnFormat('timestamp', 'custom', static function (array $params) {
    return (new DateTime($params['subject']))->format('d.m.Y H:i:s');
});

$actionParams = ['data_id' => '###dataset_id###', 'history_id' => '###hid###'];
$restoreLabel = '<i class="rex-icon fa-undo"></i> ' . rex_i18n::msg('yform_history_restore');
$noValue = '<span class="text-muted">–</span>';

// current values of a dataset, null if it does not exist (anymore)
$currentValuesOf = static function (int $id) use ($tableName): ?array {
    /** @var array<int, array<string, string>|null> $cache */
    static $cache = [];

    if ($id <= 0) {
        return null;
    }
    if (!array_key_exists($id, $cache)) {
        $current = rex_yform_manager_dataset::getRaw($id, $tableName);
        $cache[$id] = $current->exists() ? $current->getSnapshotData() : null;
    }

    return $cache[$id];
};

// changes between a history entry and the current state of its dataset, null if the dataset does not exist anymore
$changesToCurrent = static function (rex_list $list) use ($currentValuesOf, $table): ?array {
    /** @var array<int, array{changed: list<string>, added: list<string>, removed: list<string>, automatic: list<string>}> $cache */
    static $cache = [];

    $currentValues = $currentValuesOf((int) $list->getValue('dataset_id'));
    if (null === $currentValues) {
        return null;
    }

    $hid = (int) $list->getValue('hid');

    return $cache[$hid] ??= rex_yform_manager_history::getChanges(rex_yform_manager_history::getSnapshotValues($hid), $currentValues, $table);
};

// an entry matches the current version if nothing but the fields logging the saving itself (datestamp, be_user) differs
$isCurrent = static function (rex_list $list) use ($changesToCurrent): bool {
    $changes = $changesToCurrent($list);

    return null !== $changes && [] === $changes['changed'] && [] === $changes['added'] && [] === $changes['removed'];
};

$list->removeColumn('previous_hid');

if ($isDatasetHistory) {
    // the dataset id is part of the headline and of the list params
    $list->removeColumn('dataset_id');
    $actionParams['data_id'] = $datasetId;

    $list->setRowAttributes(static function (rex_list $list) use ($isCurrent): string {
        return $isCurrent($list) ? 'class="yform-history-current"' : '';
    });

    $list->setColumnLabel('revision', rex_i18n::msg('yform_history_revision'));
} else {
    // link to the history of the single dataset
    $list->setColumnParams('dataset_id', ['filter_dataset' => 1, 'data_id' => '###dataset_id###']);
}

$list->addColumn('changes_to_previous', '', -1, ['<th>' . rex_i18n::msg('yform_history_diff_to_previous') . '</th>', '<td>###VALUE###</td>']);
$list->setColumnFormat('changes_to_previous', 'custom', static function (array $params) use ($table, $noValue) {
    /** @var rex_list $list */
    $list = $params['list'];
    $previousHid = (int) $list->getValue('previous_hid');
    if ($previousHid <= 0) {
        return $noValue;
    }

    return rex_yform_manager_history::formatChanges(rex_yform_manager_history::getChanges(
        rex_yform_manager_history::getSnapshotValues($previousHid),
        rex_yform_manager_history::getSnapshotValues((int) $list->getValue('hid')),
        $table,
    ));
});

$list->addColumn('changes_to_current', '', -1, ['<th>' . rex_i18n::msg('yform_history_diff_to_current') . '</th>', '<td>###VALUE###</td>']);
$list->setColumnFormat('changes_to_current', 'custom', static function (array $params) use ($changesToCurrent, $isCurrent, $noValue) {
    /** @var rex_list $list */
    $list = $params['list'];
    $changes = $changesToCurrent($list);
    if (null === $changes) {
        return $noValue;
    }
    if ($isCurrent($list)) {
        return '<span class="yform-history-current-hint">' . rex_i18n::msg('yform_history_is_current_dataset') . '</span>';
    }

    return rex_yform_manager_history::formatChanges($changes);
});

$list->addColumn('view', '<i class="rex-icon fa-eye"></i> ' . rex_i18n::msg('yform_history_view'), -1, ['<th></th>', '<td class="rex-table-action">###VALUE###</td>']);
// the content of the modal is loaded via rex_api_yform_manager_history_view (see assets/history.js)
$list->setColumnParams('view', [rex_api_function::REQ_CALL_PARAM => 'yform_manager_history_view', 'filter_dataset' => (int) $filterDataset] + $actionParams);
$list->addLinkAttribute('view', 'class', 'yform-history-view');
$list->addLinkAttribute('view', 'data-pjax', 'false');

$list->addColumn('restore', $restoreLabel, -1, ['<th></th>', '<td class="rex-table-action">###VALUE###</td>']);
$list->setColumnParams('restore', ['subfunc' => 'restore'] + $actionParams + $csrfToken->getUrlParams());
$list->addLinkAttribute('restore', 'data-confirm', rex_i18n::msg('yform_history_restore_confirm'));

// restoring the version the dataset already has would change nothing
$list->setColumnFormat('restore', 'custom', static function (array $params) use ($isCurrent, $restoreLabel) {
    /** @var rex_list $list */
    $list = $params['list'];

    return $isCurrent($list) ? '' : $list->getColumnLink('restore', $restoreLabel);
});

$content = $list->get();

$options = '';

if (rex::getUser()->isAdmin()) {
    $buttons = [];

    $item = [];
    $item['label'] = rex_i18n::msg('yform_history_delete_older_3_months');
    $item['url'] = $list->getUrl(['subfunc' => 'delete_old'] + $csrfToken->getUrlParams());
    $item['attributes']['class'][] = 'btn-delete';
    $item['attributes']['onclick'][] = 'return confirm(\'' . rex_i18n::msg('yform_history_delete_confirm') . '\');';
    $buttons[] = $item;

    $item = [];
    $item['label'] = rex_i18n::msg('yform_history_delete_all');
    $item['url'] = $list->getUrl(['subfunc' => 'delete_all'] + $csrfToken->getUrlParams());
    $item['attributes']['class'][] = 'btn-delete';
    $item['attributes']['onclick'][] = 'return confirm(\'' . rex_i18n::msg('yform_history_delete_confirm') . '\');';
    $buttons[] = $item;

    $fragment = new rex_fragment();
    $fragment->setVar('size', 'xs', false);
    $fragment->setVar('buttons', $buttons, false);
    $options = '<small class="rex-panel-option-title">' . rex_i18n::msg('yform_history_delete') . ':</small> ' . $fragment->parse('core/buttons/button_group.php');
}

$historySearchForm = new rex_yform();
$historySearchForm->setObjectparams('form_action', $list->getUrl());
$historySearchForm->setObjectparams('form_showformafterupdate', true);
$historySearchForm->setObjectparams('real_field_names', true);
$historySearchForm->setObjectparams('csrf_protection', false);
$historySearchForm->setHiddenField('_csrf_token', $csrfToken->getValue());

if (!$isDatasetHistory) {
    $historySearchForm->setValueField('text', [
        'name' => 'historySearchId',
        'label' => rex_i18n::msg('yform_history_dataset_id'),
    ]);
}

$historySearchForm->setValueField('date', [
    'name' => 'historySearchDate',
    'label' => rex_i18n::msg('yform_history_timestamp'),
    'widget' => 'input:text',
    'current_date' => true,
    'notice' => rex_i18n::msg('yform_manager_history_date_notice'),
    'attributes' => '{"data-yform-tools-datepicker":"YYYY-MM-DD"}',
]);
$historySearchForm->setValueField('choice', [
    'name' => 'historySearchAction',
    'label' => rex_i18n::msg('yform_history_action'),
    'choices' => [
        '' => rex_i18n::msg('yform_manager_actions_all'),
        rex_yform_manager_dataset::ACTION_CREATE => rex_i18n::msg('yform_history_action_' . rex_yform_manager_dataset::ACTION_CREATE),
        rex_yform_manager_dataset::ACTION_UPDATE => rex_i18n::msg('yform_history_action_' . rex_yform_manager_dataset::ACTION_UPDATE),
        rex_yform_manager_dataset::ACTION_DELETE => rex_i18n::msg('yform_history_action_' . rex_yform_manager_dataset::ACTION_DELETE),
        rex_yform_manager_dataset::ACTION_RESTORE => rex_i18n::msg('yform_history_action_' . rex_yform_manager_dataset::ACTION_RESTORE),
    ],
]);

$historySearchForm->setValueField('choice', [
    'name' => 'historySearchUser',
    'label' => rex_i18n::msg('yform_history_user'),
    'choices' => array_merge(
        ['' => rex_i18n::msg('yform_manager_users_all')],
        $users,
    ),
]);

$fragment = new rex_fragment();
$fragment->setVar('class', 'edit', false);
$fragment->setVar('title', rex_i18n::msg('yform_manager_search'));
$fragment->setVar('body', $historySearchForm->getForm(), false);
$searchForm = $fragment->parse('core/page/section.php');

$fragment = new rex_fragment();
if ($isDatasetHistory) {
    $fragment->setVar('title', rex_i18n::msg('yform_history_title', $datasetId));
} else {
    $fragment->setVar('title', rex_i18n::msg('yform_history'));
}
$fragment->setVar('options', $options, false);
$fragment->setVar('content', $content, false);
$searchList = $fragment->parse('core/page/section.php');

echo '<div class="row">';
echo '<div class="col-sm-3 col-md-3 col-lg-2">' . $searchForm . '</div>';
echo '<div class="col-sm-9 col-md-9 col-lg-10">' . $searchList . '</div>';
echo '</div>';

?>
<div class="modal fade" id="rex-yform-history-modal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
        </div>
    </div>
</div>
