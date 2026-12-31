<?php

namespace Yakamara\YForm\Data;

use Closure;
use Override;
use Redaxo\Core\Form\ChoiceProvider;
use Yakamara\YForm\Table\Table;
use Yakamara\YForm\Table\Tables;

use function asort;

use const SORT_FLAG_CASE;
use const SORT_NATURAL;

/**
 * The records of a table as choices (`id => label`) for the core `Choice` field, so modules, meta schemas and own
 * forms of the core can reference records:
 *
 * ```php
 * #[Choice('Ansprechpartner', choices: new RecordChoices(ContactTable::class))]
 * public ?int $contact = null;
 *
 * #[Choice('Standorte', choices: new RecordChoices('rex_location', filter: static function (Query $query): void {
 *     $query->where('status', 1);
 * }), multiple: true)]
 * public array $locations = [];
 * ```
 *
 * The labels come from {@see Record::label()}, sorted naturally. A submitted id that the filter hides is rejected as
 * an invalid choice by the `Choice` field.
 */
final readonly class RecordChoices implements ChoiceProvider
{
    /**
     * @param class-string<Table>|string $table table class or name
     * @param (Closure(Query): void)|null $filter restricts the offered records
     */
    public function __construct(
        public string $table,
        public ?Closure $filter = null,
    ) {}

    /** @return array<int, string> */
    #[Override]
    public function choices(): array
    {
        $query = Tables::get($this->table)->query();
        if (null !== $this->filter) {
            ($this->filter)($query);
        }

        $choices = [];
        foreach ($query->find() as $record) {
            $choices[(int) $record->id] = $record->label();
        }
        asort($choices, SORT_NATURAL | SORT_FLAG_CASE);

        return $choices;
    }
}
