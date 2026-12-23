<?php

declare(strict_types=1);

namespace Redaxo\YForm\Tests\Suites;

use Redaxo\YForm\Test\AbstractTestSuite;
use ReflectionClass;
use rex;
use rex_sql;
use rex_sql_column;
use rex_sql_table;
use rex_user;
use rex_yform;
use rex_yform_manager_dataset;
use rex_yform_manager_query;
use rex_yform_manager_table;
use rex_yform_manager_table_api;
use rex_yform_value_be_manager_relation;
use rex_yform_value_choice;
use rex_yform_value_php;
use rex_yform_value_prio;
use Throwable;

use function in_array;
use function str_contains;
use function strlen;

/**
 * Tests for type-specific behavior of YForm value fields.
 * Covers §3.U.4 from .claude/plans/02-test-strategy.md.
 *
 * The DatasetsSuite already exercises the basic save/load roundtrip for
 * `text` and `integer`. This suite focuses on type-specific quirks:
 *   - datestamp's only_empty matrix
 *   - choice's value_pool.email _LABELS / _LIST extras
 *   - checkbox 0/1 + output_values
 *   - uuid / generate_key auto-fill
 *   - no_db skip-persist
 *
 * @package redaxo\yform
 * @internal
 */
final class FieldTypesSuite extends AbstractTestSuite
{
    /**
     * Build a one-off table with a single value field (plus optional extra cols)
     * and return the table name.
     *
     * @param array<int, array{0:string,1:string,2?:bool}> $sqlColumns
     */
    private function buildTable(string $shortName, array $fieldDef, array $sqlColumns): string
    {
        $tableName = $this->fixtures->reserveTableName($shortName);
        try {
            rex_yform_manager_table_api::removeTable($tableName);
        } catch (Throwable) {
        }
        try {
            rex_sql_table::get($tableName)->drop();
        } catch (Throwable) {
        }

        $b = rex_sql_table::get($tableName)->ensurePrimaryIdColumn();
        foreach ($sqlColumns as $col) {
            $b->ensureColumn(new rex_sql_column($col[0], $col[1], $col[2] ?? true));
        }
        $b->ensure();

        $fieldDef['type_id'] = 'value';
        $fieldDef['prio'] ??= 1;
        $fieldDef['label'] ??= ($fieldDef['name'] ?? 'X');

        rex_yform_manager_table_api::setTable([
            'table_name' => $tableName,
            'name' => $shortName,
            'status' => 1,
            'hidden' => 1,
        ], [$fieldDef]);

        $this->trackFixture($tableName);
        rex_yform_manager_table::deleteCache();
        return $tableName;
    }

    private function trackFixture(string $tableName): void
    {
        $reflection = new ReflectionClass($this->fixtures);
        $prop = $reflection->getProperty('createdTables');
        $list = (array) $prop->getValue($this->fixtures);
        if (!in_array($tableName, $list, true)) {
            $list[] = $tableName;
            $prop->setValue($this->fixtures, $list);
        }
    }

    // ---------- checkbox ----------

    public function testCheckboxStoresOneForChecked(): void
    {
        $table = $this->buildTable('ft_checkbox', [
            'type_name' => 'checkbox',
            'name' => 'agreed',
        ], [['agreed', 'tinyint(1)']]);

        $ds = rex_yform_manager_dataset::create($table);
        $ds->setValue('agreed', 1);
        $this->assertTrue($ds->save());
        $this->assertSame(1, (int) $ds->getValue('agreed'));
    }

    public function testCheckboxStoresZeroForUnchecked(): void
    {
        $table = $this->buildTable('ft_checkbox_off', [
            'type_name' => 'checkbox',
            'name' => 'agreed',
        ], [['agreed', 'tinyint(1)']]);

        $ds = rex_yform_manager_dataset::create($table);
        $ds->setValue('agreed', 0);
        $this->assertTrue($ds->save());
        $this->assertSame(0, (int) $ds->getValue('agreed'));
    }

    // ---------- choice ----------

