<?php

namespace App\Support;

use DateTimeImmutable;
use Illuminate\Database\Query\Builder;

/**
 * Sumber canonical tanggal laporan incident: kolom reported date yang
 * dipetakan pada koneksi read-only sumber ticket. Bukan kolom waktu status,
 * bukan `created_at`, dan bukan tanggal pembuatan LOP.
 *
 * Nilai di lapangan campuran: ISO (YYYY-MM-DD, sering disertai waktu) dan
 * hari-dulu DD/MM/YYYY. Tanggal kosong atau tidak terbaca tetap tampil bila
 * tanpa filter, tetapi tidak pernah masuk rentang yang dipilih.
 *
 * Ekspresi ini dipakai bersama oleh monitoring tiket dan filter halaman yang
 * berbasis qe_lops agar parse-nya tidak terpecah jadi dua versi.
 */
class TicketReportedDate
{
    /**
     * Batas bawah reported_date yang boleh dibaca Monitoring Incident.
     * Nilai env divalidasi ulang; bila tidak valid, kembali ke 1 September 2026.
     */
    public static function floor(): string
    {
        return self::normalize((string) config('incident-monitoring.reported_from')) ?? '2026-09-01';
    }

    /** Ekspresi SQL yang menghasilkan DATE dari reported_date campuran. */
    public static function expression(string $driver, string $column = 'reported_date'): string
    {
        if ($driver === 'pgsql') {
            return self::postgresExpression($column);
        }

        $value = "TRIM({$column})";
        if ($driver === 'sqlite') {
            $rest = "SUBSTR({$value}, INSTR({$value}, '/') + 1)";
            $day = "SUBSTR({$value}, 1, INSTR({$value}, '/') - 1)";
            $month = "SUBSTR({$rest}, 1, INSTR({$rest}, '/') - 1)";
            $year = "SUBSTR({$rest}, INSTR({$rest}, '/') + 1, 4)";
            $slashDate = "DATE(PRINTF('%04d-%02d-%02d', {$year}, {$month}, {$day}))";
        } else {
            $slashDate = "DATE(STR_TO_DATE({$value}, '%d/%m/%Y'))";
        }

        return "CASE WHEN INSTR({$value}, '/') > 0 THEN {$slashDate} ELSE DATE({$value}) END";
    }

    /** Parse date/timestamp or legacy DD/MM/YYYY text on PostgreSQL. */
    private static function postgresExpression(string $column): string
    {
        $value = "BTRIM(CAST({$column} AS TEXT))";
        $slash = "POSITION('/' IN {$value}) > 0";
        $day = "SPLIT_PART({$value}, '/', 1)";
        $month = "SPLIT_PART({$value}, '/', 2)";
        $year = "SPLIT_PART({$value}, '/', 3)";
        $slashDate = "TO_DATE(LPAD({$day}, 2, '0') || '/' || LPAD({$month}, 2, '0') || '/' || {$year}, 'DD/MM/YYYY')";
        $slashCanonical = "LPAD({$day}, 2, '0') || '/' || LPAD({$month}, 2, '0') || '/' || {$year}";
        $iso = "LEFT({$value}, 10)";
        $isoDate = "TO_DATE({$iso}, 'YYYY-MM-DD')";

        return "CASE
            WHEN {$value} = '' THEN NULL
            WHEN {$slash} THEN CASE
                WHEN {$value} ~ '^[0-9]{1,2}/[0-9]{1,2}/[0-9]{4}$' THEN CASE
                    WHEN CAST({$day} AS INTEGER) BETWEEN 1 AND 31
                        AND CAST({$month} AS INTEGER) BETWEEN 1 AND 12 THEN CASE
                            WHEN TO_CHAR({$slashDate}, 'DD/MM/YYYY') = {$slashCanonical}
                            THEN {$slashDate} END
                END
            END
            WHEN {$value} ~ '^[0-9]{4}-[0-9]{2}-[0-9]{2}' THEN CASE
                WHEN CAST(SUBSTRING({$iso}, 6, 2) AS INTEGER) BETWEEN 1 AND 12
                    AND CAST(SUBSTRING({$iso}, 9, 2) AS INTEGER) BETWEEN 1 AND 31 THEN CASE
                        WHEN TO_CHAR({$isoDate}, 'YYYY-MM-DD') = {$iso}
                        THEN {$isoDate} END
            END
            ELSE NULL
        END";
    }

    /**
     * Terapkan rentang inclusive; batas yang kosong dibiarkan terbuka.
     *
     * Mengembalikan ekspresi tanggal yang dipakai untuk pemanggil yang juga
     * perlu membacanya (misalnya saat menampilkan kolom reported_day).
     */
    public static function applyRange(Builder $query, string $driver, string $from, string $to, string $column = 'reported_date'): string
    {
        $reportedDate = self::expression($driver, $column);

        if ($from !== '') {
            $query->whereRaw("{$reportedDate} >= ?", [$from]);
        }

        if ($to !== '') {
            $query->whereRaw("{$reportedDate} <= ?", [$to]);
        }

        return $reportedDate;
    }

    /**
     * Versi PHP dari expression() untuk menyimpan tanggal ke qe_lops.reported_date.
     *
     * Mengikuti aturan yang sama: nilai berisi garis miring dibaca hari-dulu
     * (DD/MM/YYYY), selain itu ISO (YYYY-MM-DD; waktu setelahnya diabaikan).
     * Mengembalikan null bila kosong atau tidak terbaca, supaya tanggal yang
     * tidak pasti tidak pernah tersimpan sebagai tanggal palsu.
     */
    public static function normalize(?string $raw): ?string
    {
        $value = trim((string) $raw);

        if ($value === '') {
            return null;
        }

        if (str_contains($value, '/')) {
            $parts = array_map('intval', explode('/', $value, 3));
            if (count($parts) !== 3) {
                return null;
            }

            [$day, $month, $year] = $parts;
            $value = sprintf('%04d-%02d-%02d', $year, $month, $day);
        } else {
            $value = substr($value, 0, 10);
        }

        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        // Pencocokan ulang menangkap tanggal kalender tidak valid seperti 2026-02-30.
        return $parsed !== false && $parsed->format('Y-m-d') === $value ? $value : null;
    }
}
