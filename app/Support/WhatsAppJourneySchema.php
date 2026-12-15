<?php

namespace App\Support;

use Closure;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

final class WhatsAppJourneySchema
{
    public static function column(string $table, string $name, string $type, bool $nullable, ?Closure $add = null, ?string $default = null, bool $increments = false): void
    {
        $column = collect(Schema::getColumns($table))->firstWhere('name', $name);
        if ($column === null) {
            if ($add === null) {
                throw new RuntimeException("Journey column {$table}.{$name} is missing from an existing table. Inspect the table before retrying.");
            }
            Schema::table($table, $add);
            $column = collect(Schema::getColumns($table))->firstWhere('name', $name);
        }

        if ($column['type'] !== $type || $column['nullable'] !== $nullable || $column['auto_increment'] !== $increments
            || $column['generation'] !== null || ($column['default'] === null ? null : (string) $column['default']) !== $default) {
            throw new RuntimeException("Incompatible journey column {$table}.{$name}. Expected {$type}, nullable=".($nullable ? 'yes' : 'no')
                .', default='.($default ?? 'NULL').', auto_increment='.($increments ? 'yes' : 'no').'. Inspect the existing definition before retrying.');
        }
    }

    public static function index(string $table, string $name, array $columns, bool $unique): void
    {
        $index = collect(Schema::getIndexes($table))->firstWhere('name', $name);
        if ($index === null) {
            Schema::table($table, function (Blueprint $blueprint) use ($name, $columns, $unique): void {
                match (true) {
                    $name === 'primary' => $blueprint->primary($columns),
                    $unique => $blueprint->unique($columns, $name),
                    default => $blueprint->index($columns, $name),
                };
            });

            return;
        }

        $prefixed = DB::table('information_schema.statistics')->where('table_schema', DB::connection()->getDatabaseName())
            ->where('table_name', $table)->where('index_name', $name)->whereNotNull('sub_part')->exists();
        if ($index['columns'] !== $columns || $index['unique'] !== $unique || $index['type'] !== 'btree' || $prefixed) {
            throw new RuntimeException("Incompatible journey index {$table}.{$name}. Expected a full BTREE index over ".implode(', ', $columns)
                .($unique ? ' with uniqueness.' : ' without uniqueness.').' Inspect the existing index before retrying.');
        }
    }

    public static function foreign(string $table, string $column, string $parent, string $onDelete): void
    {
        $name = "{$table}_{$column}_foreign";
        $keys = collect(Schema::getForeignKeys($table));
        $key = $keys->firstWhere('name', $name);
        if ($key === null && $keys->contains(fn (array $existing): bool => in_array($column, $existing['columns'], true))) {
            throw new RuntimeException("Unexpected foreign key on {$table}.{$column}. Inspect the constraint before retrying.");
        }
        if ($key === null) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->foreign($column, $name)->references('id')->on($parent)->onDelete($onDelete));

            return;
        }

        if ($key['columns'] !== [$column] || $key['foreign_schema'] !== DB::connection()->getDatabaseName()
            || $key['foreign_table'] !== $parent || $key['foreign_columns'] !== ['id']
            || $key['on_delete'] !== $onDelete || ! in_array($key['on_update'], ['restrict', 'no action'], true)) {
            throw new RuntimeException("Incompatible journey foreign key {$table}.{$name}. Expected {$parent}.id with ON DELETE {$onDelete}.");
        }
    }

    public static function dropColumns(string $table, array $columns): void
    {
        $existing = array_intersect($columns, Schema::getColumnListing($table));
        if ($existing !== []) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn(array_values($existing)));
        }
    }

    public static function rollbackBlockers(): array
    {
        $blockers = [];
        $fields = [
            'leads' => ['purchase_interest', 'test_drive_response', 'finance_assistance'],
            'test_drives' => ['feedback_rating', 'feedback_text'],
            'consents' => ['whatsapp_journey_answers'],
            'message_logs' => ['provider_delivered_at'],
        ];
        foreach ($fields as $table => $columns) {
            foreach ($columns as $column) {
                if (Schema::hasColumn($table, $column) && DB::table($table)->whereNotNull($column)->exists()) {
                    $blockers[] = "{$table}.{$column}";
                }
            }
        }
        foreach (['whatsapp_follow_up_tasks', 'pending_whatsapp_statuses'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                $blockers[] = $table;
            }
        }

        return $blockers;
    }

    public static function assertRollbackSafe(): void
    {
        $blockers = self::rollbackBlockers();
        if ($blockers !== []) {
            throw new RuntimeException('WhatsApp journey schema rollback blocked by recorded history in '.implode(', ', $blockers)
                .'. Retain the additive schema and use udo:preflight-whatsapp-rollback before any schema reversal.');
        }
    }

    public static function migrationApplied(string $migration): bool
    {
        return Schema::hasTable('migrations') && DB::table('migrations')->where('migration', $migration)->exists();
    }

    public static function assertColumnsEmpty(string $table, array $columns): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }
        $nonEmpty = [];
        foreach ($columns as $column) {
            if (Schema::hasColumn($table, $column) && DB::table($table)->whereNotNull($column)->exists()) {
                $nonEmpty[] = "{$table}.{$column}";
            }
        }
        if ($nonEmpty !== []) {
            throw new RuntimeException('Schema rollback blocked by recorded history in '.implode(', ', $nonEmpty).'.');
        }
    }

    public static function assertTableEmpty(string $table): void
    {
        if (Schema::hasTable($table) && DB::table($table)->exists()) {
            throw new RuntimeException("Schema rollback blocked by recorded history in {$table}.");
        }
    }
}