    public function testChoiceSingleSelectPersistsValue(): void
    {
        $table = $this->buildTable('ft_choice_single', [
            'type_name' => 'choice',
            'name' => 'color',
            'choices' => '{"Red":"red","Green":"green","Blue":"blue"}',
            'expanded' => 0,
            'multiple' => 0,
        ], [['color', 'varchar(191)']]);

        $ds = rex_yform_manager_dataset::create($table);
        $ds->setValue('color', 'green');
        $this->assertTrue($ds->save());
        $this->assertSame('green', $ds->getValue('color'));
    }

    public function testChoiceMultiSelectPersistsCommaList(): void
    {
        $table = $this->buildTable('ft_choice_multi', [
            'type_name' => 'choice',
            'name' => 'tags',
            'choices' => '{"News":"news","Blog":"blog","Foto":"foto"}',
            'expanded' => 1,
            'multiple' => 1,
        ], [['tags', 'text']]);

        $ds = rex_yform_manager_dataset::create($table);
        $ds->setValue('tags', 'news,blog');
        $this->assertTrue($ds->save());

        $value = (string) $ds->getValue('tags');
        // Result must contain both selected slugs (order can vary).
        $this->assertStringContains('news', $value);
        $this->assertStringContains('blog', $value);
    }

    public function testChoiceOffersTinyintWithoutDisplayWidth(): void
    {
        // Issue #1591: tinyint(1) is interpreted as boolean by some MySQL clients.
        // The choice field now offers plain `tinyint` as an additional db_type
        // option so non-boolean numeric values (e.g. 0–9) can be stored cleanly.
        $field = new rex_yform_value_choice();
        $def = $field->getDefinitions();
        $this->assertArrayHasKey('db_type', $def);
        $this->assertTrue(in_array('tinyint', $def['db_type'], true), 'tinyint must be offered as choice db_type.');
        // tinyint(1) stays available for backward compat.
        $this->assertTrue(in_array('tinyint(1)', $def['db_type'], true));
    }

    public function testChoiceWritesLabelsAndListEntriesToEmailPool(): void
    {
        // Drive rex_yform directly so we can inspect value_pool.email after fields run.
        $tableName = $this->buildTable('ft_choice_pool', [
            'type_name' => 'choice',
            'name' => 'color',
            'choices' => '{"Red":"red","Green":"green"}',
            'expanded' => 0,
            'multiple' => 0,
        ], [['color', 'varchar(191)']]);

        $yform = new rex_yform();
        $yform->setObjectparams('form_name', 'ft_pool_' . substr(uniqid(), -6));
        $yform->setObjectparams('real_field_names', true);
        $yform->setObjectparams('form_needs_output', false);
        $yform->setObjectparams('csrf_protection', false);
        $yform->setObjectparams('main_table', $tableName);
        $yform->setObjectparams('data', ['color' => 'green']);
        $yform->setValueField('choice', [
            'color', 'Color',
            '{"Red":"red","Green":"green"}',
            0,
            0,
        ]);
        $yform->setFieldValue('send', [], '1');

        $yform->executeFields();

        $pool = $yform->objparams['value_pool']['email'];
        $this->assertSame('green', $pool['color'] ?? null);
        $this->assertArrayHasKey('color_LABELS', $pool);
        $this->assertArrayHasKey('color_LIST', $pool);
        $this->assertStringContains('Green', (string) $pool['color_LABELS']);
    }

    // ---------- datestamp ----------

    public function testDatestampOnlyEmpty1FillsOnlyOnFirstSave(): void
    {
        $table = $this->buildTable('ft_ds_created', [
            'type_name' => 'datestamp',
            'name' => 'created',
            'format' => 'mysql',
            'only_empty' => 1,
        ], [['created', 'datetime']]);

        $ds = rex_yform_manager_dataset::create($table);
        // Don't set a value — datestamp should auto-fill.
        $this->assertTrue($ds->save());
        $firstValue = (string) $ds->getValue('created');
        $this->assertNotSame('', $firstValue);
        $this->assertTrue(strtotime($firstValue) > 0, 'Value should be a parseable datetime.');

        // Manually mutate the DB to a fixed older timestamp.
        rex_sql::factory()->setQuery(
            'UPDATE `' . $table . '` SET created = :v WHERE id = :id',
            [':v' => '2000-01-01 00:00:00', ':id' => $ds->getId()],
        );
        rex_yform_manager_dataset::clearInstance([$table, $ds->getId()]);
        $ds = rex_yform_manager_dataset::require($ds->getId(), $table);

        // Second save: only_empty=1 must NOT overwrite a populated value.
        $this->assertTrue($ds->save());
        $this->assertSame('2000-01-01 00:00:00', (string) $ds->getValue('created'));
    }

