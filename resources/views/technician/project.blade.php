@extends('layouts.technician')

@section('title', $lop->incident)
@section('header', $lop->incident)

@section('content')
@php
    $evidenceFor = function (string $category, ?int $designatorId = null) use ($state) {
        return $state['evidences']->filter(function ($evidence) use ($category, $designatorId) {
            return $evidence->category?->value === $category
                && ($designatorId === null || $evidence->designator_id === $designatorId);
        });
    };
    $requestLetters = $evidenceFor('request_letter');
    $hasAdminRequestLetter = $requestLetters->contains(fn ($evidence) => in_array(
        $evidence->uploader?->role?->code,
        [\App\Enums\UserRole::SUPER_ADMIN->value, \App\Enums\UserRole::ADMIN->value],
        true
    ));
@endphp

@if ($lop->status_lop !== \App\Enums\LopStatus::ASSIGNED)
    <section id="technician-workflow-stepper" class="rounded-2xl border border-ink-100 bg-white p-4 shadow-sm dark:border-ink-800 dark:bg-ink-900">
        <div class="mb-3 flex items-center justify-between gap-3">
            <a href="{{ route('technician.inbox') }}" class="inline-flex min-h-10 items-center gap-2 rounded-xl bg-ink-100 px-3 text-xs font-bold text-ink-600 transition hover:bg-ink-200 dark:bg-ink-800 dark:text-ink-300 dark:hover:bg-ink-700" aria-label="Kembali ke Inbox">
                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7" /></svg>
                Kembali
            </a>
            <div class="text-right"><h2 class="text-sm font-extrabold">Step {{ $step }} dari 6</h2><p class="mt-1 text-[10px] font-semibold text-ink-400">{{ collect([$state['step1Complete'], $state['step2Complete'], $state['step3Complete'], $state['step4Complete'], $state['step5Complete'], $state['step6Complete']])->filter()->count() }}/6 lengkap</p></div>
        </div>
        <x-lop-progress-stepper :current="$step" :state="$state" :max-step="$maxStep ?? $state['currentStep']" />
    </section>
@else
    <a href="{{ route('technician.inbox') }}" class="inline-flex min-h-10 items-center rounded-xl bg-ink-100 px-3 text-xs font-bold text-ink-600 transition hover:bg-ink-200 dark:bg-ink-800 dark:text-ink-300 dark:hover:bg-ink-700">← Kembali ke Inbox</a>
@endif

<section id="technician-project-summary" class="mt-4 rounded-3xl bg-ink-900 p-4 text-white shadow-xl shadow-ink-900/10">
    <div class="flex items-start justify-between gap-3">
        <div class="min-w-0 flex-1"><p class="text-[10px] font-bold uppercase tracking-[.12em] text-brand-300">Nama LOP</p><h1 class="mt-1 wrap-break-word text-sm font-extrabold leading-6">{{ $lop->nama_lop }}</h1></div>
        <x-lop-status-badge :status="$lop->status_lop" />
    </div>
    <div class="mt-3 flex flex-wrap gap-x-4 gap-y-2 rounded-xl bg-white/8 px-3 py-2 text-xs">
        <p><span class="text-ink-300">Branch</span> <span class="ml-1 font-bold">{{ $lop->locationBranchName() }}</span></p>
        <p><span class="text-ink-300">STO</span> <span class="ml-1 font-bold">{{ $lop->locationServiceAreaName() }}</span></p>
    </div>
</section>

@unless ($hasActiveAssignment)
    <div role="status" class="mt-4 rounded-2xl border border-amber-200 bg-amber-50 p-4 text-xs leading-5 text-amber-800 dark:border-amber-900/60 dark:bg-amber-950/30 dark:text-amber-200">
        Assignment LOP ini sudah tidak aktif untuk akun Anda. Halaman hanya dapat ditinjau; hubungi Admin jika pekerjaan perlu ditugaskan kembali.
    </div>
@endunless

@if ($showBoqReview)
    @include('technician.partials.boq-review')
@endif

