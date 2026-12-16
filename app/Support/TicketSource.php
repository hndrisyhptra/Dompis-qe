<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class TicketSource
{
    private const DEFAULT_COLUMNS = [
        'id' => 'id_ticket',
        'incident' => 'incident',
        'type' => 'jenis_tiket_2',
        'workzone' => 'workzone',
        'reported_date' => 'reported_date',
    ];

    private const CANONICAL_ALIASES = [
        'id' => 'id_ticket',
        'incident' => 'incident',
        'type' => 'jenis_tiket_2',
        'workzone' => 'workzone',
        'reported_date' => 'reported_date',
    ];

    /** Return a query builder for the configured, read-only source table. */
    public static function query(): Builder
    {
        $connection = DB::connection('mysql_dompis');
        $query = $connection->table(self::identifier(
            (string) config('database.connections.mysql_dompis.ticket_table', 'tickets'),
            'tabel',
        ));
        $obsoleteColumn = config('database.connections.mysql_dompis.ticket_obsolete_column');

        if (is_string($obsoleteColumn) && trim($obsoleteColumn) !== '') {
            $query->where(self::identifier($obsoleteColumn, 'kolom status obsolete'), false);
        }

        return $query;
    }

    public static function column(string $name): string
    {
        if (! array_key_exists($name, self::DEFAULT_COLUMNS)) {
            throw new InvalidArgumentException('Kolom sumber ticket tidak dikenal.');
        }

        $column = config('database.connections.mysql_dompis.ticket_columns.'.$name, self::DEFAULT_COLUMNS[$name]);

        return self::identifier((string) $column, 'kolom');
    }

    /** A grammar-quoted source column for use in a fixed raw SQL expression. */
    public static function rawColumn(string $name): string
    {
        return DB::connection('mysql_dompis')->getQueryGrammar()->wrap(self::column($name));
    }

    /** Canonical aliases let application code consume the same row shape across source schemas. */
    public static function canonicalSelect(array $names): array
    {
        return array_map(fn (string $name): string => self::column($name).' as '.self::CANONICAL_ALIASES[$name], $names);
    }

    private static function identifier(string $value, string $kind): string
    {
        if (! preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]*\z/', $value)) {
            throw new InvalidArgumentException("Nama {$kind} sumber ticket tidak valid.");
        }

        return $value;
    }
}