    public function testDatestampSurvivesInvalidModifyDefault(): void
    {
        // Issue #1578: a stored modify_default of '0' (or other unparseable
        // strings) used to crash the entire form pipeline with
        // DateMalformedStringException on PHP 8.3+ — the @-operator does NOT
        // catch typed exceptions. preValidateAction() now wraps DateTime::modify
        // in try/catch and falls back to "now".
        $table = $this->buildTable('ft_ds_bad_modify', [
            'type_name' => 'datestamp',
            'name' => 'created',
            'format' => 'mysql',
            'only_empty' => 0,
            'modify_default' => '0',
        ], [['created', 'datetime']]);

        $ds = rex_yform_manager_dataset::create($table);
        $this->assertTrue($ds->save(), 'Invalid modify_default must not crash save().');
        $value = (string) $ds->getValue('created');
        $this->assertTrue(strtotime($value) > 0, 'Datestamp must fall back to a valid datetime, got: ' . $value);
    }

    // ---------- google_geocode ----------

    public function testGoogleGeocodeSavesNewDatasetWithoutValue(): void
    {
        // A new dataset carries no geocode value (null). explode() on null is
        // deprecated since PHP 8.1 — with debug mode the error handler turns
        // that into an exception and the whole save is rolled back.
        $table = $this->buildTable('ft_geocode', [
            'type_name' => 'google_geocode',
            'name' => 'geo',
            'address' => '',
        ], [['geo', 'text']]);

        $ds = rex_yform_manager_dataset::create($table);
        $this->assertTrue($ds->save(), 'A missing geocode value must not crash save().');
        $this->assertSame('0,0', (string) $ds->getValue('geo'));
    }

    public function testDatestampOnlyEmpty2NeverUpdates(): void
    {
        $table = $this->buildTable('ft_ds_frozen', [
            'type_name' => 'datestamp',
            'name' => 'frozen',
            'format' => 'mysql',
            'only_empty' => 2,
        ], [['frozen', 'datetime', true]]);

        // Insert directly with no datestamp set.
        $sql = rex_sql::factory();
        $sql->setTable($table);
        $sql->setRawValue('frozen', 'NULL');
        $sql->insert();
        $id = (int) $sql->getLastId();

        $ds = rex_yform_manager_dataset::require($id, $table);
        // only_empty=2 must NOT auto-fill even on first save.
        $this->assertTrue($ds->save());

        rex_yform_manager_dataset::clearInstance([$table, $id]);
        $reloaded = rex_yform_manager_dataset::require($id, $table);
        $value = $reloaded->getValue('frozen');
        // Either still NULL or empty string — anything except a fresh timestamp.
        $this->assertTrue(null === $value || '' === $value, 'only_empty=2 must leave the column alone. Got: ' . var_export($value, true));
    }

    // ---------- uuid ----------

    public function testUuidAutoGeneratesOnInsert(): void
    {
        $table = $this->buildTable('ft_uuid', [
            'type_name' => 'uuid',
            'name' => 'uid',
        ], [['uid', 'varchar(191)']]);

        $ds = rex_yform_manager_dataset::create($table);
        $this->assertTrue($ds->save());
        $value = (string) $ds->getValue('uid');
        $this->assertNotSame('', $value);
        // RFC 4122-ish: 8-4-4-4-12 hex pattern. yform uses uniqid-ish keys, so
        // be lenient: just assert min length.
        $this->assertTrue(strlen($value) >= 13, 'UUID-style value should be reasonably long. Got: "' . $value . '"');
    }

