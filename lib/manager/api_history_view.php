<?php

/**
 * Content of the history modal of the table manager: a history entry compared to the previous entry or to the current dataset.
 *
 * @package redaxo\yform\manager
 */
class rex_api_yform_manager_history_view extends rex_api_function
{
    public function execute()
    {
        $tableName = rex_request('table_name', 'string');
        $datasetId = rex_request('data_id', 'int');
        $historyId = rex_request('history_id', 'int');
        $filterDataset = rex_request('filter_dataset', 'bool');
        $compare = rex_request('compare', 'string');

        $table = rex_yform_manager_table::get($tableName);
        $user = rex::getUser();

        // same preconditions as for the history page of the table manager
        if (!$table || !$user || !$table->hasHistory() || !$table->isGranted('EDIT', $user)) {
            $this->sendError(rex_i18n::msg('yform_history_restore_snapshot_missing'), rex_response::HTTP_FORBIDDEN);
        }

        $historyTable = rex::getTable('yform_history');
        $sql = rex_sql::factory();
        $params = ['id' => $historyId, 'table' => $tableName, 'dataset' => $datasetId];

        $history = $sql->getArray(
            sprintf('SELECT * FROM %s WHERE id = :id AND table_name = :table AND dataset_id = :dataset LIMIT 1', $historyTable),
            $params,
        );
        if ($datasetId <= 0 || !isset($history[0])) {
            $this->sendError(rex_i18n::msg('yform_history_restore_snapshot_missing'), rex_response::HTTP_NOT_FOUND);
        }

        $previous = $sql->getArray(
            sprintf('SELECT * FROM %s WHERE id < :id AND table_name = :table AND dataset_id = :dataset ORDER BY id DESC LIMIT 1', $historyTable),
            $params,
        );
        $previous = $previous[0] ?? null;

        // by default the modal shows what the entry itself has changed
        if (!in_array($compare, ['previous', 'current'], true)) {
            $compare = $previous ? 'previous' : 'current';
        }

        // urls with "&" as separator, they are escaped on output (http_build_query depends on arg_separator.output)
        $page = rex_be_controller::getCurrentPage();
        $urlParams = [
            'table_name' => $tableName,
            'func' => 'history',
            'filter_dataset' => (int) $filterDataset,
            'data_id' => $datasetId,
            'history_id' => $historyId,
        ];

        $viewUrls = [];
        foreach (['previous', 'current'] as $mode) {
            $viewUrls[$mode] = rex_url::backendPage($page, $urlParams + [self::REQ_CALL_PARAM => 'yform_manager_history_view', 'compare' => $mode], false);
        }

        $restoreUrl = rex_url::backendPage($page, $urlParams + ['subfunc' => 'restore'] + rex_csrf_token::factory($table->getCSRFKey())->getUrlParams(), false);

        $dataset = rex_yform_manager_dataset::getRaw($datasetId, $tableName);

        $fragment = new rex_fragment();
        $fragment->setVar('table', $table, false);
        $fragment->setVar('history', $history[0], false);
        $fragment->setVar('previous', $previous, false);
        $fragment->setVar('compare', $compare, false);
        $fragment->setVar('viewUrls', $viewUrls, false);
        $fragment->setVar('dataset', $dataset->exists() ? $dataset : null, false);
        $fragment->setVar('restoreUrl', $restoreUrl, false);

        rex_response::cleanOutputBuffers();
        rex_response::sendContent($fragment->parse('yform/manager/history.diff.php'));
        exit;
    }

    /**
     * @return never
     */
    private function sendError(string $message, string $status): void
    {
        rex_response::cleanOutputBuffers();
        rex_response::setStatus($status);
        rex_response::sendContent('
            <div class="modal-header">
                <button type="button" class="close" data-dismiss="modal" aria-hidden="true">&times;</button>
                <h4 class="modal-title">' . rex_i18n::msg('yform_history') . '</h4>
            </div>
            <div class="modal-body">' . rex_view::error($message) . '</div>');
        exit;
    }
}
