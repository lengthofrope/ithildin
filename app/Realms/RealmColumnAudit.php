<?php

namespace App\Realms;

use Illuminate\Support\Facades\Schema;

/**
 * Inspects the live database schema and reports realm-scoped tables that lack a non-null realm_id foreign key to realms.
 */
class RealmColumnAudit
{
    /**
     * Return the names of realm-scoped tables that break the realm column rule.
     *
     * @return list<string>
     */
    public function violations(): array
    {
        $violations = [];

        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            if (! in_array($table, config('ithildin.global_tables'), true) && ! $this->hasRealmColumn($table)) {
                $violations[] = $table;
            }
        }

        sort($violations);

        return $violations;
    }

    /**
     * Whether the table has a non-null realm_id column with a foreign key to realms.
     */
    private function hasRealmColumn(string $table): bool
    {
        return $this->isNonNullRealmColumn($table) && $this->hasRealmForeignKey($table);
    }

    /**
     * Whether the table has a realm_id column that does not accept null.
     */
    private function isNonNullRealmColumn(string $table): bool
    {
        foreach (Schema::getColumns($table) as $column) {
            if ($column['name'] === 'realm_id') {
                return ! $column['nullable'];
            }
        }

        return false;
    }

    /**
     * Whether a foreign key links the table's realm_id column to realms.
     */
    private function hasRealmForeignKey(string $table): bool
    {
        foreach (Schema::getForeignKeys($table) as $foreignKey) {
            if ($foreignKey['columns'] === ['realm_id'] && $foreignKey['foreign_table'] === 'realms') {
                return true;
            }
        }

        return false;
    }
}