@if ($lop->status_lop === \App\Enums\LopStatus::ASSIGNED)
    <section class="mt-5 rounded-3xl border border-brand-100 bg-white p-5 text-center dark:border-brand-900 dark:bg-ink-900">
        <div class="mx-auto grid h-14 w-14 place-items-center rounded-2xl bg-brand-50 text-brand-600 dark:bg-brand-900/20 dark:text-brand-300">
            <svg class="h-7 w-7" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75L11.25 15 15 9.75m-3-7.036A11.959 11.959 0 013.598 6 11.99 11.99 0 003 9.749c0 5.592 3.824 10.29 9 11.623 5.176-1.332 9-6.03 9-11.622 0-1.31-.21-2.571-.598-3.751"/></svg>
        </div>
        <h2 class="mt-4 text-lg font-extrabold">Siap mulai pekerjaan?</h2>
        <p class="mx-auto mt-2 max-w-xs text-xs leading-5 text-ink-500">Pickup menandai bahwa Work Order sudah Anda terima dan membuka workflow lapangan.</p>
        @if ($hasActiveAssignment)
            <form method="POST" action="{{ route('technician.projects.pickup', $lop) }}" class="mt-5">@csrf
                <button class="min-h-12 w-full rounded-2xl bg-brand-600 px-5 text-sm font-extrabold text-white shadow-lg shadow-brand-600/20 active:scale-[.99]">Pickup Order</button>
            </form>
        @endif
    </section>
@elseif ($lop->status_lop === \App\Enums\LopStatus::REJECTED)
    <section class="mt-5 rounded-3xl border border-brand-200 bg-brand-50 p-5 dark:border-brand-900 dark:bg-brand-900/10">
        <h2 class="text-base font-extrabold text-brand-700 dark:text-brand-300">Project perlu diperbaiki</h2>
        <p class="mt-2 text-xs leading-5 text-brand-700/80 dark:text-brand-300/80">Buka step bertanda reject untuk melihat alasan penolakan dan mengganti evidence. Gunakan Mulai perbaikan untuk melanjutkan workflow.</p>

        @if ($hasActiveAssignment)
            <form method="POST" action="{{ route('technician.projects.resume', $lop) }}" class="mt-4">@csrf<button class="min-h-12 w-full rounded-2xl bg-brand-600 text-sm font-extrabold text-white">Mulai perbaikan</button></form>
        @endif
    </section>
@elseif (in_array($lop->status_lop, [\App\Enums\LopStatus::WAITING_APPROVAL, \App\Enums\LopStatus::COMPLETED], true))
    <section class="mt-5 rounded-3xl border border-ink-100 bg-white p-6 text-center dark:border-ink-800 dark:bg-ink-900">
        <div class="mx-auto grid h-14 w-14 place-items-center rounded-full {{ $lop->status_lop === \App\Enums\LopStatus::COMPLETED ? 'bg-emerald-50 text-emerald-600 dark:bg-emerald-900/20 dark:text-emerald-300' : 'bg-amber-50 text-amber-600 dark:bg-amber-900/20 dark:text-amber-300' }}">
            <svg class="h-7 w-7" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75L11.25 15 15 9.75m-3-7.036A11.959 11.959 0 013.598 6 11.99 11.99 0 003 9.749c0 5.592 3.824 10.29 9 11.623"/></svg>
        </div>
        <h2 class="mt-4 text-lg font-extrabold">{{ $lop->status_lop === \App\Enums\LopStatus::COMPLETED ? 'Project selesai' : 'Menunggu approval' }}</h2>
        <p class="mt-2 text-xs leading-5 text-ink-500">{{ $lop->status_lop === \App\Enums\LopStatus::COMPLETED ? 'Seluruh workflow dan approval telah selesai.' : 'Evidence sedang diperiksa. Anda akan menerima notifikasi hasil review.' }}</p>
        <div class="mt-5 grid grid-cols-2 gap-3"><div class="rounded-xl bg-ink-50 p-3 dark:bg-ink-800"><p class="text-lg font-extrabold">{{ $state['items']->count() }}</p><p class="text-[10px] text-ink-500">Material</p></div><div class="rounded-xl bg-ink-50 p-3 dark:bg-ink-800"><p class="text-lg font-extrabold">{{ $state['evidences']->count() }}</p><p class="text-[10px] text-ink-500">Evidence</p></div></div>
    </section>
