<?php

/**
 * yform.
 *
 * @author jan.kristinus[at]redaxo[dot]org Jan Kristinus
 * @author <a href="http://www.yakamara.de">www.yakamara.de</a>
 */

class rex_yform_action_create_table extends rex_yform_action_abstract
{
    public function executeAction(): void
    {
        $table_name = $this->getElement(2);
        $table_name = str_replace('%TABLE_PREFIX%', rex::getTablePrefix(), $table_name);
        $table_exists = false;
        $cols = [];

        $tables = rex_sql::factory()->getArray('show tables');
        foreach ($tables as $table) {
            if (current($table) == $table_name) {
                $table_exists = true;
                break;
            }
        }

        if (!$table_exists) {
            rex_sql::factory()->setQuery('CREATE TABLE `' . $table_name . '` (`id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;');
        }

        foreach (rex_sql::factory()->getArray('show columns from ' . $table_name) as $k => $v) {
            $cols[] = $v['Field'];
        }

        $sql = rex_sql::factory();
        foreach ($this->params['value_pool']['sql'] as $key => $value) {
            // Fields without a name (e.g. a submit button without label) have no column (#780).
            if ('' === (string) $key || in_array($key, $cols)) {
                continue;
            }
            $sql->setQuery('ALTER TABLE `' . $table_name . '` ADD ' . $sql->escapeIdentifier((string) $key) . ' TEXT NOT NULL;');
        }
    }

    public function getDescription(): string
    {
        return 'action|create_table|tablename';
    }

    public function getDefinitions(): array
    {
        return [
            'type' => 'action',
            'name' => 'create_table',
            'values' => [
                'table' => ['type' => 'text', 'label' => 'Tabelle'],
            ],
        ];
    }
}
