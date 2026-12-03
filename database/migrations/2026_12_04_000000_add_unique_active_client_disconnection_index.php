<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const SCHEMA = 'public';
    private const TABLE = 'client_disconnections';
    private const INDEX = 'client_disconnections_one_active_per_client';
    private const EXPECTED_KEY_COLUMN = 'client_id';
    private const EXPECTED_PREDICATE = 'reconnected_at is null';

    /**
     * Uses Laravel's default migration transaction behavior ($withinTransaction = true).
     * Ordinary PostgreSQL CREATE INDEX is transactional. Do NOT use
     * CREATE INDEX CONCURRENTLY, which cannot run inside a transaction block.
     */

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            throw new RuntimeException('This migration requires PostgreSQL (pgsql driver).');
        }

        $this->assertTableExistsInPublic();
        $this->assertRequiredColumnsExistInPublic();
        $this->assertNoConflictingRelationByName();

        $existing = $this->findIntendedIndex();
        if ($existing !== null) {
            $this->assertIndexMatchesExpectedDefinition($existing);
            return; // Exact intended index already exists; skip creation without changing it.
        }

        $duplicates = $this->duplicateActiveClientCount();
        if ($duplicates > 0) {
            throw new RuntimeException(
                'Cannot create [' . self::INDEX . ']: found ' . $duplicates
                . ' client_id(s) with more than one active disconnection (reconnected_at IS NULL). '
                . 'No records were modified; resolve duplicates manually before retrying.'
            );
        }

        DB::statement(
            'CREATE UNIQUE INDEX ' . self::quoteIdent(self::INDEX)
            . ' ON ' . self::quoteIdent(self::SCHEMA) . '.' . self::quoteIdent(self::TABLE)
            . ' (' . self::quoteIdent('client_id') . ')'
            . ' WHERE (reconnected_at IS NULL)'
        );
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        if (!$this->tableExistsInPublic()) {
            return;
        }

        // Drops ONLY this specific index in public schema. Never drops the table or records.
        // WARNING: Removing this index removes the one-active-disconnection-per-client integrity guard.
        // Do not roll back in production unless explicitly authorized.
        DB::statement(
            'DROP INDEX IF EXISTS ' . self::quoteIdent(self::SCHEMA) . '.' . self::quoteIdent(self::INDEX)
        );
    }

    private function assertTableExistsInPublic(): void
    {
        if (!$this->tableExistsInPublic()) {
            throw new RuntimeException(
                'Table [' . self::SCHEMA . '.' . self::TABLE . '] does not exist in schema [public].'
            );
        }
    }

    private function tableExistsInPublic(): bool
    {
        $row = DB::selectOne(
            <<<'SQL'
            SELECT 1
            FROM pg_catalog.pg_class c
            JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = ?
              AND c.relname = ?
              AND c.relkind IN ('r', 'p')
            LIMIT 1
            SQL,
            [self::SCHEMA, self::TABLE]
        );

        return $row !== null;
    }

    private function assertRequiredColumnsExistInPublic(): void
    {
        $required = ['client_id', 'reconnected_at'];

        $rows = DB::select(
            <<<'SQL'
            SELECT a.attname::text AS column_name
            FROM pg_catalog.pg_attribute a
            JOIN pg_catalog.pg_class c ON c.oid = a.attrelid
            JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = ?
              AND c.relname = ?
              AND a.attnum > 0
              AND NOT a.attisdropped
            SQL,
            [self::SCHEMA, self::TABLE]
        );

        $existing = [];
        foreach ($rows as $row) {
            $existing[strtolower((string) $row->column_name)] = true;
        }

        foreach ($required as $column) {
            if (!isset($existing[$column])) {
                throw new RuntimeException(
                    'Required column [' . self::SCHEMA . '.' . self::TABLE . '.' . $column
                    . '] does not exist; refusing to create index.'
                );
            }
        }
    }

    /**
     * Inspect all relations with the proposed index name across every schema.
     * Allow exactly one intended index on public.client_disconnections.
     *
     * @return array<int, object>
     */
    private function findRelationsByName(): array
    {
        return DB::select(
            <<<'SQL'
            SELECT
                n.nspname::text AS schema_name,
                c.relname::text AS relation_name,
                c.relkind::text AS relkind,
                CASE
                    WHEN c.relkind = 'i' THEN t.relname::text
                    ELSE NULL
                END AS index_table_name
            FROM pg_catalog.pg_class c
            JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
            LEFT JOIN pg_catalog.pg_index i ON i.indexrelid = c.oid
            LEFT JOIN pg_catalog.pg_class t ON t.oid = i.indrelid
            WHERE c.relname = ?
            ORDER BY n.nspname, c.relkind, c.relname, COALESCE(t.relname::text, ''), c.oid
            SQL,
            [self::INDEX]
        );
    }

    private function assertNoConflictingRelationByName(): void
    {
        $relations = $this->findRelationsByName();

        if ($relations === []) {
            return;
        }

        $intended = [];
        $conflicts = [];

        foreach ($relations as $row) {
            $schema = (string) ($row->schema_name ?? '');
            $relkind = (string) ($row->relkind ?? '');
            $table = (string) ($row->index_table_name ?? '');
            $isIntended = $schema === self::SCHEMA
                && $relkind === 'i'
                && $table === self::TABLE;

            if ($isIntended) {
                $intended[] = $row;
            } else {
                $conflicts[] = $row;
            }
        }

        if (count($intended) === 1 && $conflicts === []) {
            return; // Exactly one intended index relation name in all schemas.
        }

        $details = [];
        foreach ($relations as $row) {
            $details[] = sprintf(
                'schema=%s relation=%s relkind=%s index_table=%s',
                (string) ($row->schema_name ?? '?'),
                (string) ($row->relation_name ?? '?'),
                (string) ($row->relkind ?? '?'),
                (string) ($row->index_table_name ?? '-')
            );
        }

        throw new RuntimeException(
            'Relation/index name [' . self::INDEX . '] has a conflicting or ambiguous catalog state. '
            . 'Expected exactly one index named [' . self::INDEX . '] on ['
            . self::SCHEMA . '.' . self::TABLE . '] and no other relations with that name in any schema. '
            . 'Found: ' . implode(' | ', $details) . '. '
            . 'Refusing to continue; never silently accepting a conflicting name.'
        );
    }

    private function findIntendedIndex(): ?object
    {
        $row = DB::selectOne(
            <<<'SQL'
            SELECT
                i.indisunique,
                i.indisvalid,
                i.indisready,
                i.indisprimary,
                i.indnatts,
                i.indnkeyatts,
                am.amname::text AS access_method,
                pg_get_indexdef(i.indexrelid) AS indexdef,
                pg_get_expr(i.indpred, i.indrelid) AS predicate,
                (
                    SELECT a.attname::text
                    FROM unnest(string_to_array(i.indkey::text, ' ')::smallint[]) WITH ORDINALITY
                        AS k(attnum, ordinality)
                    JOIN pg_catalog.pg_attribute a
                      ON a.attrelid = t.oid
                     AND a.attnum = k.attnum
                     AND NOT a.attisdropped
                    WHERE k.ordinality = 1
                    LIMIT 1
                ) AS first_key_column
            FROM pg_catalog.pg_index i
            JOIN pg_catalog.pg_class idx ON idx.oid = i.indexrelid
            JOIN pg_catalog.pg_class t ON t.oid = i.indrelid
            JOIN pg_catalog.pg_namespace n ON n.oid = t.relnamespace
            JOIN pg_catalog.pg_am am ON am.oid = idx.relam
            WHERE n.nspname = ?
              AND t.relname = ?
              AND idx.relname = ?
            LIMIT 1
            SQL,
            [self::SCHEMA, self::TABLE, self::INDEX]
        );

        return $row ?: null;
    }

    private function assertIndexMatchesExpectedDefinition(object $index): void
    {
        $isUnique = $this->pgBool($index->indisunique ?? null, 'indisunique');
        $isValid = $this->pgBool($index->indisvalid ?? null, 'indisvalid');
        $isReady = $this->pgBool($index->indisready ?? null, 'indisready');
        $isPrimary = $this->pgBool($index->indisprimary ?? null, 'indisprimary');
        $accessMethod = strtolower(trim((string) ($index->access_method ?? '')));
        $indnatts = $this->requireInt($index->indnatts ?? null, 'indnatts');
        $indnkeyatts = $this->requireInt($index->indnkeyatts ?? null, 'indnkeyatts');
        $firstKeyColumn = $this->normalizeKeyColumn($index->first_key_column ?? null);
        $predicate = $this->normalizePredicate((string) ($index->predicate ?? ''));
        $indexdef = (string) ($index->indexdef ?? '[unknown]');

        $problems = [];

        if ($isUnique !== true) {
            $problems[] = 'indisunique is not true';
        }
        if ($isValid !== true) {
            $problems[] = 'indisvalid is not true';
        }
        if ($isReady !== true) {
            $problems[] = 'indisready is not true';
        }
        if ($isPrimary !== false) {
            $problems[] = 'indisprimary is not false';
        }
        if ($accessMethod !== 'btree') {
            $problems[] = 'access method is not btree';
        }
        if ($indnatts !== 1 || $indnkeyatts !== 1) {
            $problems[] = 'index must have exactly one key column and no included columns (indnatts=1, indnkeyatts=1)';
        }
        if ($firstKeyColumn !== self::EXPECTED_KEY_COLUMN) {
            $problems[] = 'key column differs (expected [' . self::EXPECTED_KEY_COLUMN . '], found [' . ($firstKeyColumn === '' ? '<empty>' : $firstKeyColumn) . '])';
        }
        if ($predicate !== self::EXPECTED_PREDICATE) {
            $problems[] = 'partial predicate differs (expected [' . self::EXPECTED_PREDICATE . '], found [' . $predicate . '])';
        }

        if ($problems !== []) {
            throw new RuntimeException(
                'Index [' . self::SCHEMA . '.' . self::INDEX . '] exists but definition differs from expected. '
                . 'Expected unique, valid, ready, non-primary btree on (client_id) WHERE (reconnected_at IS NULL), no included columns. '
                . 'Problems: ' . implode('; ', $problems) . '. '
                . 'Found indexdef: ' . $indexdef . '. '
                . 'Refusing to continue; never silently accepting a mismatched index.'
            );
        }
    }

    private function duplicateActiveClientCount(): int
    {
        $row = DB::selectOne(
            <<<'SQL'
            SELECT COUNT(*)::int AS clients_with_duplicate_active_records
            FROM (
                SELECT client_id
                FROM public.client_disconnections
                WHERE reconnected_at IS NULL
                GROUP BY client_id
                HAVING COUNT(*) > 1
            ) duplicates
            SQL
        );

        return (int) ($row->clients_with_duplicate_active_records ?? 0);
    }

    private function pgBool($value, string $field): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value)) {
            if ($value === 1) {
                return true;
            }
            if ($value === 0) {
                return false;
            }
        }

        if (is_string($value)) {
            $normalized = strtolower(trim($value));
            if (in_array($normalized, ['t', 'true', '1', 'yes', 'y', 'on'], true)) {
                return true;
            }
            if (in_array($normalized, ['f', 'false', '0', 'no', 'n', 'off'], true)) {
                return false;
            }
        }

        throw new RuntimeException(
            'Unable to normalize PostgreSQL boolean for field [' . $field . ']; refusing to guess.'
        );
    }

    private function requireInt($value, string $field): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1) {
            return (int) trim($value);
        }

        throw new RuntimeException(
            'Unable to parse integer catalog value for field [' . $field . ']; refusing to guess.'
        );
    }

    private function normalizeKeyColumn($value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_string($value) || is_int($value)) {
            return strtolower(trim((string) $value));
        }

        throw new RuntimeException(
            'Unable to normalize index key column as scalar; refusing to guess.'
        );
    }

    private function normalizePredicate(string $predicate): string
    {
        $normalized = strtolower(trim($predicate));
        $normalized = preg_replace('/\s+/', ' ', $normalized) ?? $normalized;
        $normalized = trim($normalized);

        while (str_starts_with($normalized, '(') && str_ends_with($normalized, ')')) {
            $inner = substr($normalized, 1, -1);
            if ($inner === '' || substr_count($inner, '(') !== substr_count($inner, ')')) {
                break;
            }
            $normalized = trim($inner);
        }

        return $normalized;
    }

    private static function quoteIdent(string $ident): string
    {
        return '"' . str_replace('"', '""', $ident) . '"';
    }
};