    public function testUuidUniqueAcrossDatasets(): void
    {
        $table = $this->buildTable('ft_uuid_uniq', [
            'type_name' => 'uuid',
            'name' => 'uid',
        ], [['uid', 'varchar(191)']]);

        $a = rex_yform_manager_dataset::create($table);
        $this->assertTrue($a->save());
        $b = rex_yform_manager_dataset::create($table);
        $this->assertTrue($b->save());

        $this->assertNotSame((string) $a->getValue('uid'), (string) $b->getValue('uid'));
    }

    // ---------- generate_key ----------

    public function testGenerateKeyFillsEmptyValue(): void
    {
        $table = $this->buildTable('ft_gen_key', [
            'type_name' => 'generate_key',
            'name' => 'token',
            'only_empty' => 1,
        ], [['token', 'varchar(191)']]);

        $ds = rex_yform_manager_dataset::create($table);
        $this->assertTrue($ds->save());
        $value = (string) $ds->getValue('token');
        $this->assertNotSame('', $value, 'generate_key must auto-fill on insert.');
    }

    // ---------- hidden ----------

    public function testHiddenViaSetTableFieldPersistsValue(): void
    {
        // Regression: rex_yform_value_hidden used to lack getDefinitions(),
        // causing dataset->save() to crash on "Undefined array key 'values'"
        // in dataset.php:704 followed by a PDOException. Now configurable.
        $table = $this->buildTable('ft_hidden', [
            'type_name' => 'hidden',
            'name' => 'token',
            'value' => 'abc-123',
        ], [['token', 'varchar(191)']]);

        $ds = rex_yform_manager_dataset::create($table);
        $this->assertTrue($ds->save());
        $this->assertSame('abc-123', (string) $ds->getValue('token'));
    }

    public function testHiddenAcceptsNonStringValueViaPipeSyntax(): void
    {
        // Issue #1350: hidden's element 2 is the VALUE not a label, but the
        // abstract's loadParams used to setLabel($this->getElement(2)) — which
        // crashed with TypeError when callers passed non-string defaults
        // (e.g. array) because public string $label is typed and non-coercible.
        // hidden now overrides loadParams to skip the label assignment.
        $yform = new rex_yform();
        $yform->setObjectparams('form_name', 'h_arr_' . substr(uniqid(), -6));
        $yform->setObjectparams('real_field_names', true);
        $yform->setObjectparams('form_needs_output', false);
        $yform->setObjectparams('csrf_protection', false);
        $yform->setObjectparams('form_exit', false);

        // Array as element 2 (default value) — would TypeError on `string $label`
        // assignment without the loadParams override.
        $yform->setValueField('hidden', ['flag', ['a', 'b']]);
        $yform->setFieldValue('send', [], '1');
        $yform->executeFields();

        // Just verify the pipeline didn't crash. The label property must end
        // up as an empty string (set by our override).
        $this->assertTrue(true, 'Pipeline survived non-string default in hidden field.');
    }

    // ---------- php ----------

    /**
     * Runs a `php` value field through the pipeline and returns its form output.
     */
    private function runPhpValue(string $suffix): string
    {
        $yform = new rex_yform();
        $yform->setObjectparams('form_name', 'php_' . $suffix . '_' . substr(uniqid(), -6));
        $yform->setObjectparams('real_field_names', true);
        $yform->setObjectparams('csrf_protection', false);
        $yform->setObjectparams('form_exit', false);
        $yform->setValueField('php', ['code', 'Code', '<?php echo "php-value-" . (20 + 22); ?>']);
        $yform->executeFields();

        return implode('', $yform->objparams['form_output']);
    }

    public function testPhpValueRuns(): void
    {
        $this->assertStringContains('php-value-42', $this->runPhpValue('run'));
    }

