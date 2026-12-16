@extends('layouts.app')

@section('title', 'Dashboard')

@section('content')
@php
    $hasFilters = collect($filters)->contains(fn ($value, $key) => $key === 'period' ? $value !== 'all' : $value !== '');
    $matrixScopeFilters = array_filter($filters, fn ($value, $key) => $key === 'period' ? $value !== 'all' : $value !== '', ARRAY_FILTER_USE_BOTH);
@endphp

<div class="mx-auto max-w-7xl space-y-6" x-data="dashboardMatrixModal(@js(route('dashboard.matrix-lops', [], false)), @js($dashboardTab), @js(route('dashboard.monitoring-summary', [], false)), @js($filters), @js($dashboardDate), @js($incidentCoverageEndpoint), @js(route('dashboard.aiss-summary', [], false)), @js(route('dashboard.aiss-sync', [], false)), @js(route('dashboard.aiss-lops', [], false)), @js(route('dashboard.aiss-lops.export', [], false)))">
    <header class="flex flex-col gap-4 xl:flex-row xl:items-end xl:justify-between">
        <div>
            <div class="flex flex-wrap items-center gap-2">
                <p class="text-xs font-bold uppercase tracking-[.16em] text-brand-600 dark:text-brand-400">Operational overview</p>
                <span class="h-1 w-1 rounded-full bg-ink-300 dark:bg-ink-600"></span>
                <span class="inline-flex items-center gap-1.5 text-xs font-semibold text-ink-500 dark:text-ink-400">
                    <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 21s6.75-4.35 6.75-11.25a6.75 6.75 0 1 0-13.5 0C5.25 16.65 12 21 12 21Z"/><circle cx="12" cy="9.75" r="2.25"/></svg>
                    {{ $scopeLabel }}
                </span>
                @if ($filters['program'] !== '')
                    <span class="rounded-md border border-brand-200 bg-brand-50 px-2 py-1 text-[10px] font-bold text-brand-700 dark:border-brand-900 dark:bg-brand-950/40 dark:text-brand-300">Program: {{ \App\Enums\ProgramType::from($filters['program'])->label() }}</span>
                @endif
            </div>
            <h1 class="mt-2 text-2xl font-extrabold tracking-tight text-ink-900 dark:text-white sm:text-3xl">Dashboard Operasional</h1>
            <p class="mt-1 max-w-2xl text-sm leading-6 text-ink-500 dark:text-ink-400">
                Matrix program, status pekerjaan, dan monitoring aktivitas harian sesuai cakupan akun.
            </p>
        </div>

        @if (auth()->user()?->hasPermission('approve_evidence'))
        <div class="flex flex-wrap gap-2">
                <a href="{{ route('evidence-approval.index') }}" class="inline-flex min-h-10 items-center gap-2 rounded-md border border-ink-200 bg-white px-4 text-sm font-bold text-ink-700 transition hover:border-brand-200 hover:text-brand-700 dark:border-ink-700 dark:bg-ink-900 dark:text-ink-200 dark:hover:border-brand-800 dark:hover:text-brand-300">
                    <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="m9 12.75 2.25 2.25L15 9.75m-3-7.036A11.96 11.96 0 0 1 3.6 6 12 12 0 0 0 3 9.75c0 5.59 3.82 10.29 9 11.62 5.18-1.33 9-6.03 9-11.62 0-1.31-.21-2.57-.6-3.75h-.15c-3.2 0-6.1-1.25-8.25-3.29Z"/></svg>
                    Approval Evidence
                </a>
        </div>
        @endif
    </header>

    @if ($scopeWarning)
        <section class="flex items-start gap-3 rounded-md border border-amber-200 bg-amber-50 p-4 dark:border-amber-900/60 dark:bg-amber-950/30">
            <span class="grid h-9 w-9 shrink-0 place-items-center rounded-md bg-amber-100 text-amber-700 dark:bg-amber-900/50 dark:text-amber-300">
                <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m9.3 3.75L14.6 4.9a3 3 0 0 0-5.2 0L2.7 16.5A3 3 0 0 0 5.3 21h13.4a3 3 0 0 0 2.6-4.5ZM12 16.5h.01"/></svg>
            </span>
            <div>
                <p class="text-sm font-bold text-amber-900 dark:text-amber-200">Scope akun belum dikonfigurasi</p>
                <p class="mt-1 text-xs leading-5 text-amber-700 dark:text-amber-300">Dashboard diamankan tanpa menampilkan LOP. Hubungi Super Admin untuk melengkapi scope wilayah akun.</p>
            </div>
        </section>
    @endif

        <section class="rounded-md border border-ink-100 bg-white p-4 shadow-sm dark:border-ink-800 dark:bg-ink-900 sm:p-5">
            <div class="mb-4 flex items-center justify-between gap-3">
                <div>
                    <h2 class="text-sm font-extrabold text-ink-900 dark:text-white">Filter Dashboard</h2>
                    <p class="mt-1 text-xs text-ink-500 dark:text-ink-400">Widget, matrix, dan monitoring mengikuti filter wilayah serta tanggal laporan.</p>
                </div>
                @if ($hasFilters)
                    <span class="rounded-full bg-brand-50 px-2.5 py-1 text-[10px] font-bold uppercase tracking-wide text-brand-700 dark:bg-brand-950/40 dark:text-brand-300">Filter aktif</span>
                @endif
            </div>

            <form method="GET" action="{{ route('dashboard') }}" x-data="{ period: @js($filters['period']) }" class="space-y-4">
                <input type="hidden" name="tab" :value="dashboardTab">
                <input type="hidden" name="date" value="{{ $dashboardDate }}">
                <input type="hidden" name="program" value="{{ $filters['program'] }}">
                <div class="grid items-end gap-3 sm:grid-cols-2 xl:grid-cols-4">
                @if (! $isSuperAdmin)
                    @foreach (['region', 'branch', 'status'] as $filterKey)
                        <input type="hidden" name="{{ $filterKey }}" value="{{ $filters[$filterKey] }}">
                    @endforeach
                @else
                <label class="space-y-1.5">
                    <span class="text-[10px] font-bold uppercase tracking-wider text-ink-400">Region</span>
                    <select name="region" onchange="this.form.submit()" class="min-h-11 w-full rounded-md border border-ink-200 bg-ink-50 px-3 text-sm font-semibold outline-none transition focus:border-brand-500 focus:ring-2 focus:ring-brand-500/20 dark:border-ink-700 dark:bg-ink-800">
                        <option value="">Semua Region</option>
                        @foreach ($regions as $region)
                            <option value="{{ $region }}" @selected($filters['region'] === $region)>{{ $region }}</option>
                        @endforeach
                    </select>
                </label>

                <label class="space-y-1.5">
                    <span class="text-[10px] font-bold uppercase tracking-wider text-ink-400">Branch</span>
                    <select name="branch" class="min-h-11 w-full rounded-md border border-ink-200 bg-ink-50 px-3 text-sm font-semibold outline-none transition focus:border-brand-500 focus:ring-2 focus:ring-brand-500/20 dark:border-ink-700 dark:bg-ink-800">
                        <option value="">Semua Branch</option>
                        @foreach ($branches->when($filters['region'], fn ($items) => $items->where('region', $filters['region'])) as $branch)
                            <option value="{{ $branch->name }}" @selected($filters['branch'] === $branch->name)>{{ $branch->name }}</option>
                        @endforeach
                    </select>
                </label>

                <label class="space-y-1.5">
                    <span class="text-[10px] font-bold uppercase tracking-wider text-ink-400">Status LOP</span>
                    <select name="status" class="min-h-11 w-full rounded-md border border-ink-200 bg-ink-50 px-3 text-sm font-semibold outline-none transition focus:border-brand-500 focus:ring-2 focus:ring-brand-500/20 dark:border-ink-700 dark:bg-ink-800">
                        <option value="">Semua Status</option>
                        @foreach (\App\Enums\LopStatus::cases() as $status)
                            <option value="{{ $status->value }}" @selected($filters['status'] === $status->value)>{{ $status->label() }}</option>
                        @endforeach
                    </select>
                </label>
                @endif

                <label class="space-y-1.5">
                    <span class="text-[10px] font-bold uppercase tracking-wider text-ink-400">Periode laporan</span>
                    <select name="period" x-model="period" class="min-h-11 w-full rounded-md border border-ink-200 bg-ink-50 px-3 text-sm font-semibold outline-none focus:border-brand-500 focus:ring-2 focus:ring-brand-500/20 dark:border-ink-700 dark:bg-ink-800">
                        <option value="all">Semua tanggal</option>
                        <option value="range">Rentang tanggal</option>
                        <option value="month">Bulanan</option>
                    </select>
                </label>
                </div>

                <div class="flex flex-col gap-4 border-t border-ink-100 pt-4 dark:border-ink-800 sm:flex-row sm:items-end sm:justify-between">
                    <div class="min-h-11 flex-1">
                <div x-cloak x-show="period === 'month'" x-transition.opacity>
                    <label class="block max-w-sm space-y-1.5">
                        <span class="text-[10px] font-bold uppercase tracking-wider text-ink-400">Bulan laporan</span>
                        <input type="month" name="month" value="{{ $filters['month'] }}" x-bind:disabled="period !== 'month'" class="min-h-11 w-full rounded-md border border-ink-200 bg-ink-50 px-3 text-sm font-semibold outline-none focus:border-brand-500 focus:ring-2 focus:ring-brand-500/20 dark:border-ink-700 dark:bg-ink-800">
                    </label>
                </div>
                <div x-cloak x-show="period === 'range'" x-transition.opacity>
                    <div class="grid max-w-2xl gap-3 sm:grid-cols-2">
                        <label class="space-y-1.5">
                            <span class="text-[10px] font-bold uppercase tracking-wider text-ink-400">Tanggal laporan dari</span>
                            <input type="date" name="date_from" value="{{ $filters['date_from'] }}" x-bind:disabled="period !== 'range'" class="min-h-11 w-full rounded-md border border-ink-200 bg-ink-50 px-3 text-sm font-semibold outline-none focus:border-brand-500 focus:ring-2 focus:ring-brand-500/20 dark:border-ink-700 dark:bg-ink-800">
                        </label>
                        <label class="space-y-1.5">
                            <span class="text-[10px] font-bold uppercase tracking-wider text-ink-400">Tanggal laporan sampai</span>
                            <input type="date" name="date_to" value="{{ $filters['date_to'] }}" x-bind:disabled="period !== 'range'" class="min-h-11 w-full rounded-md border border-ink-200 bg-ink-50 px-3 text-sm font-semibold outline-none focus:border-brand-500 focus:ring-2 focus:ring-brand-500/20 dark:border-ink-700 dark:bg-ink-800">
                        </label>
                    </div>
                </div>
                <p x-cloak x-show="period === 'all'" x-transition.opacity class="pb-2 text-xs text-ink-500 dark:text-ink-400">Menampilkan seluruh LOP, tanpa batas tanggal laporan.</p>
                    </div>

                <div class="flex shrink-0 items-center justify-end gap-2">
                    <button class="min-h-10 rounded-md bg-ink-900 px-5 text-sm font-bold text-white transition hover:bg-ink-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-500 dark:bg-brand-600 dark:hover:bg-brand-700">Terapkan</button>
                    @if ($hasFilters)
                        <a href="{{ route('dashboard') }}" title="Reset filter" aria-label="Reset filter dashboard" class="grid h-11 w-11 shrink-0 place-items-center rounded-md border border-ink-200 text-ink-500 transition hover:border-brand-200 hover:text-brand-600 dark:border-ink-700 dark:hover:border-brand-800">
                            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M16.02 9.35h5.25V4.1M20.1 8.1A9 9 0 1 0 21 12"/></svg>
                        </a>
                    @endif
                </div>
            </form>
        </section>
    @if (! $isSuperAdmin)
        <section class="flex flex-col gap-3 rounded-md border border-blue-100 bg-blue-50 p-4 dark:border-blue-900/50 dark:bg-blue-950/20 sm:flex-row sm:items-center sm:justify-between">
            <div class="flex items-center gap-3">
                <span class="grid h-10 w-10 shrink-0 place-items-center rounded-md bg-blue-100 text-blue-700 dark:bg-blue-900/50 dark:text-blue-300">
                    <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M3.75 21V4.5A1.5 1.5 0 0 1 5.25 3h9A1.5 1.5 0 0 1 15.75 4.5V21m-12 0h16.5m-13.5-14.25h.01m3-.01h.01m3-.01h.01m-6.01 3.02h.01m3-.01h.01m3-.01h.01M9 21v-4.5h1.5V21"/></svg>
                </span>
                <div>
                    <p class="text-xs font-bold uppercase tracking-wider text-blue-600 dark:text-blue-300">Cakupan data Admin</p>
                    <p class="mt-1 text-sm font-extrabold text-ink-900 dark:text-white">{{ $scopeLabel }}</p>
                </div>
            </div>
            <p class="text-xs text-blue-700 dark:text-blue-300">Hanya LOP dalam cakupan wilayah akun yang ditampilkan.</p>
        </section>
    @endif

    <section class="grid grid-cols-2 gap-3 xl:grid-cols-5">
        @foreach ([
            ['total', 'Total LOP', $stats['total'], 'Seluruh project dalam cakupan', 'bg-blue-50 text-blue-700 dark:bg-blue-900/30 dark:text-blue-300'],
            ['active', 'LOP Aktif', $stats['active'], 'Belum berstatus completed', 'bg-emerald-50 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300'],
            ['review', 'Waiting Review', $stats['waiting_review'], 'Menunggu approval evidence', 'bg-amber-50 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300'],
            ['completed', 'Completed', $stats['completed'], 'Pekerjaan telah diselesaikan', 'bg-violet-50 text-violet-700 dark:bg-violet-900/30 dark:text-violet-300'],
            ['ihld', 'Belum Ada ID IHLD', $stats['missing_ihld'], $stats['ihld_completion_percentage'].'% data IHLD lengkap', 'bg-brand-50 text-brand-700 dark:bg-brand-900/30 dark:text-brand-300'],
        ] as [$key, $label, $value, $helper, $tone])
            <article class="group rounded-md border border-ink-100 bg-white p-4 shadow-sm transition hover:-translate-y-0.5 hover:border-ink-200 hover:shadow-md dark:border-ink-800 dark:bg-ink-900 dark:hover:border-ink-700 sm:p-5 {{ $loop->last ? 'col-span-2 xl:col-span-1' : '' }}">
                <div class="flex items-start justify-between gap-3">
                    <span class="grid h-10 w-10 place-items-center rounded-md {{ $tone }}">
                        @switch($key)
                            @case('total')<svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M3 7.5 12 3l9 4.5-9 4.5-9-4.5Zm0 4.5 9 4.5 9-4.5M3 16.5l9 4.5 9-4.5"/></svg>@break
                            @case('active')<svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4.5 12.75 9 17.25 19.5 6.75"/></svg>@break
                            @case('review')<svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="9"/><path stroke-linecap="round" d="M12 7.5V12l3 1.5"/></svg>@break
                            @case('completed')<svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75 11.25 15 15 9.75m6-3.75A12 12 0 0 1 12 2.7 12 12 0 0 1 3 6v3.75c0 5.59 3.82 10.29 9 11.62 5.18-1.33 9-6.03 9-11.62V6Z"/></svg>@break
                            @default<svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9.75 3.75h4.5m-7.5 0h10.5A1.5 1.5 0 0 1 18.75 5.25v15H5.25v-15a1.5 1.5 0 0 1 1.5-1.5ZM8.25 9h7.5m-7.5 4.5h4.5"/></svg>
                        @endswitch
                    </span>
                    @php($cardHref = match ($key) {
                        'total' => route('program.index'),
                        'active' => route('lop.index'),
                        'review' => route('lop.index', ['status' => \App\Enums\LopStatus::WAITING_APPROVAL->value]),
                        'completed' => route('lop.history'),
                        'ihld' => route('lop.index', ['missing_ihld' => 1]),
                        default => null,
                    })
                    <a href="{{ $cardHref }}" title="Lihat {{ $label }}" class="text-2xl font-extrabold tracking-tight text-ink-900 transition hover:text-brand-600 hover:underline dark:text-white dark:hover:text-brand-400 sm:text-3xl">{{ number_format($value) }}</a>
                </div>
                <p class="mt-4 text-xs font-extrabold text-ink-800 dark:text-ink-100 sm:text-sm"><a href="{{ $cardHref }}" class="transition hover:text-brand-600 hover:underline dark:hover:text-brand-400">{{ $label }}</a></p>
                <p class="mt-1 text-[10px] leading-4 text-ink-400 dark:text-ink-500">{{ $helper }}</p>
            </article>
        @endforeach
    </section>

    <nav role="tablist" aria-label="Tampilan dashboard" class="flex w-fit gap-1 rounded-md border border-ink-200 bg-ink-100 p-1 dark:border-ink-700 dark:bg-ink-800">
        @foreach (['status' => 'Status LOP', 'aiss' => 'Status AISS', 'summary' => 'Summary'] as $key => $label)
            <button type="button" id="dashboard-tab-{{ $key }}" role="tab" aria-controls="dashboard-panel-{{ $key }}"
                :aria-selected="dashboardTab === '{{ $key }}'" :tabindex="dashboardTab === '{{ $key }}' ? 0 : -1"
                @click="selectTab('{{ $key }}')" @keydown.arrow-right.prevent="nextTab(1)" @keydown.arrow-left.prevent="nextTab(-1)"
                :class="dashboardTab === '{{ $key }}' ? 'bg-white text-ink-900 shadow-sm dark:bg-ink-900 dark:text-white' : 'text-ink-500 hover:text-ink-900 dark:text-ink-400 dark:hover:text-white'"
                class="min-h-10 rounded-md px-4 text-xs font-bold transition">{{ $label }}</button>
        @endforeach
    </nav>

    <section class="space-y-6">
        <article id="dashboard-panel-program" role="tabpanel" aria-labelledby="dashboard-tab-program" x-show="dashboardTab === 'program'" x-cloak @if (! $isSuperAdmin) x-data="dashboardRegionCapture(@js($scopeLabel), '#dashboard-program-matrix')" @endif class="rounded-md border border-ink-100 bg-white p-5 shadow-sm dark:border-ink-800 dark:bg-ink-900">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                <div>
                    <h2 class="text-sm font-extrabold text-ink-900 dark:text-white">Monitoring Wilayah</h2>
                    @if ($isSuperAdmin)
                        <p class="mt-1 text-xs text-ink-500 dark:text-ink-400">Total dan posisi LOP berdasarkan Region, Branch, dan Program.</p>
                    @else
                        <x-dashboard-capture-controls id="dashboard-program-image-format" :label="$scopeLabel" class="mt-3" />
                    @endif
                </div>
                <form method="GET" action="{{ route('dashboard') }}" x-data="{ changing: false }" @submit="changing = true" :aria-busy="changing" class="flex w-full flex-col gap-2 sm:w-auto sm:min-w-64">
                    <input type="hidden" name="tab" value="program">
                    <input type="hidden" name="date" value="{{ $dashboardDate }}">
                    @foreach (['period', 'month', 'date_from', 'date_to'] as $periodKey)
                        <input type="hidden" name="{{ $periodKey }}" value="{{ $filters[$periodKey] }}">
                    @endforeach
                    @foreach (['region', 'branch', 'status'] as $field)<input type="hidden" name="{{ $field }}" value="{{ $filters[$field] }}">@endforeach
                    <label for="dashboard-program-filter" class="text-[10px] font-bold uppercase tracking-wider text-ink-500 dark:text-ink-400">Pilih Program</label>
                    <div class="flex gap-2">
                        <select id="dashboard-program-filter" name="program" onchange="this.form.requestSubmit()" class="min-h-10 w-full rounded-md border border-ink-300 bg-white px-3 text-xs font-semibold outline-none focus:border-brand-500 focus:ring-2 focus:ring-brand-500/20 dark:border-ink-600 dark:bg-ink-800">
                            <option value="">Semua Program</option>
                            @foreach (\App\Enums\ProgramType::cases() as $program)<option value="{{ $program->value }}" @selected($filters['program'] === $program->value)>{{ $program->label() }}</option>@endforeach
                        </select>
                        <button type="submit" :disabled="changing" class="min-h-10 rounded-md border border-ink-200 bg-ink-50 px-3 text-xs font-bold disabled:opacity-60 dark:border-ink-700 dark:bg-ink-800" x-text="changing ? 'Memuat…' : 'Tampilkan'">Tampilkan</button>
                    </div>
                    {{-- <p class="text-[10px] text-ink-400">Widget dan monitoring mengikuti program yang dipilih.</p> --}}
                </form>
            </div>
            {{-- <div class="mt-3 flex flex-wrap gap-2 text-[10px] font-semibold text-ink-500 dark:text-ink-400">
                <span class="rounded-md bg-ink-50 px-2.5 py-1 dark:bg-ink-800">
                    Assign = penugasan teknisi dan masuk tahap realisasi
                </span>
                <span class="rounded-md bg-ink-50 px-2.5 py-1 dark:bg-ink-800">
                    Unassign = masih berupa usulan atau belum terassign ke teknisi
                </span>
                <span class="rounded-md bg-ink-50 px-2.5 py-1 dark:bg-ink-800">
                    Persentase = Complete ÷ Total
                </span>
            </div> --}}

            @if (! $isSuperAdmin)
                @include('dashboard.partials.program-matrix')
            @else
            <div class="mt-5 space-y-3">
                @forelse ($matrixRegions as $region)
                    @php($groupLabel = ($isSuperAdmin || count($region['branches']) > 1) ? $region['name'] : ($region['branches'][0]['name'] ?? $scopeLabel))
                    <div x-data="dashboardRegionCapture(@js($region['name']))" x-ref="captureArea" class="overflow-hidden rounded-md border border-emerald-200 bg-white shadow-sm dark:border-emerald-900 dark:bg-ink-900">
                        <div class="flex flex-col gap-4 p-4 sm:flex-row sm:items-center sm:justify-between">
                            <div class="flex min-w-0 flex-1 flex-wrap items-center gap-3">
                                <span class="grid h-10 w-10 shrink-0 place-items-center rounded-md bg-emerald-50 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300">
                                    <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path stroke-linecap="round" stroke-linejoin="round" d="M3.75 6h16.5M3.75 12h16.5m-16.5 6h16.5"/></svg>
                                </span>
                                <div class="min-w-0">
                                    <p data-capture-full-label class="truncate text-sm font-extrabold text-ink-900 dark:text-white">{{ $groupLabel }}</p>
                                    <p class="mt-1 text-[10px] text-ink-400">Ringkasan performa {{ count($region['branches']) }} branch</p>
                                </div>
                                <x-dashboard-capture-controls :id="'region-image-format-'.$loop->index" :label="$groupLabel" class="w-full shrink-0 sm:w-auto" />
                            </div>
                            <div class="grid grid-cols-5 gap-2 sm:min-w-105">
                                @foreach ([
                                    ['Total', $region['summary']['total'], '', 'text-ink-900 dark:text-white'],
                                    ['Assign', $region['summary']['assigned'], 'assigned', 'text-blue-700 dark:text-blue-300'],
                                    ['Unassign', $region['summary']['unassigned'], 'unassigned', 'text-ink-600 dark:text-ink-300'],
                                    ['In Review', $region['summary']['in_review'], 'in_review', 'text-amber-700 dark:text-amber-300'],
                                    ['Completion', $region['summary']['percentage'], 'complete', 'text-emerald-700 dark:text-emerald-300'],
                                ] as [$label, $value, $metric, $tone])
                                    <div class="rounded-md bg-ink-50 px-2 py-2 text-center dark:bg-ink-800"><x-matrix-number :$value :suffix="$label === 'Completion' ? '%' : ''" :title="$label.' — '.$groupLabel" :filters="array_merge($matrixScopeFilters, $region['name'] !== 'REGION BELUM TERDATA' ? ['region' => $region['name']] : [], $metric ? ['metric' => $metric] : [])" class="text-sm {{ $tone }}"/><p class="mt-0.5 text-[8px] font-bold uppercase tracking-wide text-ink-400">{{ $label }}</p></div>
                                @endforeach
                            </div>
                        </div>

                        <div class="border-t border-ink-100 dark:border-ink-800">
                            <div class="overflow-x-auto">
                                <table class="w-full min-w-180 border-separate border-spacing-0 text-xs">
                                    <thead class="bg-ink-50 dark:bg-ink-800/80">
                                        <tr>
                                            <th class="sticky left-0 z-10 min-w-52 border-b border-r border-ink-200 bg-ink-50 px-4 py-3 text-left text-[10px] font-extrabold uppercase tracking-wider text-ink-500 dark:border-ink-700 dark:bg-ink-800">Branch / Program</th>
                                            @foreach (['Total LOP', 'Assign', 'Unassign', 'In Review', 'Complete', 'Persentase'] as $heading)<th class="min-w-24 border-b border-r border-ink-200 px-3 py-3 text-center text-[10px] font-extrabold uppercase tracking-wider text-ink-500 last:border-r-0 dark:border-ink-700">{{ $heading }}</th>@endforeach
                                        </tr>
                                    </thead>
                                    @foreach ($region['branches'] as $branch)
                                        <tbody x-data="{ branchOpen: {{ ! $isSuperAdmin ? 'true' : 'false' }} }" class="divide-y divide-ink-100 dark:divide-ink-800">
                                            <tr class="bg-emerald-50/70 font-bold dark:bg-emerald-950/20">
                                                <td class="sticky left-0 z-10 border-r border-ink-200 bg-emerald-50 px-3 py-2.5 text-emerald-800 dark:border-ink-700 dark:bg-ink-900 dark:text-emerald-300">
                                                    <button type="button" @click="branchOpen = !branchOpen" :aria-expanded="branchOpen" class="flex w-full items-center gap-2 rounded-md px-1 py-1 text-left focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-500/40">
                                                        <span class="grid h-6 w-6 shrink-0 place-items-center rounded-md bg-emerald-100 dark:bg-emerald-900/50"><svg class="h-3 w-3 transition-transform" :class="branchOpen ? 'rotate-90' : ''" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="m9 5.25 6.75 6.75L9 18.75"/></svg></span>
                                                        <span class="flex min-w-0 flex-col items-start">
                                                            <span class="whitespace-nowrap">{{ $branch['name'] }}</span>
                                                            <span class="mt-0.5 text-[9px] font-semibold text-emerald-600 dark:text-emerald-400">{{ count($branch['program']) }} Program</span>
                                                        </span>
                                                    </button>
                                                </td>
                                                <td class="border-r border-ink-200 px-3 py-3 text-center dark:border-ink-700"><x-matrix-number :value="$branch['summary']['total']" :title="'Total LOP — '.$branch['name']" :filters="array_merge($matrixScopeFilters, ['branch' => $branch['name']])"/></td>
                                                <td class="border-r border-ink-200 px-3 py-3 text-center dark:border-ink-700"><x-matrix-number :value="$branch['summary']['assigned']" :title="'Assigned — '.$branch['name']" :filters="array_merge($matrixScopeFilters, ['branch' => $branch['name'], 'metric' => 'assigned'])"/></td>
                                                <td class="border-r border-ink-200 px-3 py-3 text-center dark:border-ink-700"><x-matrix-number :value="$branch['summary']['unassigned']" :title="'Unassign — '.$branch['name']" :filters="array_merge($matrixScopeFilters, ['branch' => $branch['name'], 'metric' => 'unassigned'])"/></td>
                                                <td class="border-r border-ink-200 px-3 py-3 text-center dark:border-ink-700"><x-matrix-number :value="$branch['summary']['in_review']" :title="'In Review — '.$branch['name']" :filters="array_merge($matrixScopeFilters, ['branch' => $branch['name'], 'metric' => 'in_review'])"/></td>
                                                <td class="border-r border-ink-200 px-3 py-3 text-center dark:border-ink-700"><x-matrix-number :value="$branch['summary']['complete']" :title="'Complete — '.$branch['name']" :filters="array_merge($matrixScopeFilters, ['branch' => $branch['name'], 'metric' => 'complete'])"/></td>
                                                <td class="px-3 py-3 text-center"><x-matrix-number :value="$branch['summary']['percentage']" suffix="%" :title="'Complete — '.$branch['name']" :filters="array_merge($matrixScopeFilters, ['branch' => $branch['name'], 'metric' => 'complete'])" class="rounded-full bg-emerald-100 px-2.5 py-1 text-[10px] text-emerald-800 dark:bg-emerald-900/50 dark:text-emerald-200"/></td>
                                            </tr>
                                            @foreach ($branch['program'] as $program)
                                                <tr x-show="branchOpen" x-cloak class="transition hover:bg-ink-50 dark:hover:bg-ink-800/40">
                                                    <td class="sticky left-0 z-10 border-r border-ink-100 bg-white px-5 py-3 font-semibold text-ink-600 dark:border-ink-800 dark:bg-ink-900 dark:text-ink-300"><span class="mr-2 text-ink-300 dark:text-ink-700">•</span>{{ $program['label'] }}</td>
                                                    <td class="border-r border-ink-100 px-3 py-3 text-center dark:border-ink-800"><x-matrix-number :value="$program['total']" :title="$program['label'].' — '.$branch['name']" :filters="array_merge($matrixScopeFilters, ['branch' => $branch['name'], 'program' => $program['value']])"/></td>
                                                    <td class="border-r border-ink-100 px-3 py-3 text-center text-ink-600 dark:border-ink-800 dark:text-ink-300"><x-matrix-number :value="$program['assigned']" :title="'Assigned '.$program['label'].' — '.$branch['name']" :filters="array_merge($matrixScopeFilters, ['branch' => $branch['name'], 'program' => $program['value'], 'metric' => 'assigned'])"/></td>
                                                    <td class="border-r border-ink-100 px-3 py-3 text-center text-ink-600 dark:border-ink-800 dark:text-ink-300"><x-matrix-number :value="$program['unassigned']" :title="'Unassign '.$program['label'].' — '.$branch['name']" :filters="array_merge($matrixScopeFilters, ['branch' => $branch['name'], 'program' => $program['value'], 'metric' => 'unassigned'])"/></td>
                                                    <td class="border-r border-ink-100 px-3 py-3 text-center text-ink-600 dark:border-ink-800 dark:text-ink-300"><x-matrix-number :value="$program['in_review']" :title="'In Review '.$program['label'].' — '.$branch['name']" :filters="array_merge($matrixScopeFilters, ['branch' => $branch['name'], 'program' => $program['value'], 'metric' => 'in_review'])"/></td>
                                                    <td class="border-r border-ink-100 px-3 py-3 text-center text-ink-600 dark:border-ink-800 dark:text-ink-300"><x-matrix-number :value="$program['complete']" :title="'Complete '.$program['label'].' — '.$branch['name']" :filters="array_merge($matrixScopeFilters, ['branch' => $branch['name'], 'program' => $program['value'], 'metric' => 'complete'])"/></td>
                                                    <td class="px-3 py-3 text-center"><x-matrix-number :value="$program['percentage']" suffix="%" :title="'Complete '.$program['label'].' — '.$branch['name']" :filters="array_merge($matrixScopeFilters, ['branch' => $branch['name'], 'program' => $program['value'], 'metric' => 'complete'])" class="rounded-full px-2.5 py-1 text-[10px] {{ $program['percentage'] === 100 ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300' : 'bg-ink-50 text-ink-600 dark:bg-ink-800 dark:text-ink-300' }}"/></td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    @endforeach
                                </table>
                            </div>
                        </div>
                    </div>
                @empty
                    <div class="rounded-md border border-dashed border-ink-200 px-6 py-12 text-center text-sm text-ink-400 dark:border-ink-700">Tidak ada data matrix pada cakupan ini.</div>
                @endforelse
            </div>
            @endif
        </article>

        <article id="dashboard-panel-status" role="tabpanel" aria-labelledby="dashboard-tab-status" x-show="dashboardTab === 'status'" x-cloak class="rounded-md border border-ink-100 bg-white p-5 shadow-sm dark:border-ink-800 dark:bg-ink-900">
            <div class="flex items-start justify-between gap-4">
                <div>
                    <h2 class="text-sm font-extrabold text-ink-900 dark:text-white">Monitoring Status LOP</h2>
                    <p class="mt-1 text-xs text-ink-500 dark:text-ink-400">Monitoring status per Region, Branch, dan Program berdasarkan workflow.</p>
                    <p class="mt-1 text-xs text-amber-700 dark:text-amber-300">Kolom BLM MAPPING menunjukkan tiket incident yang belum termapping exclude atau belum memiliki LOP.</p>
                </div>
                <div class="flex items-center gap-2">
                    <span class="rounded-md bg-ink-50 px-2.5 py-1 text-xs font-bold text-ink-600 dark:bg-ink-800 dark:text-ink-300">{{ number_format($stats['total']) }} LOP</span>
                    <span class="rounded-md bg-emerald-50 px-2.5 py-1 text-xs font-extrabold text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300" title="Completed dibanding total LOP">Completion {{ $stats['completion_percentage'] }}%</span>
                </div>
            </div>

            <p class="mt-3 text-[10px] text-ink-400 sm:hidden">Geser tabel ke samping untuk melihat seluruh tahapan.</p>
            <div class="mt-5 space-y-3">
                @if ($isBranchAdmin)
                    @include('dashboard.partials.branch-service-area-status-matrix')
                @else
                @forelse ($matrixRegions as $region)
                    @php($groupLabel = ($isSuperAdmin || count($region['branches']) > 1) ? $region['name'] : ($region['branches'][0]['name'] ?? $scopeLabel))
                    <div x-data="dashboardRegionCapture(@js($groupLabel))" x-ref="captureArea" class="overflow-hidden rounded-md border border-blue-200 bg-white shadow-sm dark:border-blue-900 dark:bg-ink-900">
                        <div class="flex flex-col gap-4 p-4 sm:flex-row sm:items-center sm:justify-between">
                            <div class="flex min-w-0 items-center gap-3">
                                <span class="grid h-10 w-10 shrink-0 place-items-center rounded-md bg-blue-50 text-blue-700 dark:bg-blue-900/30 dark:text-blue-300">
                                    <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path stroke-linecap="round" stroke-linejoin="round" d="M3.75 6h16.5M3.75 12h16.5m-16.5 6h16.5"/></svg>
                                </span>
                                <div class="min-w-0">
                                    <p data-capture-full-label class="truncate text-sm font-extrabold text-ink-900 dark:text-white">{{ $groupLabel }}</p>
                                    <p class="mt-1 text-[10px] text-ink-400">{{ count($region['branches']) }} branch</p>
                                </div>
                                <x-dashboard-capture-controls :id="'status-region-image-format-'.$loop->index" :label="$groupLabel" class="w-full shrink-0 sm:w-auto" />
                            </div>
                            <div class="grid grid-cols-5 gap-2 sm:min-w-120">
                                @foreach ([
                                    ['Total', $region['summary']['total'], '', 'text-ink-900 dark:text-white'],
                                    ['Assigned', $region['summary']['pipeline']['assigned'], \App\Enums\LopStatus::ASSIGNED->value, 'text-blue-700 dark:text-blue-300'],
                                    ['Unassign', $region['summary']['pipeline']['draft'], \App\Enums\LopStatus::DRAFT->value, 'text-ink-600 dark:text-ink-300'],
                                    ['Waiting Approval', $region['summary']['pipeline']['waiting_approval'], \App\Enums\LopStatus::WAITING_APPROVAL->value, 'text-amber-700 dark:text-amber-300'],
                                    ['Completion', $region['summary']['percentage'].'%', '', 'text-emerald-700 dark:text-emerald-300'],
                                ] as [$label, $value, $statusValue, $tone])
                                    <div class="rounded-md bg-ink-50 px-2 py-2 text-center dark:bg-ink-800">
                                        <x-matrix-number :$value :title="$label.' — '.$groupLabel" :filters="array_merge($matrixScopeFilters, $region['name'] !== 'REGION BELUM TERDATA' ? ['region' => $region['name']] : [], $statusValue ? ['status' => $statusValue] : [])" class="text-sm {{ $tone }}"/>
                                        <p class="mt-0.5 text-[8px] font-bold uppercase tracking-wide text-ink-400">{{ $label }}</p>
                                    </div>
                                @endforeach
                            </div>
                        </div>

                        <div class="border-t border-ink-100 dark:border-ink-800">
                            <div class="overflow-x-auto">
                                <table class="w-full min-w-294 border-separate border-spacing-0 text-xs">
                                    <thead class="bg-ink-50 dark:bg-ink-800/80">
                                        <tr>
                                            <th rowspan="2" class="sticky left-0 z-10 whitespace-nowrap border-b border-r border-ink-200 bg-ink-50 px-4 py-3 text-left text-[10px] font-extrabold uppercase tracking-wider text-ink-500 dark:border-ink-700 dark:bg-ink-800">Branch / Program</th>
                                            <th rowspan="2" class="w-24 min-w-24 border-b border-r-2 border-ink-200 bg-amber-50 px-2 py-3 text-center text-[10px] font-extrabold uppercase tracking-wider text-amber-800 dark:border-ink-700 dark:bg-amber-950/30 dark:text-amber-200" title="Tiket incident yang belum termapping atau belum memiliki LOP">BLM MAPPING</th>
                                            <th colspan="2" class="border-b border-r-2 border-ink-200 bg-sky-50 px-2 py-2 text-center text-[10px] font-extrabold uppercase tracking-wider text-sky-800 dark:border-ink-700 dark:bg-sky-950/30 dark:text-sky-200">SDH MAPPING</th>
                                            <th colspan="{{ count($blmCloseStatuses) }}" class="border-b border-r-2 border-ink-200 bg-ink-100 px-2 py-2 text-center text-[10px] font-extrabold uppercase tracking-wider text-ink-800 dark:border-ink-700 dark:bg-ink-700 dark:text-ink-100">BLM CLOSE</th>
                                            <th class="border-b border-r-2 border-ink-200 bg-emerald-100 px-2 py-2 text-center text-[10px] font-extrabold uppercase tracking-wider text-emerald-900 dark:border-ink-700 dark:bg-emerald-950/40 dark:text-emerald-200">CLOSE</th>
                                            <th colspan="2" class="border-b border-ink-200 bg-ink-100 px-2 py-2 text-center text-[10px] font-extrabold uppercase tracking-wider text-ink-700 dark:border-ink-700 dark:bg-ink-700 dark:text-ink-200">TOTAL</th>
                                        </tr>
                                        <tr>
                                            <th class="w-24 min-w-24 border-b border-r border-ink-200 bg-sky-50 px-2 py-2 text-center text-[10px] font-extrabold uppercase tracking-wider text-sky-800 dark:border-ink-700 dark:bg-sky-950/20 dark:text-sky-200">SDH CLOSE</th>
                                            <th class="w-24 min-w-24 border-b border-r-2 border-ink-200 bg-sky-50 px-2 py-2 text-center text-[10px] font-extrabold uppercase tracking-wider text-sky-800 dark:border-ink-700 dark:bg-sky-950/20 dark:text-sky-200">BLM CLOSE</th>
                                            @foreach ($blmCloseStatuses as $status)<th class="w-24 min-w-24 border-b {{ $loop->last ? 'border-r-2' : 'border-r' }} border-ink-200 bg-ink-50 px-2 py-3 text-center text-[10px] font-extrabold uppercase tracking-wider text-ink-700 dark:border-ink-700 dark:bg-ink-800/70 dark:text-ink-200">{{ $status['label'] }}</th>@endforeach
                                            <th class="w-24 min-w-24 border-b border-r-2 border-ink-200 bg-emerald-50 px-2 py-3 text-center text-[10px] font-extrabold uppercase tracking-wider text-emerald-800 dark:border-ink-700 dark:bg-emerald-950/30 dark:text-emerald-200">{{ $closeStatus['label'] }}</th>
                                            <th class="w-24 min-w-24 border-b border-r border-ink-200 bg-ink-100 px-2 py-3 text-center text-[10px] font-extrabold uppercase tracking-wider text-ink-700 dark:border-ink-700 dark:bg-ink-700 dark:text-ink-200">Total</th>
                                            <th class="w-24 min-w-24 border-b border-ink-200 bg-ink-100 px-2 py-3 text-center text-[10px] font-extrabold uppercase tracking-wider text-ink-700 dark:border-ink-700 dark:bg-ink-700 dark:text-ink-200">Persentase</th>
                                        </tr>
                                    </thead>
                                    @foreach ($region['branches'] as $branch)
                                        <tbody x-data="{ branchOpen: {{ ! $isSuperAdmin ? 'true' : 'false' }} }" class="divide-y divide-ink-100 dark:divide-ink-800">
                                            <tr class="bg-ink-50/80 font-bold dark:bg-ink-800/50">
                                                <td class="sticky left-0 z-10 border-r border-ink-200 bg-ink-50 px-3 py-2.5 text-ink-900 dark:border-ink-700 dark:bg-ink-900 dark:text-white">
                                                    <button type="button" @click="branchOpen = !branchOpen" :aria-expanded="branchOpen" class="flex w-full items-center gap-2 rounded-md px-1 py-1 text-left focus:outline-none focus-visible:ring-2 focus-visible:ring-ink-400/50">
                                                        <span class="grid h-6 w-6 shrink-0 place-items-center rounded-md bg-ink-200 text-ink-600 dark:bg-ink-700 dark:text-ink-200"><svg class="h-3 w-3 transition-transform" :class="branchOpen ? 'rotate-90' : ''" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="m9 5.25 6.75 6.75L9 18.75"/></svg></span>
                                                        <span class="flex min-w-0 flex-col items-start">
                                                            <span class="whitespace-nowrap">{{ $branch['name'] }}</span>
                                                            <span class="mt-0.5 text-[9px] font-semibold text-emerald-600 dark:text-emerald-400">{{ count($branch['program']) }} Program</span>
                                                        </span>
                                                    </button>
                                                </td>
                                                <td class="border-r-2 border-ink-200 px-3 py-3 text-center font-extrabold text-amber-800 dark:border-ink-700 dark:text-amber-200">
                                                    @if ($incidentCountsAvailable && $branch['id'] !== null)
                                                        <a href="{{ route('incident-monitoring.tickets', ['branch' => $branch['id'], 'usage' => 'without_lop']) }}" data-incident-count-branch="{{ $branch['id'] }}" data-incident-count-title="Buka incident yang belum memiliki LOP dan belum di-exclude — {{ $branch['name'] }}" title="Memuat data incident — {{ $branch['name'] }}" class="tabular-nums hover:underline focus:outline-none focus-visible:rounded focus-visible:ring-2 focus-visible:ring-amber-500/40">…</a>
                                                    @else
                                                        <span title="Data incident tidak tersedia">—</span>
                                                    @endif
                                                </td>
                                                <td class="border-r border-ink-200 px-3 py-3 text-center font-extrabold text-emerald-800 dark:border-ink-700 dark:text-emerald-200">
                                                    <x-matrix-number :value="$branch['summary']['sdh_close']" :title="'SDH Close — '.$branch['name']" :filters="array_merge($matrixScopeFilters, ['branch' => $branch['name'], 'metric' => 'complete'])"/>
                                                </td>
                                                <td class="border-r-2 border-ink-200 px-3 py-3 text-center font-extrabold text-amber-800 dark:border-ink-700 dark:text-amber-200">
                                                    <x-matrix-number :value="$branch['summary']['blm_close']" :title="'BLM Close — '.$branch['name']" :filters="array_merge($matrixScopeFilters, ['branch' => $branch['name'], 'metric' => 'not_complete'])"/>
                                                </td>
                                                @foreach ($blmCloseStatuses as $status)<td class="border-r border-ink-200 px-3 py-3 text-center font-extrabold text-ink-700 {{ $loop->last ? 'border-r-2' : '' }} dark:border-ink-700 dark:text-ink-200"><x-matrix-number :value="$branch['summary']['pipeline'][$status['value']]" :title="$status['label'].' — '.$branch['name']" :filters="array_merge($matrixScopeFilters, ['branch' => $branch['name'], 'status' => $status['value']])"/></td>@endforeach
                                                <td class="border-r-2 border-ink-200 px-3 py-3 text-center font-extrabold text-emerald-800 dark:border-ink-700 dark:text-emerald-200"><x-matrix-number :value="$branch['summary']['pipeline'][$closeStatus['value']]" :title="$closeStatus['label'].' — '.$branch['name']" :filters="array_merge($matrixScopeFilters, ['branch' => $branch['name'], 'status' => $closeStatus['value']])"/></td>
                                                <td class="border-r border-ink-200 px-3 py-3 text-center font-extrabold text-ink-900 dark:border-ink-700 dark:text-white"><x-matrix-number :value="$branch['summary']['total']" :title="'Total LOP — '.$branch['name']" :filters="array_merge($matrixScopeFilters, ['branch' => $branch['name']])"/></td>
                                                <td class="px-3 py-3 text-center font-extrabold text-ink-700 dark:text-ink-200"><x-matrix-number :value="$branch['summary']['percentage']" suffix="%" :title="'Completion — '.$branch['name']" :filters="array_merge($matrixScopeFilters, ['branch' => $branch['name'], 'metric' => 'complete'])"/></td>
                                            </tr>
                                            @foreach ($branch['program'] as $program)
                                                <tr x-show="branchOpen" x-cloak class="group transition hover:bg-ink-50 dark:hover:bg-ink-800/40">
                                                    <td class="sticky left-0 z-10 whitespace-nowrap border-r-2 border-ink-200 bg-white px-5 py-3 font-semibold text-ink-600 group-hover:bg-ink-50 dark:border-ink-700 dark:bg-ink-900 dark:text-ink-300 dark:group-hover:bg-ink-800"><span class="mr-2 text-ink-300 dark:text-ink-600">•</span>{{ $program['label'] }}</td>
                                                    <td class="border-r-2 border-ink-200 px-3 py-3 text-center text-ink-300 dark:border-ink-700 dark:text-ink-600" title="Incident tanpa LOP belum dapat dipetakan ke program">—</td>
                                                    <td class="border-r border-ink-200 px-3 py-3 text-center font-medium dark:border-ink-700"><x-matrix-number :value="$program['sdh_close']" :title="'SDH Close '.$program['label'].' — '.$branch['name']" :filters="array_merge($matrixScopeFilters, ['branch' => $branch['name'], 'program' => $program['value'], 'metric' => 'complete'])" mute-zero/></td>
                                                    <td class="border-r-2 border-ink-200 px-3 py-3 text-center font-medium dark:border-ink-700"><x-matrix-number :value="$program['blm_close']" :title="'BLM Close '.$program['label'].' — '.$branch['name']" :filters="array_merge($matrixScopeFilters, ['branch' => $branch['name'], 'program' => $program['value'], 'metric' => 'not_complete'])" mute-zero/></td>
                                                    @foreach ($blmCloseStatuses as $status)<td class="px-3 py-3 text-center font-medium {{ $loop->last ? 'border-r-2 border-ink-200 dark:border-ink-700' : 'border-r border-ink-200 dark:border-ink-700' }}"><x-matrix-number :value="$program['pipeline'][$status['value']]" :title="$status['label'].' '.$program['label'].' — '.$branch['name']" :filters="array_merge($matrixScopeFilters, ['branch' => $branch['name'], 'program' => $program['value'], 'status' => $status['value']])" mute-zero/></td>@endforeach
                                                    <td class="border-r-2 border-ink-200 px-3 py-3 text-center font-medium dark:border-ink-700"><x-matrix-number :value="$program['pipeline'][$closeStatus['value']]" :title="$closeStatus['label'].' '.$program['label'].' — '.$branch['name']" :filters="array_merge($matrixScopeFilters, ['branch' => $branch['name'], 'program' => $program['value'], 'status' => $closeStatus['value']])" mute-zero/></td>
                                                    <td class="border-r border-ink-200 px-3 py-3 text-center font-extrabold dark:border-ink-700"><x-matrix-number :value="$program['total']" :title="$program['label'].' — '.$branch['name']" :filters="array_merge($matrixScopeFilters, ['branch' => $branch['name'], 'program' => $program['value']])" mute-zero/></td>
                                                    <td class="px-3 py-3 text-center font-extrabold"><x-matrix-number :value="$program['percentage']" suffix="%" :title="'Completion '.$program['label'].' — '.$branch['name']" :filters="array_merge($matrixScopeFilters, ['branch' => $branch['name'], 'program' => $program['value'], 'metric' => 'complete'])" mute-zero/></td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    @endforeach
                                </table>
                            </div>
                        </div>
                    </div>
                @empty
                    <div class="rounded-md border border-dashed border-ink-200 px-6 py-12 text-center text-sm text-ink-400 dark:border-ink-700">Tidak ada data matrix pada cakupan ini.</div>
                @endforelse
                @endif
            </div>
        </article>

        <div id="dashboard-panel-aiss" role="tabpanel" aria-labelledby="dashboard-tab-aiss" x-show="dashboardTab === 'aiss'" x-cloak x-data="dashboardRegionCapture('Status AISS', '#dashboard-panel-aiss-content')">
            <div class="mb-4 flex flex-col gap-3 rounded-md border border-ink-100 bg-white p-4 shadow-sm dark:border-ink-800 dark:bg-ink-900 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h2 class="text-sm font-extrabold text-ink-900 dark:text-white">Status AISS</h2>
                    <p class="mt-1 text-xs text-ink-500 dark:text-ink-400">Unduh kedua tabel rangkuman sebagai gambar.</p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <label class="sr-only" for="dashboard-aiss-budget-type">Jenis anggaran</label>
                    <select id="dashboard-aiss-budget-type" x-model="aissBudgetType" @change="changeAissBudgetType()" :disabled="aissSummaryLoading"
                            class="h-8 rounded-md border border-ink-200 bg-white px-2.5 text-xs font-bold text-ink-700 outline-none transition focus:border-brand-500 focus:ring-2 focus:ring-brand-500/20 disabled:opacity-60 dark:border-ink-700 dark:bg-ink-800 dark:text-ink-200">
                        <option value="OPEX">OPEX</option>
                        <option value="CAPEX">CAPEX</option>
                    </select>
                    <x-dashboard-capture-controls id="dashboard-aiss-image-format" label="Status AISS" x-show="aissSummaryLoaded" x-cloak />
                </div>
            </div>
            <div id="dashboard-panel-aiss-content" x-html="aissSummaryHtml" x-show="!aissSummaryError"></div>
            <div x-show="aissSummaryLoading" class="rounded-md border border-ink-200 bg-white p-8 text-center text-sm text-ink-500 dark:border-ink-700 dark:bg-ink-900" role="status">Memuat rangkuman Status AISS dan RAB…</div>
            <div x-show="aissSummaryError" class="rounded-md border border-rose-200 bg-rose-50 p-5 text-center text-sm text-rose-700 dark:border-rose-900/50 dark:bg-rose-950/20 dark:text-rose-300" role="alert">
                <p x-text="aissSummaryError"></p>
                <button type="button" @click="aissSummaryLoaded = false; loadAissSummary()" class="mt-3 rounded-md border border-rose-300 px-3 py-2 text-xs font-bold dark:border-rose-800">Coba lagi</button>
            </div>
        </div>

        <div x-show="aissLopModalOpen" x-cloak @keydown.escape.window="aissLopModalOpen = false" @click.self="aissLopModalOpen = false" class="fixed inset-0 z-100 flex items-end justify-center bg-ink-950/60 p-2 sm:items-center sm:p-4" role="presentation">
            <section role="dialog" aria-modal="true" aria-labelledby="aiss-lop-modal-title" class="flex max-h-[94vh] w-full max-w-6xl flex-col overflow-hidden rounded-md border border-ink-200 bg-white shadow-2xl dark:border-ink-700 dark:bg-ink-900" @click.stop>
                <header class="flex items-start justify-between gap-4 border-b border-ink-100 bg-ink-50 px-4 py-4 dark:border-ink-800 dark:bg-ink-950/50 sm:px-6">
                    <div class="min-w-0">
                        <h2 id="aiss-lop-modal-title" class="text-base font-extrabold text-ink-900 dark:text-white" x-text="aissLopModalTitle"></h2>
                        <p class="mt-1 text-xs text-ink-500 dark:text-ink-400"><span x-text="aissLopTotal.toLocaleString('id-ID')"></span> LOP · <span x-text="aissBudgetType"></span></p>
                    </div>
                    <div class="flex shrink-0 items-center gap-2">
                        <a :href="aissLopExportUrl()" :aria-disabled="aissLopTotal === 0 || aissLopLoading" :tabindex="aissLopTotal === 0 || aissLopLoading ? -1 : 0" @click="if (aissLopTotal === 0 || aissLopLoading) $event.preventDefault()" :class="aissLopTotal === 0 || aissLopLoading ? 'pointer-events-none opacity-50' : ''" class="inline-flex items-center gap-2 rounded-md bg-brand-700 px-3 py-2 text-xs font-bold text-white transition hover:bg-brand-800 focus-visible:outline-2 focus-visible:outline-brand-500" title="Unduh semua LOP sesuai sel yang dipilih">
                            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 3.75v11.25m0 0 4.5-4.5M12 15l-4.5-4.5M4.5 19.5h15"/></svg>
                            <span class="hidden sm:inline">Download Excel</span><span class="sm:hidden">Excel</span>
                        </a>
                        <button type="button" @click="aissLopModalOpen = false" aria-label="Tutup daftar LOP" title="Tutup" class="grid h-9 w-9 place-items-center rounded-md border border-ink-200 bg-white text-lg text-ink-600 transition hover:bg-ink-100 dark:border-ink-700 dark:bg-ink-900 dark:text-ink-300 dark:hover:bg-ink-800">×</button>
                    </div>
                </header>
                <div class="min-h-0 flex-1 overflow-auto">
                    <div x-show="aissLopLoading" class="p-10 text-center text-sm text-ink-500" role="status">Memuat daftar LOP…</div>
                    <div x-show="aissLopError" x-cloak class="p-8 text-center text-sm text-rose-700 dark:text-rose-300" role="alert" x-text="aissLopError"></div>
                    <div x-show="!aissLopLoading && !aissLopError && aissLopRows.length === 0" x-cloak class="p-10 text-center text-sm text-ink-500">Tidak ada LOP untuk kriteria ini.</div>
                    <div x-show="!aissLopLoading && !aissLopError && aissLopRows.length > 0" x-cloak class="overflow-x-auto">
                        <table class="w-full min-w-[900px] border-collapse text-xs">
                            <thead class="sticky top-0 z-10 bg-ink-50 text-left text-[10px] font-extrabold uppercase tracking-wide text-ink-500 dark:bg-ink-800 dark:text-ink-300">
                                <tr>
                                    <th class="border-b border-r border-ink-200 px-3 py-3 last:border-r-0 dark:border-ink-700">Incident / Nama LOP</th>
                                    <th class="border-b border-r border-ink-200 px-3 py-3 last:border-r-0 dark:border-ink-700">ID IHLD</th>
                                    <th class="border-b border-r border-ink-200 px-3 py-3 last:border-r-0 dark:border-ink-700">Reported Date</th>
                                    <th class="border-b border-r border-ink-200 px-3 py-3 last:border-r-0 dark:border-ink-700">Branch / STO</th>
                                    <th class="border-b border-r border-ink-200 px-3 py-3 last:border-r-0 dark:border-ink-700">Status AISS</th>
                                    <th class="border-b border-r border-ink-200 px-3 py-3 last:border-r-0 dark:border-ink-700">Status Dompis</th>
                                    <th class="border-b border-ink-200 px-3 py-3 text-right dark:border-ink-700">RAB</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-ink-100 dark:divide-ink-800">
                                <template x-for="lop in aissLopRows" :key="lop.incident">
                                    <tr class="border-b border-ink-100 text-ink-700 last:border-b-0 dark:border-ink-800 dark:text-ink-200">
                                        <td class="max-w-sm border-r border-ink-100 px-3 py-3 last:border-r-0 dark:border-ink-800"><a :href="lop.detail_url" class="font-bold text-brand-700 hover:underline dark:text-brand-300" x-text="lop.incident || '—'"></a><p class="mt-1 line-clamp-2 text-ink-500 dark:text-ink-400" x-text="lop.nama_lop || '—'"></p></td>
                                        <td class="border-r border-ink-100 px-3 py-3 font-mono last:border-r-0 dark:border-ink-800" x-text="lop.ihld_id || '—'"></td>
                                        <td class="whitespace-nowrap border-r border-ink-100 px-3 py-3 last:border-r-0 dark:border-ink-800" x-text="lop.reported_date || '—'"></td>
                                        <td class="border-r border-ink-100 px-3 py-3 last:border-r-0 dark:border-ink-800"><span x-text="lop.branch || '—'"></span><span class="mt-1 block text-ink-400" x-text="lop.workzone || ''"></span></td>
                                        <td class="border-r border-ink-100 px-3 py-3 last:border-r-0 dark:border-ink-800" x-text="lop.status_aiss"></td>
                                        <td class="border-r border-ink-100 px-3 py-3 last:border-r-0 dark:border-ink-800" x-text="lop.status_lop"></td>
                                        <td class="whitespace-nowrap px-3 py-3 text-right font-semibold tabular-nums" x-text="lop.rab === null ? '—' : 'Rp ' + Number(lop.rab).toLocaleString('id-ID')"></td>
                                    </tr>
                                </template>
                            </tbody>
                        </table>
                    </div>
                </div>
                <footer x-show="aissLopLastPage > 1" x-cloak class="flex items-center justify-between gap-3 border-t border-ink-100 px-4 py-3 dark:border-ink-800 sm:px-6">
                    <p class="text-xs text-ink-500 dark:text-ink-400">Halaman <span x-text="aissLopPage"></span> dari <span x-text="aissLopLastPage"></span></p>
                    <div class="flex gap-2">
                        <button type="button" @click="loadAissLopsPage(aissLopPage - 1)" :disabled="aissLopPage <= 1 || aissLopLoading" class="rounded-md border border-ink-200 px-3 py-2 text-xs font-bold disabled:opacity-40 dark:border-ink-700">Sebelumnya</button>
                        <button type="button" @click="loadAissLopsPage(aissLopPage + 1)" :disabled="aissLopPage >= aissLopLastPage || aissLopLoading" class="rounded-md border border-ink-200 px-3 py-2 text-xs font-bold disabled:opacity-40 dark:border-ink-700">Berikutnya</button>
                    </div>
                </footer>
            </section>
        </div>

        <div id="dashboard-panel-summary" role="tabpanel" aria-labelledby="dashboard-tab-summary" x-show="dashboardTab === 'summary'" x-cloak>
            @if ($dashboardTab === 'summary')
                <div x-show="!monitoringSummaryError">
                    @include('dashboard.partials.monitoring')
                </div>
            @else
                <div x-html="monitoringSummaryHtml" x-show="!monitoringSummaryError"></div>
            @endif
            <div x-show="monitoringSummaryLoading" class="rounded-md border border-ink-200 bg-white p-8 text-center text-sm text-ink-500 dark:border-ink-700 dark:bg-ink-900" role="status">Memuat ringkasan aktivitas…</div>
            <div x-show="monitoringSummaryError" class="rounded-md border border-rose-200 bg-rose-50 p-5 text-center text-sm text-rose-700 dark:border-rose-900/50 dark:bg-rose-950/20 dark:text-rose-300" role="alert">
                <p x-text="monitoringSummaryError"></p>
                <button type="button" @click="loadMonitoringSummary()" class="mt-3 rounded-md border border-rose-300 px-3 py-2 text-xs font-bold dark:border-rose-800">Coba lagi</button>
            </div>
        </div>
    </section>

    <dialog x-ref="matrixModal" @click.self="close()" @keydown.escape.window="close()" aria-label="Detail LOP dashboard" class="m-auto max-h-[90vh] w-[min(1120px,calc(100%-1.5rem))] overflow-hidden rounded-md border border-ink-200 bg-white p-0 text-ink-900 shadow-2xl backdrop:bg-ink-950/60 dark:border-ink-700 dark:bg-ink-900 dark:text-white">
        <div class="flex items-center justify-between gap-3 border-b border-ink-100 px-4 py-3 dark:border-ink-800 sm:px-5">
            <div class="min-w-0">
                <h2 class="truncate text-sm font-semibold" x-text="title">Detail LOP</h2>
                <p class="mt-1 text-xs text-ink-500 dark:text-ink-400" x-text="subtitle"></p>
            </div>
            <button type="button" @click="close()" aria-label="Tutup detail" title="Tutup detail" class="grid h-9 w-9 shrink-0 place-items-center rounded-md border border-ink-200 text-ink-600 hover:bg-ink-50 focus-visible:outline-2 focus-visible:outline-brand-500 dark:border-ink-700 dark:text-ink-300 dark:hover:bg-ink-800"><svg aria-hidden="true" class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="m6 6 12 12M18 6 6 18"/></svg></button>
        </div>
        <div class="max-h-[calc(90vh-3.5rem)] overflow-y-auto p-4 sm:p-5">
            <div x-show="loading" role="status" class="rounded-md border border-ink-200 bg-white p-8 text-center text-sm text-ink-500 dark:border-ink-700 dark:bg-ink-900 dark:text-ink-400">Memuat daftar LOP…</div>
            <div x-show="error" role="alert" x-cloak class="rounded-md border border-rose-200 bg-rose-50 p-4 text-sm text-rose-700 dark:border-rose-900/50 dark:bg-rose-950/20 dark:text-rose-300" x-text="error"></div>
            <p x-show="!loading && !error && rows.length === 0" role="status" x-cloak class="rounded-md border border-dashed border-ink-200 p-6 text-center text-sm text-ink-500 dark:border-ink-700 dark:text-ink-400">Tidak ada LOP pada kombinasi matrix ini.</p>
            <div x-show="!loading && !error && rows.length" x-cloak>
                <div role="region" aria-label="Daftar LOP hasil matrix" tabindex="0" class="overflow-x-auto rounded-md border border-ink-100 focus-visible:outline-2 focus-visible:outline-brand-500 dark:border-ink-800">
                    <table class="w-full min-w-225 table-fixed text-left text-xs">
                        <colgroup><col style="width: 17rem"><col style="width: 12rem"><col style="width: 11rem"><col style="width: 12rem"><col style="width: 9rem"><col style="width: 7rem"></colgroup>
                        <thead class="sticky top-0 bg-ink-50 text-[11px] font-bold uppercase tracking-wide text-ink-500 dark:bg-ink-800 dark:text-ink-300"><tr>
                            <th scope="col" class="px-3 py-3 text-center">LOP</th><th scope="col" class="px-3 py-3 text-center">Lokasi</th><th scope="col" class="px-3 py-3 text-center">Program</th><th scope="col" class="px-3 py-3 text-center">Teknisi</th><th scope="col" class="px-3 py-3 text-center">Status</th><th scope="col" class="px-3 py-3 text-center">Aksi</th>
                        </tr></thead>
                        <tbody class="divide-y divide-ink-100 dark:divide-ink-800">
                            <template x-for="row in rows" :key="row.detail_url"><tr class="align-middle hover:bg-brand-50/40 dark:hover:bg-ink-800/50">
                                <td class="px-3 py-3"><span class="block truncate font-medium" :title="row.name" x-text="row.name"></span><span class="mt-1 block truncate font-mono text-[11px] text-ink-500 dark:text-ink-400" x-text="row.incident"></span></td>
                                <td class="px-3 py-3"><span class="block truncate font-medium" x-text="row.branch"></span><span class="mt-0.5 block truncate text-[11px] text-ink-500 dark:text-ink-400" x-text="row.service_area"></span></td>
                                <td class="px-3 py-3" x-text="row.program"></td><td class="px-3 py-3" x-text="row.technician"></td>
                                <td class="px-3 py-3 text-center"><span class="inline-flex whitespace-nowrap rounded-md bg-ink-100 px-2 py-1 text-[11px] font-semibold text-ink-700 dark:bg-ink-800 dark:text-ink-200" x-text="row.status"></span></td>
                                <td class="px-3 py-3 text-center"><a :href="row.detail_url" class="inline-flex min-h-9 items-center font-semibold text-brand-600 hover:underline focus-visible:outline-2 focus-visible:outline-brand-500 dark:text-brand-300">Detail LOP</a></td>
                            </tr></template>
                        </tbody>
                    </table>
                </div>
                <p x-show="total > rows.length" class="mt-3 text-center text-xs text-ink-500 dark:text-ink-400">Menampilkan 100 data terbaru dari <span class="font-semibold tabular-nums" x-text="total"></span> LOP.</p>
            </div>
        </div>
    </dialog>
</div>
@endsection
