<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class TicketSource
{
    /** Return a query builder for the configured, read-only source table. */
    public static function query(): Builder
    {
        $table = (string) config('database.connections.mysql_dompis.ticket_table', 'tickets');
        if (! preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]*\z/', $table)) {
            throw new InvalidArgumentException('Nama tabel sumber ticket tidak valid.');
        }

        return DB::connection('mysql_dompis')->table($table);
    }
}