@endif

@if ($lop->status_lop !== \App\Enums\LopStatus::ASSIGNED)
    @if ($readOnly)
        @if ($hasActiveAssignment)
            <p class="mt-3 text-xs leading-5 text-ink-500 dark:text-ink-400">Pilih tahap untuk melihat evidence. Foto milik Anda yang belum approved dapat dihapus untuk koreksi. Foto approved harus direset admin terlebih dahulu.</p>
        @else
            <p class="mt-3 text-xs leading-5 text-ink-500 dark:text-ink-400">Pilih tahap untuk meninjau evidence project ini.</p>
        @endif
        @include('technician.partials.step-review')
    @else
    @if ($step === 6)
        @if ($canEditBaBongkar)
            @include('technician.partials.ba-bongkar')
        @else
            <section class="mt-5 space-y-3 rounded-2xl border border-amber-200 bg-amber-50 p-4 dark:border-amber-900/60 dark:bg-amber-950/30">
                <p class="text-sm font-extrabold text-amber-900 dark:text-amber-100">BA Bongkar belum bisa diubah</p>
                <p class="text-xs leading-5 text-amber-800 dark:text-amber-200">Selesaikan tahap Evidence Pra agar status project menjadi Progress. Form BA Bongkar dapat disimpan setelah itu.</p>
                @include('ba-bongkar.summary', ['showHeading' => false])
            </section>
        @endif
    @elseif ($step === 1)
        @php
            $materialRows = $state['items']->values()->map(fn ($item, $index) => [
                'designator_id' => (string) $item->designator_id,
                'qty' => (int) round((float) $item->qty),
                'open' => $index === 0,
                'label' => $item->designator->code.' · '.$item->designator->item_name,
                'legacy_service' => ! $lop->includesBoqServices() && mb_strtoupper((string) $item->designator?->type?->code) === 'JASA',
            ]);
            if ($materialRows->isEmpty()) $materialRows = collect([['designator_id' => '', 'qty' => 1, 'open' => true, 'legacy_service' => false]]);
            $materialOptions = $designators->map(fn ($d) => [
                'id' => (string) $d->id_designator,
                'label' => $d->code.' — '.$d->item_name.' ('.$d->unit.')',
                's' => mb_strtolower($d->code.' '.$d->item_name),
            ])->values();
        @endphp
        <section class="mt-5" x-data="{ items: {{ Illuminate\Support\Js::from($materialRows) }}, materials: {{ Illuminate\Support\Js::from($materialOptions) }} }">
            <div class="mb-3"><p class="text-[11px] font-bold uppercase tracking-[.14em] text-brand-600 dark:text-brand-400">Step 1</p><h2 class="mt-1 text-lg font-extrabold">Reservasi material{{ $lop->includesBoqServices() ? ' dan jasa' : '' }}</h2><p class="mt-1 text-xs leading-5 text-ink-500">{{ $lop->includesBoqServices() ? 'LOP CAPEX dapat memilih designator MATERIAL atau JASA.' : 'LOP OPEX hanya dapat memilih designator MATERIAL.' }} Semua item yang direservasi wajib memiliki evidence Progress/After dan qty aktual.</p></div>
            <div class="mb-3 flex items-center justify-between gap-3 rounded-2xl border {{ $reservationPackage['package'] ? 'border-blue-200 bg-blue-50 dark:border-blue-900/60 dark:bg-blue-950/30' : 'border-amber-200 bg-amber-50 dark:border-amber-900/60 dark:bg-amber-950/30' }} px-4 py-3">
                <div><p class="text-[9px] font-extrabold uppercase tracking-wider {{ $reservationPackage['package'] ? 'text-blue-600 dark:text-blue-300' : 'text-amber-600 dark:text-amber-300' }}">Paket harga reservasi</p><p class="mt-1 text-sm font-extrabold text-ink-900 dark:text-white">{{ $reservationPackage['package']?->name ?? $reservationPackage['expected_code'] ?? 'Belum tersedia' }}</p></div>
                <span class="shrink-0 rounded-full bg-white/80 px-2.5 py-1 text-[9px] font-bold text-ink-600 shadow-sm dark:bg-ink-900/70 dark:text-ink-300">{{ $reservationPackage['source'] }}</span>
            </div>
            <form method="POST" action="{{ route('technician.projects.materials', $lop) }}" class="space-y-3">@csrf @method('PUT')
                <template x-for="(item, index) in items" :key="index">
                    <div class="rounded-2xl border border-ink-100 bg-white dark:border-ink-800 dark:bg-ink-900">
                        <div class="flex items-stretch gap-1 p-2">
                            <button type="button" @click="const next = !item.open; items.forEach(row => row.open = false); item.open = next"
                                    class="flex min-w-0 flex-1 items-center gap-3 rounded-xl px-2 py-2 text-left active:bg-ink-50 dark:active:bg-ink-800">
                                <span class="grid h-9 w-9 shrink-0 place-items-center rounded-xl bg-brand-50 text-xs font-extrabold text-brand-700 dark:bg-brand-900/20 dark:text-brand-300" x-text="index + 1"></span>
                                <span class="min-w-0 flex-1">
                                    <span class="block truncate text-xs font-bold text-ink-800 dark:text-ink-100"
                                          x-text="(materials.find(m => String(m.id) === String(item.designator_id)) || {}).label || item.label || 'Pilih item material'"></span>
                                    <span class="mt-1 block text-[10px] text-ink-400" x-text="item.legacy_service ? 'Jasa lama · hanya dapat dipertahankan' : (item.designator_id ? 'Tap untuk ubah designator' : 'Belum memilih designator')"></span>
                                </span>
                                <span class="shrink-0 rounded-lg bg-ink-100 px-2 py-1 text-[10px] font-extrabold text-ink-600 dark:bg-ink-800 dark:text-ink-300"><span x-text="item.qty || 0"></span> qty</span>
                                <svg class="h-4 w-4 shrink-0 text-ink-400 transition-transform" :class="item.open && 'rotate-180'" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M19.5 8.25L12 15.75 4.5 8.25"/></svg>
                            </button>
                            <button type="button" @click="items.splice(index, 1)" x-show="items.length > 1" :disabled="item.legacy_service"
                                    class="grid w-10 shrink-0 place-items-center rounded-xl text-ink-400 hover:bg-brand-50 hover:text-brand-600 disabled:cursor-not-allowed disabled:opacity-40" :aria-label="item.legacy_service ? 'Jasa lama tidak dapat dihapus dari workflow aktif' : 'Hapus item reservasi'" :title="item.legacy_service ? 'Jasa lama dipertahankan agar workflow berjalan tidak berubah' : 'Hapus item reservasi'">
                                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                            </button>
                        </div>
                        <div x-show="item.open" x-cloak x-transition.opacity class="border-t border-ink-100 p-3 dark:border-ink-800">
                            <div class="grid gap-3 sm:grid-cols-[minmax(0,1fr)_110px]">
                                <div class="relative"
                                     x-data="{ pickerOpen: false, q: '', limit: 8, all: materials, get matches() { const t = this.q.trim().toLowerCase(); return t ? this.all.filter(x => x.s.includes(t)) : this.all; } }"
                                     @click.outside="pickerOpen = false" @keydown.escape="pickerOpen = false">
                                    <label class="text-[10px] font-bold uppercase tracking-wide text-ink-400">Item designator</label>
                                    <input type="hidden" :name="`items[${index}][designator_id]`" :value="item.designator_id">
                                    <button type="button" @click="pickerOpen = !pickerOpen" :disabled="item.legacy_service === true"
                                            class="mt-1 min-h-11 w-full rounded-xl border border-ink-100 bg-white px-3 py-2 text-left text-xs dark:border-ink-700 dark:bg-ink-800"
                                            :class="item.legacy_service ? 'cursor-not-allowed bg-ink-50 text-ink-500 dark:bg-ink-900' : (item.designator_id ? 'text-ink-900 dark:text-ink-50' : 'text-ink-400')">
                                            <span class="line-clamp-2" x-text="(all.find(m => String(m.id) === String(item.designator_id)) || {}).label || 'Pilih item designator'"></span>
                                    </button>
                                    <div x-show="pickerOpen" x-cloak x-transition.opacity
                                         class="absolute left-0 right-0 z-20 mt-2 rounded-xl border border-ink-100 bg-white p-2 shadow-xl dark:border-ink-700 dark:bg-ink-800">
                                        <input type="text" x-model="q" placeholder="Cari kode atau nama…"
                                               x-ref="mq" x-effect="if (pickerOpen) $nextTick(() => $refs.mq.focus())"
                                               class="min-h-10 w-full rounded-lg border border-ink-100 bg-ink-50 px-3 text-xs dark:border-ink-700 dark:bg-ink-900">
                                        <ul class="mt-2 max-h-44 space-y-0.5 overflow-y-auto">
                                            <template x-for="m in matches.slice(0, limit)" :key="m.id">
                                                <li><button type="button" @click="item.designator_id = String(m.id); pickerOpen = false; q = ''"
                                                            class="block w-full rounded-lg px-3 py-2 text-left text-xs hover:bg-brand-50 dark:hover:bg-ink-700"
                                                            :class="String(m.id) === String(item.designator_id) ? 'bg-brand-50 font-bold text-brand-700 dark:bg-ink-700 dark:text-brand-300' : 'text-ink-700 dark:text-ink-200'" x-text="m.label"></button></li>
                                            </template>
                                            <li x-show="matches.length === 0" class="px-3 py-4 text-center text-xs text-ink-400">Tidak ada material yang cocok.</li>
                                            <li x-show="matches.length > limit" class="px-3 pt-2 text-center text-[11px] text-ink-400" x-text="`+${matches.length - limit} lainnya`"></li>
                                        </ul>
                                    </div>
                                </div>
                                <div>
                                    <label class="text-[10px] font-bold uppercase tracking-wide text-ink-400">Quantity</label>
                                    <input type="number" min="1" step="1" inputmode="numeric" x-model.number="item.qty" :name="`items[${index}][qty]`" :readonly="item.legacy_service" required
                                           class="mt-1 min-h-11 w-full rounded-xl border border-ink-100 bg-white px-3 text-sm font-bold dark:border-ink-700 dark:bg-ink-800">
                                </div>
                            </div>
                        </div>
                    </div>
                </template>
                <button type="button" @click="items.forEach(row => row.open = false); items.push({ designator_id: '', qty: 1, open: true, legacy_service: false })" class="min-h-11 w-full rounded-2xl border-2 border-dashed border-ink-200 text-xs font-bold text-ink-600 dark:border-ink-700 dark:text-ink-300">+ Tambah material</button>
                <button type="submit" :disabled="items.some(i => ! i.designator_id)" :class="items.some(i => ! i.designator_id) ? 'bg-ink-200 text-ink-400 dark:bg-ink-800 dark:text-ink-500' : 'bg-brand-600 text-white shadow-lg shadow-brand-600/20'" class="min-h-12 w-full rounded-2xl text-sm font-extrabold transition">Simpan &amp; lanjut Material Tiba</button>
            </form>
        </section>
    @elseif ($step === 2)
        <section class="mt-5 space-y-4">
            <div><p class="text-[11px] font-bold uppercase tracking-[.14em] text-brand-600 dark:text-brand-400">Step 2</p><h2 class="mt-1 text-lg font-extrabold">Evidence Material Tiba</h2><p class="mt-1 text-xs leading-5 text-ink-500">Foto material yang sudah tiba di lokasi sebelum pekerjaan dimulai.</p></div>
            @include('technician.partials.material-arrival', ['arrivalReadOnly' => false, 'arrivalAllowReplace' => true])
            <a href="{{ route('technician.projects.show', [$lop, 'step' => 3]) }}" @unless ($state['step2Complete']) aria-disabled="true" @endunless class="grid min-h-12 place-items-center rounded-2xl text-sm font-extrabold {{ $state['step2Complete'] ? 'bg-brand-600 text-white' : 'pointer-events-none cursor-not-allowed bg-ink-200 text-ink-400 dark:bg-ink-800 dark:text-ink-500' }}">{{ $state['step2Complete'] ? 'Lanjut Evidence Pra' : 'Lengkapi step ini untuk lanjut' }}</a>
        </section>
    @elseif ($step === 3)
        <section class="mt-5 space-y-4">
            <div><p class="text-[11px] font-bold uppercase tracking-[.14em] text-brand-600 dark:text-brand-400">Step 3</p><h2 class="mt-1 text-lg font-extrabold">Evidence Pra</h2><p class="mt-1 text-xs leading-5 text-ink-500">Foto kondisi awal wajib. Tag lokasi dan Capture Ticket Insera opsional.</p></div>

            @if ($lop->program_type->usesProjectStatus())
                <div>
                    <x-technician-evidence-uploader :lop="$lop" category="request_letter" type="DOCUMENT"
                        title="Surat Permintaan"
                        description="Dokumen acuan dari admin. Jika belum tersedia, Anda dapat upload beberapa PDF atau foto sekaligus."
                        :existing="$requestLetters" :allow-upload="! $hasAdminRequestLetter" :show-status="false" />
                    @if ($hasAdminRequestLetter)
                        <p class="mt-2 px-1 text-[10px] font-semibold text-emerald-600 dark:text-emerald-400">Surat Permintaan sudah disediakan admin dan siap dilihat.</p>
                    @endif
                </div>
            @endif

            @include('technician.partials.location-form')

            <div id="technician-pra-photos"><x-technician-evidence-uploader :lop="$lop" category="pre" title="Foto sebab/kondisi awal pekerjaan" description="Beberapa foto kondisi awal area pekerjaan sebelum instalasi." :existing="$evidenceFor('pre')" /></div>

            <x-technician-evidence-uploader :lop="$lop" category="insera" title="Capture Ticket Insera" description="Screenshot detail tiket dari aplikasi Insera." :existing="$evidenceFor('insera')" />

            <form id="technician-pra-complete" method="POST" novalidate action="{{ route('technician.projects.survey-complete', $lop, false) }}">@csrf<button type="submit" form="technician-pra-complete" formnovalidate class="min-h-12 w-full rounded-2xl bg-brand-600 text-sm font-extrabold text-white">Lanjut Progress</button><p class="mt-2 text-center text-[10px] text-ink-500">Lokasi boleh kosong, termasuk saat GPS gagal. Foto kondisi awal tetap wajib diupload.</p>@unless($state['step3Complete'])<p class="mt-2 rounded-md border border-amber-200 bg-amber-50 p-3 text-xs text-amber-800 dark:border-amber-900 dark:bg-amber-950/30 dark:text-amber-200">Evidence wajib belum lengkap. Pastikan Material Tiba dan foto kondisi awal sudah berhasil diupload; bukan sekadar dipilih.</p>@endunless</form>
        </section>
    @elseif ($step === 4)
        <section class="mt-5 space-y-4">
            <div><p class="text-[11px] font-bold uppercase tracking-[.14em] text-brand-600 dark:text-brand-400">Step 4</p><h2 class="mt-1 text-lg font-extrabold">Evidence Progress</h2><p class="mt-1 text-xs leading-5 text-ink-500">Dokumentasi proses instalasi untuk setiap item yang direservasi.</p></div>
            @foreach ($state['items'] as $item)
                <x-technician-evidence-uploader :lop="$lop" category="progress" :designator-id="$item->designator_id"
                    :title="'Progress · '.$item->designator->code" :description="$item->designator->item_name.' · Qty '.(int) round((float) $item->qty).' '.$item->designator->unit"
                    :existing="$evidenceFor('progress', $item->designator_id)" />
            @endforeach
            <div class="rounded-2xl border border-ink-100 bg-white p-4 dark:border-ink-800 dark:bg-ink-900">
                <div class="flex items-center justify-between"><div><p class="text-sm font-bold">Checklist progress</p><p class="mt-1 text-xs text-ink-500">{{ $state['missingProgress']->isEmpty() ? 'Semua designator sudah memiliki evidence progress.' : $state['missingProgress']->count().' designator belum lengkap.' }}</p></div><span class="grid h-9 w-9 place-items-center rounded-full {{ $state['step4Complete'] ? 'bg-emerald-50 text-emerald-600 dark:bg-emerald-900/20 dark:text-emerald-300' : 'bg-amber-50 text-amber-600 dark:bg-amber-900/20 dark:text-amber-300' }}">{{ $state['step4Complete'] ? '✓' : '!' }}</span></div>
            </div>
            <a href="{{ route('technician.projects.show', [$lop, 'step' => 5]) }}" @unless ($state['step4Complete']) aria-disabled="true" @endunless class="grid min-h-12 place-items-center rounded-2xl text-sm font-extrabold {{ $state['step4Complete'] ? 'bg-brand-600 text-white' : 'pointer-events-none cursor-not-allowed bg-ink-200 text-ink-400 dark:bg-ink-800 dark:text-ink-500' }}">{{ $state['step4Complete'] ? 'Lanjut Evidence After' : 'Lengkapi step ini untuk lanjut' }}</a>
        </section>
    @elseif ($step === 5)
        <section class="mt-5 space-y-4">
            <div><p class="text-[11px] font-bold uppercase tracking-[.14em] text-brand-600 dark:text-brand-400">Step 5</p><h2 class="mt-1 text-lg font-extrabold">Evidence After</h2><p class="mt-1 text-xs leading-5 text-ink-500">Lengkapi hasil akhir setiap item dan isi qty aktual material maupun jasa. Capture Logic Slot Port opsional.</p></div>
            @foreach ($state['items'] as $item)
                <x-technician-evidence-uploader :lop="$lop" category="after" :designator-id="$item->designator_id"
                    :title="'After · '.$item->designator->code" :description="$item->designator->item_name.' · Qty '.(int) round((float) $item->qty).' '.$item->designator->unit"
                    :existing="$evidenceFor('after', $item->designator_id)" />
            @endforeach

            <x-technician-evidence-uploader :lop="$lop" category="slot_port" title="Capture Logic Slot Port" description="Screenshot Detail Slot Port OLT" :existing="$evidenceFor('slot_port')" />

            {{-- Rekap qty aktual yang terpakai per designator --}}
            @php
                $usageRows = $state['items']->map(fn ($item) => [
                    'designator_id' => (string) $item->designator_id,
                    'code' => $item->designator->code,
                    'name' => $item->designator->item_name,
                    'unit' => $item->designator->unit,
                    'reserved' => (int) round((float) $item->qty),
                    'actual' => $item->qty_actual !== null ? (float) $item->qty_actual : '',
                ])->values();
            @endphp
            <section x-data="{ usage: {{ Illuminate\Support\Js::from($usageRows) }}, get invalid() { return this.usage.some(u => u.actual === '' || u.actual === null || !Number.isInteger(Number(u.actual)) || Number(u.actual) < 0 || Number(u.actual) > u.reserved); } }"
                     class="rounded-2xl border border-ink-100 bg-white p-4 dark:border-ink-800 dark:bg-ink-900">
                <p class="text-sm font-bold">Rekap material dan jasa terpakai</p>
                <p class="mt-1 text-xs text-ink-500">Isi qty yang benar-benar terpakai per item. Maksimal sebesar qty reservasi.</p>
                <form method="POST" action="{{ route('technician.projects.material-usage', $lop) }}" class="mt-3 space-y-2.5">@csrf @method('PUT')
                    <template x-for="(u, i) in usage" :key="u.designator_id">
                        <div class="rounded-xl border border-ink-100 p-3 dark:border-ink-800">
                            <input type="hidden" :name="`usage[${i}][designator_id]`" :value="u.designator_id">
                            <p class="text-xs font-bold" x-text="u.code"></p>
                            <p class="mt-0.5 text-[11px] text-ink-500" x-text="u.name"></p>
                            <div class="mt-2 flex items-end gap-3">
                                <div class="min-w-0">
                                    <label class="text-[10px] font-bold uppercase tracking-wide text-ink-400">Terpakai</label>
                                    <input type="number" min="0" step="1" inputmode="numeric" :max="u.reserved" x-model="u.actual" required
                                           :name="`usage[${i}][qty_actual]`"
                                           class="mt-1 min-h-11 w-28 rounded-xl border bg-white px-2 text-sm font-bold dark:bg-ink-800"
                                           :class="(u.actual !== '' && Number(u.actual) > u.reserved) ? 'border-brand-400' : 'border-ink-100 dark:border-ink-700'">
                                </div>
                                <div class="pb-2 text-[11px] text-ink-500">
                                    <span>Reservasi <span class="font-bold" x-text="u.reserved"></span> <span x-text="u.unit"></span></span>
                                    <template x-if="u.actual !== '' && Number(u.actual) >= 0 && Number(u.actual) < u.reserved">
                                        <span class="ml-2 rounded bg-amber-50 px-1.5 py-0.5 font-bold text-amber-700 dark:bg-amber-950/40 dark:text-amber-300">Sisa <span x-text="+(u.reserved - Number(u.actual)).toFixed(3)"></span> <span x-text="u.unit"></span></span>
                                    </template>
                                    <template x-if="u.actual !== '' && Number(u.actual) === u.reserved">
                                        <span class="ml-2 rounded bg-emerald-50 px-1.5 py-0.5 font-bold text-emerald-700 dark:bg-emerald-950/40 dark:text-emerald-300">Terpakai penuh</span>
                                    </template>
                                    <template x-if="u.actual !== '' && Number(u.actual) > u.reserved">
                                        <span class="ml-2 rounded bg-brand-50 px-1.5 py-0.5 font-bold text-brand-700 dark:bg-brand-950/40 dark:text-brand-300">Melebihi reservasi</span>
                                    </template>
                                </div>
                            </div>
                        </div>
                    </template>
                    <button type="submit" :disabled="invalid"
                            :class="invalid ? 'bg-ink-200 text-ink-400 dark:bg-ink-800 dark:text-ink-500' : 'bg-ink-900 text-white dark:bg-ink-700'"
                            class="min-h-11 w-full rounded-xl text-xs font-extrabold transition">Simpan rekap qty</button>
                </form>
            </section>

            @php $canSubmit = $state['step2Complete'] && $state['step3Complete'] && $state['step4Complete'] && $state['step5Complete']; @endphp
            <div class="rounded-2xl border border-ink-100 bg-white p-4 dark:border-ink-800 dark:bg-ink-900" x-data="{ showSubmitConfirm: false }">
                <div class="flex items-center justify-between"><div><p class="text-sm font-bold">Checklist akhir</p><p class="mt-1 text-xs text-ink-500">{{ $state['missingAfter']->isEmpty() ? 'Evidence after lengkap.' : $state['missingAfter']->count().' designator belum ada evidence after.' }} {{ $state['slotPortComplete'] ? 'Capture slot port tersedia.' : 'Capture slot port opsional — belum diupload.' }} {{ $state['materialUsageComplete'] ? 'Rekap qty lengkap.' : 'Rekap qty belum lengkap.' }}</p></div><span class="grid h-9 w-9 place-items-center rounded-full {{ $state['step5Complete'] ? 'bg-emerald-50 text-emerald-600 dark:bg-emerald-900/20 dark:text-emerald-300' : 'bg-amber-50 text-amber-600 dark:bg-amber-900/20 dark:text-amber-300' }}">{{ $state['step5Complete'] ? '✓' : '!' }}</span></div>
                <button type="button" @click="window.location.href = @js(route('technician.projects.show', [$lop, 'step' => 6]))" @disabled(! $canSubmit)
                        class="mt-4 min-h-12 w-full rounded-2xl text-sm font-extrabold {{ $canSubmit ? 'bg-brand-600 text-white shadow-lg shadow-brand-600/20' : 'cursor-not-allowed bg-ink-200 text-ink-400 dark:bg-ink-800 dark:text-ink-500' }}">Lanjut BA Bongkar →</button>

                <x-confirm-modal state="showSubmitConfirm"
                    title="Ajukan seluruh evidence untuk approval?"
                    message="Setelah diajukan, status project menjadi Menunggu Approval dan evidence tidak dapat diubah sampai reviewer selesai memeriksa."
                    confirm-label="Ya, ajukan"
                    :action="route('technician.projects.submit', $lop)" />
            </div>
        </section>
    @endif
    @endif
@endif
@endsection
