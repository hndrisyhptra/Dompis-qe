<?php

namespace App\Services;

use App\Models\QeLop;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;
use ZipArchive;

class EvidenceArchiveService
{
    /** Ekstensi yang dianggap "image" dan ikut dibungkus. */
    private const IMAGE_EXT = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'bmp', 'heic'];

    /**
     * Bungkus seluruh evidence gambar sebuah LOP ke satu file ZIP sementara.
     * Struktur di dalam ZIP: {namaLop}/{kategori}/{kode|global}-{id}.{ext}
     *
     * @return array{0: string, 1: string} [path file temp, nama file unduhan]
     *
     * @throws RuntimeException 'empty' bila tidak ada gambar; pesan lain bila gagal bikin ZIP
     */
    public function build(QeLop $lop): array
    {
        $lop->loadMissing(['evidences.designator']);

        $folder = $this->safeName($lop->nama_lop ?: $lop->incident ?: 'LOP');

        $images = $lop->evidences
            ->filter(fn ($e) => in_array($this->ext($e->file_path), self::IMAGE_EXT, true))
            ->filter(fn ($e) => Storage::disk($e->storageDisk())->exists($e->file_path))
            ->values();

        if ($images->isEmpty()) {
            throw new RuntimeException('empty');
        }

        $tmp = tempnam(sys_get_temp_dir(), 'lop_evd_');
        if ($tmp === false) {
            throw new RuntimeException('Tidak dapat menyiapkan arsip ZIP.');
        }
        $zip = new ZipArchive;

        if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            @unlink($tmp);
            throw new RuntimeException('Tidak dapat membuat arsip ZIP.');
        }

        $copies = [];
        $closed = false;
        try {
            $used = [];
            foreach ($images as $e) {
                $category = $this->safeName($e->category?->value ?? $e->step?->value ?? 'lainnya');
                $label = $this->safeName($e->designator?->code ?? 'global');
                $disk = Storage::disk($e->storageDisk());
                $ext = $this->ext($e->file_path);

                $entry = "{$folder}/{$category}/{$label}-{$e->id_evidence}.{$ext}";
                $n = 1;
                while (isset($used[$entry])) {
                    $entry = "{$folder}/{$category}/{$label}-{$e->id_evidence}-".(++$n).".{$ext}";
                }
                $used[$entry] = true;

                try {
                    $local = $disk->path($e->file_path);
                } catch (Throwable) {
                    $local = null;
                }

                if (! is_string($local) || ! is_file($local)) {
                    // Remote files are spooled to disk; do not buffer full photos in PHP.
                    $local = tempnam(sys_get_temp_dir(), 'lop_evd_src_');
                    if ($local === false) {
                        throw new RuntimeException('Tidak dapat menyiapkan foto untuk arsip.');
                    }
                    $copies[] = $local;
                    $source = null;
                    $target = null;
                    try {
                        $source = $disk->readStream($e->file_path);
                        $target = fopen($local, 'wb');
                        if (! is_resource($source) || ! is_resource($target)
                            || stream_copy_to_stream($source, $target) === false) {
                            throw new RuntimeException('Foto tidak dapat dibaca untuk arsip.');
                        }
                    } finally {
                        if (is_resource($source)) {
                            fclose($source);
                        }
                        if (is_resource($target)) {
                            fclose($target);
                        }
                    }
                }
                if (! $zip->addFile($local, $entry)) {
                    throw new RuntimeException('Foto tidak dapat ditambahkan ke arsip.');
                }
            }

            if (! $zip->close()) {
                throw new RuntimeException('Tidak dapat menyelesaikan arsip ZIP.');
            }
            $closed = true;

            return [$tmp, $folder.'.zip'];
        } finally {
            if (! $closed) {
                try {
                    $zip->close();
                } catch (Throwable) {
                    // Keep the original failure; the partial archive is removed below.
                }
                @unlink($tmp);
            }
            // ZipArchive reads addFile sources at close(), so retain them until now.
            foreach ($copies as $copy) {
                @unlink($copy);
            }
        }
    }

    private function ext(?string $path): string
    {
        return strtolower(pathinfo((string) $path, PATHINFO_EXTENSION));
    }

    /**
     * Sisakan huruf/angka/spasi/titik/strip/underscore; sisanya jadi underscore.
     * Aman dipakai sebagai nama file ZIP maupun nama folder/entry di dalamnya.
     */
    private function safeName(string $name): string
    {
        $clean = preg_replace('/[^\p{L}\p{N} ._-]+/u', '_', trim($name));
        $clean = preg_replace('/_{2,}/', '_', (string) $clean);

        return trim((string) $clean, ' ._-') ?: 'LOP';
    }
}