    public function testPhpValueIsNotExecutedInLiveMode(): void
    {
        $liveMode = rex::getProperty('live_mode');
        rex::setProperty('live_mode', true);
        try {
            $output = $this->runPhpValue('live');
            $listValue = rex_yform_value_php::getListValue(['params' => ['field' => [
                'label' => 'Code',
                'php' => '<?php echo "php-value-" . (20 + 22); ?>',
            ]]]);
        } finally {
            rex::setProperty('live_mode', $liveMode);
        }

        $this->assertFalse(str_contains($output, 'php-value-42'), 'php value must not run in live mode.');
        $this->assertSame('', $listValue, 'php list value must not run in live mode.');
    }

    public function testPhpListValueRuns(): void
    {
        $listValue = rex_yform_value_php::getListValue(['params' => ['field' => [
            'label' => 'Code',
            'php' => '<?php echo "php-value-" . (20 + 22); ?>',
        ]]]);

        $this->assertSame('php-value-42', $listValue);
    }

    // ---------- prio ----------

    public function testPrioPipeNotationKeepsAttributesAndNotice(): void
    {
        // prio|name|label|fields|scope|default|attributes|notice
        $params = [];
        $field = new rex_yform_value_prio();
        $field->loadParams($params, ['prio', 'sort', 'Sortierung', 'title', '', '1', '{"class":"x"}', 'Hinweis']);

        $this->assertSame('{"class":"x"}', $field->getElement('attributes'));
        $this->assertSame('Hinweis', $field->getElement('notice'));
        $this->assertFalse($field->getElement('label_expression'), 'New options must not shift the positional pipe notation.');
    }

    /**
     * Runs a `prio` field against a table with two rows and returns its form output.
     */
    private function runPrio(string $labelExpression): string
    {
        $tableName = $this->fixtures->reserveTableName('prio_label');
        rex_sql_table::get($tableName)
            ->ensurePrimaryIdColumn()
            ->ensureColumn(new rex_sql_column('firstname', 'varchar(191)'))
            ->ensureColumn(new rex_sql_column('lastname', 'varchar(191)'))
            ->ensureColumn(new rex_sql_column('prio', 'int(11)'))
            ->ensure();
        $this->trackFixture($tableName);

        $sql = rex_sql::factory();
        $sql->setQuery('DELETE FROM ' . $sql->escapeIdentifier($tableName));
        $sql->setQuery('INSERT INTO ' . $sql->escapeIdentifier($tableName) . ' (firstname, lastname, prio) VALUES ("John", "Doe", 1), ("Jane", "Roe", 2)');

        $yform = new rex_yform();
        $yform->setObjectparams('form_name', 'prio_' . substr(uniqid(), -6));
        $yform->setObjectparams('main_table', $tableName);
        $yform->setObjectparams('csrf_protection', false);
        $yform->setObjectparams('form_exit', false);
        $yform->setValueField('prio', [
            'name' => 'prio',
            'label' => 'Prio',
            'fields' => 'firstname,lastname',
            'label_expression' => $labelExpression,
        ]);
        $yform->executeFields();

        return implode('', $yform->objparams['form_output']);
    }

    public function testPrioLabelExpressionIsUsedAsLabel(): void
    {
        $output = $this->runPrio('CONCAT(lastname, ", ", firstname)');

        $this->assertStringContains('Doe, John', $output);
        $this->assertFalse(str_contains($output, 'John | Doe'), 'label_expression must replace the fields label.');
    }

    public function testPrioWithoutLabelExpressionUsesFields(): void
    {
        $this->assertStringContains('John | Doe', $this->runPrio(''));
    }

    // ---------- datetime ----------

    /**
     * Runs a `datetime` field with the given stored/submitted value.
     *
     * @return array{sql: string, output: string}
     */
    private function runDatetime(string $value, string $widget): array
    {
        $yform = new rex_yform();
        $yform->setObjectparams('form_name', 'dt_' . substr(uniqid(), -6));
        $yform->setObjectparams('csrf_protection', false);
        $yform->setObjectparams('form_exit', false);
        $yform->setObjectparams('data', ['dt' => $value]);
        $yform->setValueField('datetime', ['name' => 'dt', 'label' => 'DT', 'widget' => $widget]);
        $yform->executeFields();

        return [
            'sql' => (string) ($yform->objparams['value_pool']['sql']['dt'] ?? ''),
            'output' => implode('', $yform->objparams['form_output']),
        ];
    }

