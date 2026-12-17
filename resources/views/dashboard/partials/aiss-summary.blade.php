@php($formatAissNumber = fn ($value) => number_format((float) $value, 0, ',', '.'))

<div class="space-y-6">
    <section class="overflow-hidden rounded-md border border-ink-100 bg-white shadow-sm dark:border-ink-800 dark:bg-ink-900">
        <div class="flex flex-col gap-3 border-b border-ink-100 p-5 dark:border-ink-800 sm:flex-row sm:items-start sm:justify-between">
            <div>
                <h2 class="text-sm font-extrabold text-ink-900 dark:text-white">Report QE Dompis vs Status AISS · {{ $aissSummary['year'] }}</h2>
                <p class="mt-1 text-xs leading-5 text-ink-500 dark:text-ink-400">Hanya LOP {{ $aissSummary['budgetType'] }}, dikelompokkan menurut bulan reported date. NOK berarti Status AISS kosong. RAB dijumlahkan dari nilai BOQ yang digunakan aplikasi.</p>
            </div>
            <div class="flex shrink-0 items-start gap-3" aria-label="Waktu sinkronisasi Status AISS terakhir">
                @if (auth()->user()?->hasRole(\App\Enums\UserRole::SUPER_ADMIN))
                    <div class="flex flex-col items-center gap-2" data-capture-ignore>
                        <button type="button" @click="startManualAissSync()" :disabled="aissSyncSubmitting || aissSyncPolling" :aria-busy="aissSyncSubmitting || aissSyncPolling" aria-label="Sinkronkan Status AISS sekarang" title="Sinkronkan sekarang" class="mt-1 inline-flex h-8 w-8 items-center justify-center rounded-md border border-ink-200 bg-white text-ink-600 transition hover:border-brand-300 hover:bg-brand-50 hover:text-brand-700 disabled:cursor-wait disabled:opacity-60 dark:border-ink-700 dark:bg-ink-900 dark:text-ink-300 dark:hover:border-brand-700 dark:hover:bg-brand-900/30 dark:hover:text-brand-200">
                            <svg x-show="!(aissSyncSubmitting || aissSyncPolling)" class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M20 7v5h-5M4.5 17a8 8 0 0 0 13.7 1.2L20 16M4 12V7h5m10.5 0A8 8 0 0 0 5.8 5.8L4 8"/></svg>
                            <svg x-show="aissSyncSubmitting || aissSyncPolling" x-cloak class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle class="opacity-25" cx="12" cy="12" r="9" stroke="currentColor" stroke-width="3"/><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 0 1 8-8v3a5 5 0 0 0-5 5H4Z"/></svg>
                        </button>
                    </div>
                @endif
                <div class="text-right">
                    <p class="text-[10px] font-bold uppercase tracking-wide text-ink-400 dark:text-ink-500">Sinkronisasi terakhir</p>
                    @if ($lastAissSync?->completed_at)
                        @php($syncStatus = match ($lastAissSync->status) { 'completed' => ['Berhasil', 'text-emerald-700 dark:text-emerald-300'], 'partial' => ['Parsial', 'text-amber-700 dark:text-amber-300'], 'failed' => ['Gagal', 'text-rose-700 dark:text-rose-300'], default => [$lastAissSync->status, 'text-ink-500 dark:text-ink-400'] })
                        <p class="mt-1 text-xs font-bold text-ink-700 dark:text-ink-200">{{ $lastAissSync->completed_at->timezone('Asia/Jakarta')->format('d/m/Y H:i') }} WIB</p>
                        <p class="mt-0.5 text-[10px] font-semibold {{ $syncStatus[1] }}">{{ $syncStatus[0] }}</p>
                    @else
                        <p class="mt-1 text-xs font-semibold text-ink-400 dark:text-ink-500">Belum pernah sinkronisasi</p>
                    @endif
                    @if (auth()->user()?->hasRole(\App\Enums\UserRole::SUPER_ADMIN))
                        <p x-show="aissSyncMessage" x-cloak x-text="aissSyncMessage" class="mt-2 max-w-72 text-[10px] leading-4 text-ink-500 dark:text-ink-400" role="status" aria-live="polite" data-capture-ignore></p>
                    @endif
                </div>
            </div>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full min-w-250 border-separate border-spacing-0 text-xs">
                <thead class="bg-ink-50 text-ink-600 dark:bg-ink-800/80 dark:text-ink-300">
                    <tr>
                        <th rowspan="2" class="sticky left-0 z-10 min-w-60 border-b border-r border-ink-200 bg-ink-50 px-3 py-3 text-left text-[10px] font-extrabold uppercase tracking-wide dark:border-ink-700 dark:bg-ink-800">Status AISS</th>
                        @foreach ($aissSummary['months'] as $month)
                            <th colspan="2" class="border-b border-r border-sky-100 bg-sky-50 px-2 py-2 text-center text-[10px] font-extrabold uppercase tracking-wide text-sky-800 dark:border-sky-900/50 dark:bg-sky-950/30 dark:text-sky-200">{{ $month['label'] }}</th>
                        @endforeach
                        <th rowspan="2" class="min-w-24 border-b border-r border-ink-200 bg-ink-100 px-2 py-3 text-center text-[10px] font-extrabold uppercase tracking-wide text-ink-700 dark:border-ink-700 dark:bg-ink-700 dark:text-ink-100">Total LOP</th>
                        <th rowspan="2" class="min-w-32 border-b border-ink-200 bg-ink-100 px-2 py-3 text-center text-[10px] font-extrabold uppercase tracking-wide text-ink-700 dark:border-ink-700 dark:bg-ink-700 dark:text-ink-100">Total RAB</th>
                    </tr>
                    <tr class="bg-ink-50 text-ink-500 dark:bg-ink-800 dark:text-ink-300">
                        @foreach ($aissSummary['months'] as $month)
                            <th class="min-w-20 border-r border-sky-100 bg-sky-50/70 px-2 py-2 text-center text-[10px] font-extrabold text-sky-800 dark:border-sky-900/50 dark:bg-sky-950/20 dark:text-sky-200">LOP</th>
                            <th class="min-w-28 border-r border-sky-100 bg-sky-50/70 px-2 py-2 text-center text-[10px] font-extrabold text-sky-800 dark:border-sky-900/50 dark:bg-sky-950/20 dark:text-sky-200">RAB</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody class="divide-y divide-ink-100 dark:divide-ink-800">
                    @foreach ($aissSummary['rows'] as $row)
                        <tr class="{{ $row['label'] === 'NOK' ? 'bg-rose-50/70 dark:bg-rose-950/20' : 'text-ink-700 dark:text-ink-200' }}">
                            <th class="sticky left-0 border-r border-ink-100 px-3 py-2.5 text-left font-semibold dark:border-ink-800 {{ $row['label'] === 'NOK' ? 'bg-rose-50 text-rose-800 dark:bg-rose-950/40 dark:text-rose-200' : 'bg-white dark:bg-ink-900' }}">{{ $row['label'] }}</th>
                            @foreach ($aissSummary['months'] as $month)
                                @php($cell = $row['months'][$month['key']])
                                <td class="border-r border-ink-100 px-2 py-2.5 text-center tabular-nums dark:border-ink-800">
                                    @if ($cell['lops'] > 0)
                                        <button type="button" @click="openAissLopModal(@js($row['label']), @js($month['key']))" class="rounded px-1 font-semibold underline underline-offset-2 focus-visible:outline-2 focus-visible:outline-brand-500 {{ $row['label'] === 'NOK' ? 'text-rose-700 decoration-rose-300 hover:text-rose-900 dark:text-rose-300 dark:hover:text-rose-100' : 'text-emerald-700 decoration-emerald-300 hover:text-emerald-900 dark:text-emerald-300 dark:hover:text-emerald-100' }}" title="Lihat daftar LOP {{ $row['label'] }} bulan {{ $month['label'] }}">{{ number_format($cell['lops']) }}</button>
                                    @else
                                        <span class="text-ink-400">0</span>
                                    @endif
                                </td>
                                <td class="border-r border-ink-100 px-2 py-2.5 text-right tabular-nums dark:border-ink-800">
                                    @if ($cell['lops'] > 0)
                                        <button type="button" @click="openAissLopModal(@js($row['label']), @js($month['key']))" class="rounded px-1 font-semibold underline underline-offset-2 focus-visible:outline-2 focus-visible:outline-brand-500 {{ $row['label'] === 'NOK' ? 'text-rose-700 decoration-rose-300 hover:text-rose-900 dark:text-rose-300 dark:hover:text-rose-100' : 'text-emerald-700 decoration-emerald-300 hover:text-emerald-900 dark:text-emerald-300 dark:hover:text-emerald-100' }}" title="Lihat LOP penyusun RAB {{ $row['label'] }} bulan {{ $month['label'] }}">{{ $formatAissNumber($cell['rab']) }}</button>
                                    @else
                                        <span class="text-ink-400">{{ $formatAissNumber($cell['rab']) }}</span>
                                    @endif
                                </td>
                            @endforeach
                            <td class="border-r border-ink-100 px-2 py-2.5 text-center font-bold tabular-nums dark:border-ink-800"><button type="button" @click="openAissLopModal(@js($row['label']))" class="rounded px-1 font-bold underline underline-offset-2 focus-visible:outline-2 focus-visible:outline-brand-500 {{ $row['label'] === 'NOK' ? 'text-rose-700 decoration-rose-300 hover:text-rose-900 dark:text-rose-300 dark:hover:text-rose-100' : 'text-emerald-700 decoration-emerald-300 hover:text-emerald-900 dark:text-emerald-300 dark:hover:text-emerald-100' }}" title="Lihat semua LOP {{ $row['label'] }}">{{ number_format($row['total_lops']) }}</button></td>
                            <td class="px-2 py-2.5 text-right font-bold tabular-nums"><button type="button" @click="openAissLopModal(@js($row['label']))" class="rounded px-1 font-bold underline underline-offset-2 focus-visible:outline-2 focus-visible:outline-brand-500 {{ $row['label'] === 'NOK' ? 'text-rose-700 decoration-rose-300 hover:text-rose-900 dark:text-rose-300 dark:hover:text-rose-100' : 'text-emerald-700 decoration-emerald-300 hover:text-emerald-900 dark:text-emerald-300 dark:hover:text-emerald-100' }}" title="Lihat LOP penyusun RAB {{ $row['label'] }}">{{ $formatAissNumber($row['total_rab']) }}</button></td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot class="bg-ink-100 font-extrabold text-ink-900 dark:bg-ink-800 dark:text-white">
                    <tr>
                        <th class="sticky left-0 border-r border-ink-200 bg-ink-100 px-3 py-3 text-left dark:border-ink-700 dark:bg-ink-800">Grand Total</th>
                        @foreach ($aissSummary['months'] as $month)
                            <td class="border-r border-ink-200 px-2 py-3 text-center tabular-nums dark:border-ink-700"><button type="button" @click="openAissLopModal('__ALL__', @js($month['key']))" class="rounded px-1 font-extrabold text-brand-700 underline decoration-brand-300 underline-offset-2 hover:text-brand-900 focus-visible:outline-2 focus-visible:outline-brand-500 dark:text-brand-300 dark:hover:text-brand-100" title="Lihat semua LOP bulan {{ $month['label'] }}">{{ number_format($aissSummary['totals'][$month['key']]['lops']) }}</button></td>
                            <td class="border-r border-ink-200 px-2 py-3 text-right tabular-nums dark:border-ink-700"><button type="button" @click="openAissLopModal('__ALL__', @js($month['key']))" class="rounded px-1 font-extrabold text-brand-700 underline decoration-brand-300 underline-offset-2 hover:text-brand-900 focus-visible:outline-2 focus-visible:outline-brand-500 dark:text-brand-300 dark:hover:text-brand-100" title="Lihat LOP penyusun RAB bulan {{ $month['label'] }}">{{ $formatAissNumber($aissSummary['totals'][$month['key']]['rab']) }}</button></td>
                        @endforeach
                        <td class="border-r border-ink-200 px-2 py-3 text-center tabular-nums dark:border-ink-700"><button type="button" @click="openAissLopModal('__ALL__')" class="rounded px-1 font-extrabold text-brand-700 underline decoration-brand-300 underline-offset-2 hover:text-brand-900 focus-visible:outline-2 focus-visible:outline-brand-500 dark:text-brand-300 dark:hover:text-brand-100" title="Lihat semua LOP pada rangkuman">{{ number_format(collect($aissSummary['totals'])->sum('lops')) }}</button></td>
                        <td class="px-2 py-3 text-right tabular-nums"><button type="button" @click="openAissLopModal('__ALL__')" class="rounded px-1 font-extrabold text-brand-700 underline decoration-brand-300 underline-offset-2 hover:text-brand-900 focus-visible:outline-2 focus-visible:outline-brand-500 dark:text-brand-300 dark:hover:text-brand-100" title="Lihat LOP penyusun seluruh RAB">{{ $formatAissNumber(collect($aissSummary['totals'])->sum('rab')) }}</button></td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </section>

    <section class="overflow-hidden rounded-md border border-ink-100 bg-white shadow-sm dark:border-ink-800 dark:bg-ink-900">
        <div class="border-b border-ink-100 p-5 dark:border-ink-800">
            <h2 class="text-sm font-extrabold text-ink-900 dark:text-white">LOP NOK per Branch · {{ $aissSummary['year'] }}</h2>
            <p class="mt-1 text-xs leading-5 text-ink-500 dark:text-ink-400">Rangkuman LOP {{ $aissSummary['budgetType'] }} tanpa Status AISS berdasarkan Branch dan bulan reported date.</p>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full min-w-150 border-separate border-spacing-0 text-xs">
                <thead class="bg-ink-50 text-ink-600 dark:bg-ink-800/80 dark:text-ink-300">
                    <tr>
                        <th class="sticky left-0 min-w-60 border-b border-r border-ink-200 bg-ink-50 px-3 py-3 text-left text-[10px] font-extrabold uppercase tracking-wide dark:border-ink-700 dark:bg-ink-800">Branch</th>
                        @foreach ($aissSummary['months'] as $month)
                            <th class="min-w-24 border-b border-r border-sky-100 bg-sky-50 px-3 py-3 text-center text-[10px] font-extrabold uppercase tracking-wide text-sky-800 dark:border-sky-900/50 dark:bg-sky-950/30 dark:text-sky-200">{{ $month['label'] }}</th>
                        @endforeach
                        <th class="min-w-24 border-b border-r border-ink-200 bg-ink-100 px-3 py-3 text-center text-[10px] font-extrabold uppercase tracking-wide text-ink-700 dark:border-ink-700 dark:bg-ink-700 dark:text-ink-100">Total LOP</th>
                        <th class="min-w-32 border-b border-ink-200 bg-ink-100 px-3 py-3 text-center text-[10px] font-extrabold uppercase tracking-wide text-ink-700 dark:border-ink-700 dark:bg-ink-700 dark:text-ink-100">Total RAB</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-ink-100 dark:divide-ink-800">
                    @forelse ($aissSummary['nokBranches'] as $branch)
                        <tr class="text-ink-700 dark:text-ink-200">
                            <th class="sticky left-0 border-r border-ink-100 bg-white px-3 py-2.5 text-left font-semibold dark:border-ink-800 dark:bg-ink-900">{{ $branch['label'] }}</th>
                            @foreach ($aissSummary['months'] as $month)
                                <td class="border-r border-ink-100 px-3 py-2.5 text-center tabular-nums dark:border-ink-800">
                                    @if ($branch['months'][$month['key']] > 0)
                                        <button type="button" @click="openAissLopModal('NOK', @js($month['key']), @js($branch['key']), @js($branch['label']))" class="rounded px-1 font-semibold text-brand-700 underline decoration-brand-300 underline-offset-2 hover:text-brand-900 focus-visible:outline-2 focus-visible:outline-brand-500 dark:text-brand-300 dark:hover:text-brand-100" title="Lihat LOP NOK {{ $branch['label'] }} bulan {{ $month['label'] }}">{{ number_format($branch['months'][$month['key']]) }}</button>
                                    @else
                                        <span class="text-ink-400">0</span>
                                    @endif
                                </td>
                            @endforeach
                            <td class="border-r border-ink-100 px-3 py-2.5 text-center font-bold tabular-nums dark:border-ink-800"><button type="button" @click="openAissLopModal('NOK', '', @js($branch['key']), @js($branch['label']))" class="rounded px-1 font-bold text-brand-700 underline decoration-brand-300 underline-offset-2 hover:text-brand-900 focus-visible:outline-2 focus-visible:outline-brand-500 dark:text-brand-300 dark:hover:text-brand-100" title="Lihat semua LOP NOK {{ $branch['label'] }}">{{ number_format($branch['total']) }}</button></td>
                            <td class="px-3 py-2.5 text-right font-bold tabular-nums"><button type="button" @click="openAissLopModal('NOK', '', @js($branch['key']), @js($branch['label']))" class="rounded px-1 font-bold text-brand-700 underline decoration-brand-300 underline-offset-2 hover:text-brand-900 focus-visible:outline-2 focus-visible:outline-brand-500 dark:text-brand-300 dark:hover:text-brand-100" title="Lihat LOP NOK penyusun RAB {{ $branch['label'] }}">{{ $formatAissNumber($branch['rab']) }}</button></td>
                        </tr>
                    @empty
                        <tr><td colspan="{{ count($aissSummary['months']) + 3 }}" class="px-4 py-8 text-center text-ink-400">Tidak ada LOP NOK pada periode ini.</td></tr>
                    @endforelse
                </tbody>
                <tfoot class="bg-ink-100 font-extrabold text-ink-900 dark:bg-ink-800 dark:text-white">
                    <tr>
                        <th class="sticky left-0 border-r border-ink-200 bg-ink-100 px-3 py-3 text-left dark:border-ink-700 dark:bg-ink-800">Grand Total</th>
                        @foreach ($aissSummary['months'] as $month)
                            <td class="border-r border-ink-200 px-3 py-3 text-center tabular-nums dark:border-ink-700"><button type="button" @click="openAissLopModal('NOK', @js($month['key']))" class="rounded px-1 font-extrabold text-brand-700 underline decoration-brand-300 underline-offset-2 hover:text-brand-900 focus-visible:outline-2 focus-visible:outline-brand-500 dark:text-brand-300 dark:hover:text-brand-100" title="Lihat semua LOP NOK bulan {{ $month['label'] }}">{{ number_format($aissSummary['nokTotals'][$month['key']]) }}</button></td>
                        @endforeach
                        <td class="border-r border-ink-200 px-3 py-3 text-center tabular-nums dark:border-ink-700"><button type="button" @click="openAissLopModal('NOK')" class="rounded px-1 font-extrabold text-brand-700 underline decoration-brand-300 underline-offset-2 hover:text-brand-900 focus-visible:outline-2 focus-visible:outline-brand-500 dark:text-brand-300 dark:hover:text-brand-100" title="Lihat semua LOP NOK">{{ number_format(array_sum($aissSummary['nokTotals'])) }}</button></td>
                        <td class="px-3 py-3 text-right tabular-nums"><button type="button" @click="openAissLopModal('NOK')" class="rounded px-1 font-extrabold text-brand-700 underline decoration-brand-300 underline-offset-2 hover:text-brand-900 focus-visible:outline-2 focus-visible:outline-brand-500 dark:text-brand-300 dark:hover:text-brand-100" title="Lihat LOP NOK penyusun seluruh RAB">{{ $formatAissNumber($aissSummary['nokRabTotal']) }}</button></td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </section>
</div>
