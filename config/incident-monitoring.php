<?php

return [
    /*
     | Batas bawah reported_date tiket Dompis yang boleh dibaca halaman
     | Monitoring Incident (Tiket Dompis). Tiket sebelum tanggal ini tidak
     | dihitung, tidak ditampilkan, dan tidak diunduh. Ubah lewat env bila
     | periode sumber berubah.
     */
    'reported_from' => env('INCIDENT_TICKET_REPORTED_FROM', '2026-09-01'),

    // Cache hanya agregat sumber, bukan detail/otorisasi. Perubahan LOP/exclude
    // mengubah fingerprint query sehingga langsung memakai snapshot baru.
    'aggregate_cache_seconds' => (int) env('INCIDENT_MONITORING_CACHE_SECONDS', 20),

    // Jumlah ID tiket nyata per job antrean untuk agregasi Monitoring Exclude.
    'chunk_size' => (int) env('INCIDENT_MONITORING_CHUNK_SIZE', 10000),

    // Snapshot agregat penuh disimpan lebih lama daripada interval segarnya.
    'snapshot_cache_seconds' => (int) env('INCIDENT_MONITORING_SNAPSHOT_CACHE_SECONDS', 600),

    // Batas SELECT dalam ms: MySQL optimizer hint atau MariaDB SET STATEMENT
    // untuk satu SELECT saja. Beri waktu lebih longgar untuk agregasi sumber
    // tiket yang besar; nilai tetap dapat diatur per environment.
    'query_timeout_ms' => (int) env('INCIDENT_MONITORING_QUERY_TIMEOUT_MS', 30000),
];