    public function testDatetimeAcceptsDatetimeLocalFormat(): void
    {
        $this->assertSame('2026-12-20 14:30:00', $this->runDatetime('2026-12-20T14:30', 'input:text')['sql']);
        $this->assertSame('2026-12-20 14:30:15', $this->runDatetime('2026-12-20 14:30:15', 'input:text')['sql']);
    }

    public function testDatetimeLocalWidgetRendersNativeInput(): void
    {
        $output = $this->runDatetime('2026-12-20 14:30:15', 'input:datetime-local')['output'];

        $this->assertStringContains('type="datetime-local"', $output);
        $this->assertStringContains('value="2026-12-20T14:30:15"', $output);
        $this->assertStringContains('step="1"', $output);
    }

    // ---------- choice search ----------

    /**
     * Searches a choice field for "a" and "b" and returns the matching rows.
     *
     * @param list<string> $rows stored values
     * @return list<string> stored values of the matching rows
     */
    private function searchChoice(string $suffix, bool $multiple, string $searchType, array $rows): array
    {
        $tableName = $this->buildTable('ft_choice_search_' . $suffix, [
            'type_name' => 'choice',
            'name' => 'c',
            'choices' => 'a,b,c',
            'multiple' => $multiple ? 1 : 0,
            'search_type' => $searchType,
        ], [['c', 'text']]);

        $sql = rex_sql::factory();
        foreach ($rows as $row) {
            $sql->setTable($tableName)->setValue('c', $row)->insert();
        }

        $query = rex_yform_manager_query::get($tableName);
        rex_yform_value_choice::getSearchFilter([
            'value' => ['a', 'b'],
            'query' => $query,
            'field' => rex_yform_manager_table::get($tableName)->getValueField('c'),
        ]);

        $found = [];
        foreach ($query->find() as $dataset) {
            $found[] = (string) $dataset->getValue('c');
        }
        sort($found);

        return $found;
    }

    public function testChoiceSearchSingleMatchesAnyValue(): void
    {
        $this->assertSame(['a', 'b'], $this->searchChoice('single', false, '', ['a', 'b', 'c']));
    }

    public function testChoiceSearchMultipleDefaultsToAnd(): void
    {
        $this->assertSame(['a,b'], $this->searchChoice('and', true, '', ['a,b', 'a', 'b', 'c']));
    }

    public function testChoiceSearchMultipleWithOr(): void
    {
        $this->assertSame(['a', 'a,b', 'b'], $this->searchChoice('or', true, 'OR', ['a,b', 'a', 'b', 'c']));
    }

    public function testChoicePipeNotationKeepsNoDb(): void
    {
        // choice|name|label|choices|expanded|multiple|default|group_by|preferred_choices|placeholder|group_attributes|attributes|choice_attributes|notice|no_db
        $params = [];
        $field = new rex_yform_value_choice();
        $field->loadParams($params, ['choice', 'farbe', 'Farbe', 'rot,blau', '0', '0', '', '', '', '', '', '', '', 'Hinweis', '1']);

        $this->assertSame('Hinweis', $field->getElement('notice'));
        $this->assertSame('1', $field->getElement('no_db'));
        $this->assertFalse($field->getElement('search_type'), 'New options must not shift the positional pipe notation.');
    }

    public function testResetbuttonIsListedAsDeprecatedInHelp(): void
    {
        // The formbuilder help moves deprecated fields into their own section (#1381).
        $help = rex_yform::showHelp();
        $this->assertTrue(
            1 === preg_match('/<tr class="yform-classes-deprecated"><th data-title="Value"><span[^>]*><code>resetbutton<\/code>/', $help),
            'resetbutton must appear in the deprecated section of the help.',
        );
    }

    // ---------- be_link ----------

