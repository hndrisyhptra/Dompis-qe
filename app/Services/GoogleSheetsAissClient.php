<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class GoogleSheetsAissClient
{
    private const MAX_DATA_ROWS = 10000;

    /**
     * Read the AISS identifiers and status by header name. Formula cells are
     * returned separately so the existing AISS importer can reject them.
     *
     * @return array{sheet: string, header_row: int, range_count: int, read_counts: array<string, int>, rows: array<int, array{row_number: int, data: array{ihld_id: string, nama_lop: string, status_aiss: string, incident: string}, formula: bool}>}
     */
    public function readAissRows(): array
    {
        $spreadsheetId = trim((string) config('services.aiss_google_sheets.spreadsheet_id'));
        $sheetName = trim((string) config('services.aiss_google_sheets.sheet_name'));
        if ($spreadsheetId === '' || $sheetName === '') {
            throw new RuntimeException('Konfigurasi Google Sheet AISS belum lengkap.');
        }

        $token = $this->accessToken();
        $quotedSheet = "'".str_replace("'", "''", $sheetName)."'";
        $headerRange = $quotedSheet.'!A1:Y20';
        $headerResponse = $this->getValues($spreadsheetId, $headerRange, $token, 'FORMATTED_VALUE');
        $headerRows = $headerResponse['values'] ?? [];
        $headerRowIndex = null;
        $columnIndexes = [];

        foreach ($headerRows as $index => $row) {
            $normalized = array_map(fn ($value) => $this->normalizeHeader((string) $value), $row);
            $candidate = [];
            foreach (['ihld_id' => 'id ihld', 'nama_lop' => 'nama program', 'status_aiss' => 'status', 'incident' => 'incident'] as $key => $header) {
                $column = array_search($header, $normalized, true);
                if ($column === false) {
                    continue 2;
                }
                $candidate[$key] = (int) $column;
            }
            $headerRowIndex = $index;
            $columnIndexes = $candidate;
            break;
        }

        if ($headerRowIndex === null) {
            throw new RuntimeException('Header Google Sheet tidak cocok. Wajib ada ID IHLD, NAMA PROGRAM, STATUS, dan INCIDENT.');
        }

        $headerRowNumber = $headerRowIndex + 1;
        $firstDataRow = $headerRowNumber + 1;
        $lastDataRow = $headerRowNumber + self::MAX_DATA_ROWS + 1;
        $keys = ['ihld_id', 'nama_lop', 'status_aiss', 'incident'];
        $ranges = [];
        foreach ($keys as $key) {
            $column = $this->columnName($columnIndexes[$key]);
            $ranges[] = $quotedSheet."!{$column}{$firstDataRow}:{$column}{$lastDataRow}";
        }

        $formattedRanges = [];
        $formulaRanges = [];
        foreach ($ranges as $range) {
            $formattedRanges[] = $this->getValues($spreadsheetId, $range, $token, 'FORMATTED_VALUE');
            $formulaRanges[] = $this->getValues($spreadsheetId, $range, $token, 'FORMULA');
        }
        $rowCount = 0;
        foreach ($formattedRanges as $range) {
            $rowCount = max($rowCount, count($range['values'] ?? []));
        }
        if ($rowCount > self::MAX_DATA_ROWS) {
            throw new RuntimeException('Google Sheet melebihi batas 10.000 baris data untuk sinkronisasi AISS.');
        }

        $rows = [];
        for ($offset = 0; $offset < $rowCount; $offset++) {
            $data = [];
            $hasFormula = false;
            foreach ($keys as $keyIndex => $key) {
                $value = $formattedRanges[$keyIndex]['values'][$offset][0] ?? '';
                $formulaValue = $formulaRanges[$keyIndex]['values'][$offset][0] ?? null;
                $data[$key] = trim((string) $value);
                $hasFormula = $hasFormula || (is_string($formulaValue) && str_starts_with(trim($formulaValue), '='));
            }

            if (implode('', $data) === '') {
                continue;
            }

            $rows[] = [
                'row_number' => $firstDataRow + $offset,
                'data' => $data,
                'formula' => $hasFormula,
            ];
        }

        return [
            'sheet' => $sheetName,
            'header_row' => $headerRowNumber,
            'range_count' => count($formattedRanges),
            'read_counts' => array_combine($keys, array_pad(array_map(fn ($range) => count($range['values'] ?? []), $formattedRanges), count($keys), 0)),
            'rows' => $rows,
        ];
    }

    private function accessToken(): string
    {
        $credentialsPath = trim((string) config('services.aiss_google_sheets.credentials_path'));
        if ($credentialsPath === '' || ! is_file($credentialsPath) || ! is_readable($credentialsPath)) {
            throw new RuntimeException('File kredensial service account Google tidak tersedia atau tidak dapat dibaca.');
        }

        $credentials = json_decode((string) file_get_contents($credentialsPath), true);
        $clientEmail = is_array($credentials) ? trim((string) ($credentials['client_email'] ?? '')) : '';
        $privateKey = is_array($credentials) ? (string) ($credentials['private_key'] ?? '') : '';
        if (! is_array($credentials) || ($credentials['type'] ?? null) !== 'service_account' || $clientEmail === '' || $privateKey === '') {
            throw new RuntimeException('File kredensial Google harus berisi service account yang valid.');
        }

        $cacheKey = 'aiss-google-access-token-'.hash('sha256', $clientEmail);

        return Cache::remember($cacheKey, now()->addMinutes(50), function () use ($credentials, $clientEmail, $privateKey): string {
            $issuedAt = time();
            $header = ['alg' => 'RS256', 'typ' => 'JWT'];
            if (! empty($credentials['private_key_id'])) {
                $header['kid'] = $credentials['private_key_id'];
            }
            $claims = [
                'iss' => $clientEmail,
                'scope' => 'https://www.googleapis.com/auth/spreadsheets.readonly',
                'aud' => 'https://oauth2.googleapis.com/token',
                'iat' => $issuedAt,
                'exp' => $issuedAt + 3600,
            ];
            $unsigned = $this->base64UrlEncode(json_encode($header, JSON_THROW_ON_ERROR))
                .'.'.$this->base64UrlEncode(json_encode($claims, JSON_THROW_ON_ERROR));
            $key = openssl_pkey_get_private($privateKey);
            if ($key === false || ! openssl_sign($unsigned, $signature, $key, OPENSSL_ALGO_SHA256)) {
                throw new RuntimeException('Kredensial service account Google tidak dapat digunakan untuk autentikasi.');
            }

            $response = Http::asForm()->acceptJson()->connectTimeout(5)->timeout(15)->post('https://oauth2.googleapis.com/token', [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $unsigned.'.'.$this->base64UrlEncode($signature),
            ]);
            if (! $response->successful() || ! is_string($response->json('access_token'))) {
                throw new RuntimeException('Google menolak autentikasi service account (HTTP '.$response->status().').');
            }

            return $response->json('access_token');
        });
    }

    private function getValues(string $spreadsheetId, string $range, string $token, string $renderOption): array
    {
        $url = 'https://sheets.googleapis.com/v4/spreadsheets/'.rawurlencode($spreadsheetId).'/values/'.rawurlencode($range);
        $response = Http::withToken($token)->acceptJson()->connectTimeout(5)->timeout(30)->get($url, [
            'valueRenderOption' => $renderOption,
            'majorDimension' => 'ROWS',
        ]);

        return $this->responseData($response->successful(), $response->status(), $response->json());
    }

    private function responseData(bool $successful, int $status, mixed $data): array
    {
        if (! $successful || ! is_array($data)) {
            throw new RuntimeException('Google Sheets API gagal membaca data (HTTP '.$status.').');
        }

        return $data;
    }

    private function normalizeHeader(string $header): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $header)));
    }

    private function columnName(int $index): string
    {
        $name = '';
        for ($index++; $index > 0; $index = intdiv($index - 1, 26)) {
            $name = chr(65 + (($index - 1) % 26)).$name;
        }

        return $name;
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