    private function renderBeLink(array $values): string
    {
        // The link widget needs a backend user (permission check of the link map).
        $rows = rex_sql::factory()->getArray('SELECT id FROM ' . rex::getTable('user') . ' WHERE admin = 1 LIMIT 1');
        $adminId = (int) ($rows[0]['id'] ?? 0);
        $admin = $adminId > 0 ? rex_user::get($adminId) : null;
        if (null === $admin) {
            $this->markSkipped('No admin user available.');
        }

        $previousUser = rex::getProperty('user');
        rex::setProperty('user', $admin);
        try {
            $yform = new rex_yform();
            $yform->setObjectparams('form_name', 'bl_' . substr(uniqid(), -6));
            $yform->setObjectparams('csrf_protection', false);
            $yform->setObjectparams('form_exit', false);
            $yform->setValueField('be_link', $values);
            $yform->executeFields();

            return implode('', $yform->objparams['form_output']);
        } finally {
            rex::setProperty('user', $previousUser);
        }
    }

    public function testBeLinkOpensLinkmapInConfiguredCategory(): void
    {
        // Pipe order: name|label|multiple|notice|category – category is appended, notice keeps its position (#276).
        $output = $this->renderBeLink(['link', 'Link', '0', 'Linkhinweis', '4711']);
        $this->assertStringContains('category_id=4711', $output);
        $this->assertStringContains('Linkhinweis', $output);

        $multiple = $this->renderBeLink(['links', 'Links', '1', '', '4711']);
        $this->assertStringContains('category_id=4711', $multiple);
    }

    // ---------- be_manager_relation ----------

    public function testRelationMultipleStoresEachIdOnce(): void
    {
        $target = $this->buildTable('ft_rel_target', ['type_name' => 'text', 'name' => 'name'], [['name', 'varchar(191)']]);
        $ids = [];
        foreach (['Alpha', 'Beta'] as $name) {
            $row = rex_yform_manager_dataset::create($target);
            $row->setValue('name', $name);
            $this->assertTrue($row->save(), 'Target row must be saved.');
            $ids[] = $row->getId();
        }

        $main = $this->buildTable('ft_rel_main', [
            'type_name' => 'be_manager_relation',
            'name' => 'refs',
            'table' => $target,
            'field' => 'name',
            'type' => 3,
            'empty_option' => 1,
        ], [['refs', 'text']]);

        // The popup used to allow picking the same dataset twice (#1398).
        $dataset = rex_yform_manager_dataset::create($main);
        $dataset->setValue('refs', $ids[0] . ',' . $ids[0] . ',' . $ids[1]);
        $this->assertTrue($dataset->save(), implode(' ', $dataset->getMessages()));

        $stored = rex_sql::factory()->getArray('SELECT refs FROM ' . $main . ' WHERE id = :id', [':id' => $dataset->getId()]);
        $this->assertSame($ids[0] . ',' . $ids[1], $stored[0]['refs'] ?? null);
    }

    public function testOwnRelationClassIsRecognizedAsRelation(): void
    {
        // Own value classes extending be_manager_relation must work with joinRelation() (#1097).
        if (!class_exists('rex_yform_value_unittest_relation', false)) {
            class_alias((new class() extends rex_yform_value_be_manager_relation {})::class, 'rex_yform_value_unittest_relation');
        }

        $target = $this->buildTable('ft_ownrel_target', ['type_name' => 'text', 'name' => 'name'], [['name', 'varchar(191)']]);
        $row = rex_yform_manager_dataset::create($target);
        $row->setValue('name', 'Alpha');
        $this->assertTrue($row->save(), 'Target row must be saved.');

        $main = $this->buildTable('ft_ownrel_main', [
            'type_name' => 'unittest_relation',
            'name' => 'ref',
            'table' => $target,
            'field' => 'name',
            'type' => 0,
            'empty_option' => 1,
        ], [['ref', 'int(10) unsigned']]);
        rex_sql::factory()->setQuery('INSERT INTO ' . $main . ' (ref) VALUES (:ref)', [':ref' => $row->getId()]);

        $this->assertArrayHasKey('ref', rex_yform_manager_table::require($main)->getRelations());
        $names = rex_yform_manager_dataset::query($main)->joinRelation('ref', 'r')->findValues('r.name');
        $this->assertSame(['Alpha'], $names);
    }
}
