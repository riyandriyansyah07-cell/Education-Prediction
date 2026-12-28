@extends('layouts.app')

@section('title', 'Mahasiswa bimbingan')

@php
    $notifications = $notifications ?? collect();
    $unreadNotifIds = $unreadNotifIds ?? [];
    $statusCounts = $statusCounts ?? [];
    $riskPcts = $riskPcts ?? ['tinggi' => 0, 'sedang' => 0, 'rendah' => 0, 'belum' => 0];
    $priorityCount = (int) ($priorityCount ?? 0);
    $escalatedCount = (int) ($escalatedCount ?? 0);
    $handledCount = (int) ($handledCount ?? 0);
    $handledPct = (int) ($handledPct ?? 0);
    $semesterStats = $semesterStats ?? collect();
    $topFactors = $topFactors ?? collect();
    $statusFilter = $statusFilter ?? null;

    $visibleTotal = max(0, (int) ($counts['semua'] ?? 0));
    $totalAll = max(0, (int) ($total ?? 0));
    $consentPct = $totalAll > 0 ? round(($visibleTotal / $totalAll) * 100) : 0;
    $attentionCount = (int) ($counts['tinggi'] ?? 0) + (int) ($counts['sedang'] ?? 0);
    $attentionPct = $visibleTotal > 0 ? round(($attentionCount / $visibleTotal) * 100, 1) : 0.0;

    $donutRadius = 56;
    $donutCircumference = 2 * M_PI * $donutRadius;
    $donutSegments = [
        ['key' => 'tinggi', 'label' => 'Risiko Tinggi', 'count' => (int) ($counts['tinggi'] ?? 0), 'pct' => $riskPcts['tinggi'] ?? 0, 'color' => 'var(--bad)'],
        ['key' => 'sedang', 'label' => 'Risiko Sedang', 'count' => (int) ($counts['sedang'] ?? 0), 'pct' => $riskPcts['sedang'] ?? 0, 'color' => 'var(--warn)'],
        ['key' => 'rendah', 'label' => 'Risiko Rendah', 'count' => (int) ($counts['rendah'] ?? 0), 'pct' => $riskPcts['rendah'] ?? 0, 'color' => 'var(--ok)'],
        ['key' => 'belum', 'label' => 'Belum Dihitung', 'count' => (int) ($counts['belum'] ?? 0), 'pct' => $riskPcts['belum'] ?? 0, 'color' => 'var(--line-strong)'],
    ];

    $followUpMeta = [
        'belum_dihubungi' => ['label' => 'Belum dihubungi', 'color' => 'var(--bad)', 'desc' => 'Menunggu kontak awal DPA'],
        'dijadwalkan' => ['label' => 'Dijadwalkan', 'color' => 'var(--warn)', 'desc' => 'Jadwal konsultasi sudah dibuat'],
        'sudah_bimbingan' => ['label' => 'Sudah bimbingan', 'color' => 'var(--accent)', 'desc' => 'Sudah sesi bimbingan & dipantau'],
        'selesai' => ['label' => 'Selesai', 'color' => 'var(--ok)', 'desc' => 'Tindak lanjut semester tuntas'],
    ];

    $maxSemTotal = max(1, (int) ($semesterStats->max('total') ?? 1));
    $maxFactorCount = max(1, (int) ($topFactors->max('count') ?? 1));
@endphp

@section('content')
<style>
    .dpa-hero {
        padding: 0.15rem 0 1.25rem;
        border-bottom: 1px solid var(--line);
    }
    .dpa-pill {
        display: inline-flex;
        align-items: center;
        gap: 0.45rem;
        padding: 0.25rem 0.65rem;
        border-radius: 9999px;
        font-size: 11px;
        font-weight: 600;
        border: 1px solid color-mix(in srgb, var(--accent) 28%, var(--line));
        background: var(--surface);
        color: var(--ink-2);
    }
    .dpa-dot { width: 7px; height: 7px; border-radius: 9999px; background: var(--ok); display: inline-block; }

    .dpa-kpi-grid {
        display: grid;
        gap: 1rem;
        grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
    }
    .dpa-kpi {
        border-radius: 12px;
        border: 1px solid var(--line);
        background: var(--surface);
        padding: 1.15rem 1.25rem;
        display: flex;
        flex-direction: column;
        justify-content: space-between;
        min-width: 0;
        transition: transform 0.16s ease, border-color 0.16s ease, box-shadow 0.16s ease;
    }
    .dpa-kpi:hover { transform: translateY(-2px); border-color: var(--line-strong); box-shadow: 0 8px 22px -12px rgba(0,0,0,0.18); }
    .dpa-kpi-clickable { cursor: pointer; text-align: left; }
    .dpa-kpi-icon {
        width: 34px; height: 34px; border-radius: 9px;
        display: inline-flex; align-items: center; justify-content: center;
        flex-shrink: 0;
    }
    .dpa-mini-bar { height: 5px; width: 100%; border-radius: 9999px; background: var(--bg); overflow: hidden; margin-top: 0.65rem; }
    .dpa-mini-fill { height: 100%; border-radius: 9999px; transition: width 0.35s ease; }

    .dpa-analytics-grid {
        display: grid;
        gap: 1.25rem;
        grid-template-columns: minmax(280px, 1fr) minmax(320px, 1.45fr);
    }
    .dpa-panel {
        border-radius: 12px;
        border: 1px solid var(--line);
        background: var(--surface);
        padding: 1.3rem 1.4rem;
        min-width: 0;
        max-width: 100%;
        overflow: hidden;
    }
    .dpa-donut-wrap {
        display: flex;
        align-items: center;
        gap: 1.25rem;
        margin-top: 1.15rem;
    }
    .dpa-donut-seg { cursor: pointer; transition: stroke-width 0.16s ease, opacity 0.16s ease; }
    .dpa-donut-seg:hover { stroke-width: 21; }
    .dpa-legend-btn {
        width: 100%;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 0.5rem;
        padding: 0.44rem 0.6rem;
        border-radius: 8px;
        border: 1px solid transparent;
        background: transparent;
        cursor: pointer;
        text-align: left;
        font-size: 12px;
        color: var(--ink);
        transition: background 0.15s ease, border-color 0.15s ease;
    }
    .dpa-legend-btn:hover, .dpa-legend-btn.is-active { background: var(--bg); border-color: var(--line); }

    .dpa-tabs {
        display: inline-flex;
        gap: 0.25rem;
        padding: 0.25rem;
        border-radius: 9px;
        background: var(--bg);
        border: 1px solid var(--line);
        flex-wrap: wrap;
    }
    .dpa-tab {
        padding: 0.34rem 0.72rem;
        border-radius: 7px;
        font-size: 12px;
        font-weight: 500;
        color: var(--ink-2);
        background: transparent;
        border: none;
        cursor: pointer;
        transition: background 0.15s ease, color 0.15s ease, box-shadow 0.15s ease;
    }
    .dpa-tab.is-active {
        background: var(--surface);
        color: var(--ink);
        box-shadow: 0 1px 3px rgba(0,0,0,0.08);
    }

    .dpa-bar-row {
        padding: 0.55rem 0.65rem;
        border-radius: 9px;
        cursor: pointer;
        border: 1px solid transparent;
        transition: background 0.15s ease, border-color 0.15s ease;
    }
    .dpa-bar-row:hover, .dpa-bar-row.is-active { background: var(--bg); border-color: var(--line); }
    .dpa-bar-track {
        height: 10px;
        width: 100%;
        border-radius: 9999px;
        overflow: hidden;
        background: var(--bg);
        border: 1px solid var(--line);
    }
    .dpa-bar-fill { display: flex; height: 100%; border-radius: 9999px; overflow: hidden; }

    .dpa-toolbar {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        justify-content: space-between;
        gap: 0.75rem;
        padding-bottom: 1rem;
        border-bottom: 1px solid var(--line);
    }
    .dpa-chip-row { display: flex; flex-wrap: wrap; gap: 0.4rem; }
    .dpa-chip {
        display: inline-flex;
        align-items: center;
        gap: 0.35rem;
        padding: 0.32rem 0.72rem;
        border-radius: 9999px;
        font-size: 12px;
        font-weight: 500;
        border: 1px solid var(--line);
        background: var(--bg);
        color: var(--ink-2);
        cursor: pointer;
        transition: background 0.15s ease, border-color 0.15s ease, color 0.15s ease;
    }
    .dpa-chip:hover { border-color: var(--line-strong); color: var(--ink); }
    .dpa-chip.is-active {
        background: var(--accent);
        border-color: var(--accent);
        color: #ffffff;
    }
    .dpa-search {
        padding: 0.42rem 0.75rem;
        border-radius: 8px;
        border: 1px solid var(--line);
        background: var(--bg);
        color: var(--ink);
        font-size: 13px;
        min-width: 210px;
    }
    .dpa-search:focus { outline: none; border-color: var(--accent); }
    .dpa-select {
        padding: 0.42rem 0.7rem;
        border-radius: 8px;
        border: 1px solid var(--line);
        background: var(--bg);
        color: var(--ink);
        font-size: 12px;
    }
    .dpa-status-badge {
        display: inline-flex;
        align-items: center;
        gap: 0.35rem;
        padding: 0.22rem 0.58rem;
        border-radius: 9999px;
        font-size: 11px;
        font-weight: 500;
        border: 1px solid var(--line);
        background: var(--bg);
        white-space: nowrap;
    }
    .dpa-priority-tag {
        display: inline-flex;
        align-items: center;
        padding: 0.1rem 0.45rem;
        border-radius: 9999px;
        font-size: 10px;
        font-weight: 600;
        background: color-mix(in srgb, var(--bad) 14%, transparent);
        color: var(--bad);
        border: 1px solid color-mix(in srgb, var(--bad) 30%, transparent);
        margin-left: 0.35rem;
        vertical-align: middle;
    }

    @media (max-width: 960px) {
        .dpa-analytics-grid { grid-template-columns: 1fr; }
    }
    @media (max-width: 640px) {
        .dpa-hero { padding: 0 0 1rem; }
        .dpa-donut-wrap { flex-direction: column; align-items: stretch; }
        .dpa-search { min-width: 100%; }
    }
    .dpa-wave-head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 0.9rem; margin-bottom: 1.15rem; }
    .dpa-wave-stats { display: flex; flex-wrap: wrap; align-items: baseline; gap: 1.4rem; margin-bottom: 1rem; }
    .dpa-wave-stat-sep { padding-left: 1.4rem; border-left: 1px solid var(--line); }
    .dpa-wave-wrap { position: relative; width: 100%; }
    .dpa-wave-scroll { width: 100%; max-width: 100%; overflow-x: auto; -webkit-overflow-scrolling: touch; padding-bottom: 0.25rem; }
    .dpa-wave-svg { width: 100%; height: auto; display: block; overflow: hidden; }
    .dpa-wave-dot { cursor: pointer; transition: stroke-width 0.15s ease; }
    .dpa-wave-dot:hover { stroke-width: 3.5; }
    .dpa-wave-tip {
        position: absolute; pointer-events: none; z-index: 25; display: none;
        min-width: 175px; max-width: 230px; padding: 0.6rem 0.75rem; border-radius: 10px;
        background: var(--surface); border: 1px solid var(--line-strong);
        box-shadow: 0 12px 28px -8px rgba(15, 23, 42, 0.2);
        font-size: 11.5px; line-height: 1.45; color: var(--ink);
    }
    .dpa-wave-mobile-bar {
        display: none; margin-top: 0.65rem; padding: 0.55rem 0.75rem; border-radius: 9px;
        border: 1px solid var(--line); background: var(--bg);
        font-size: 12px; color: var(--ink-2); align-items: center; justify-content: space-between; gap: 0.5rem;
    }
    @media (max-width: 960px) {
        .dpa-analytics-grid { grid-template-columns: minmax(0, 1fr); }
    }
    @media (max-width: 640px) {
        .dpa-wave-svg { min-width: 500px; }
        .dpa-wave-tip { display: none !important; }
        .dpa-wave-mobile-bar { display: flex; }
        .dpa-wave-stats { gap: 1rem; }
        .dpa-wave-stat-sep { padding-left: 1rem; }
    }
</style>

{{-- Header Ringkas DPA --}}
<section class="dpa-hero">
    <div style="display:flex;flex-wrap:wrap;align-items:flex-end;justify-content:space-between;gap:1rem;">
        <div>
            <p class="text-xs text-ink-3">Panel Perwalian DPA &middot; {{ $visibleTotal }} mahasiswa bimbingan</p>
            <h1 class="rise mt-1 text-2xl sm:text-3xl font-semibold tracking-tight">Mahasiswa bimbingan</h1>
            <p class="rise mt-1 text-sm text-ink-2" style="--i: 1">
                Pantau kondisi risiko, tindak lanjut, dan prioritas mahasiswa yang perlu dibimbing.
            </p>
        </div>

        <div style="display:flex;flex-wrap:wrap;align-items:center;gap:0.6rem;">
            @if ($priorityCount > 0)
                <button type="button" id="dpa-priority-cta" class="btn btn-primary btn-sm" style="display:inline-flex;align-items:center;gap:0.45rem;">
                    <span>Prioritas Dihubungi</span>
                    <span class="mono" style="background:rgba(255,255,255,0.2);padding:0.05rem 0.45rem;border-radius:9999px;font-size:11px;">{{ $priorityCount }}</span>
                </button>
            @endif
        </div>
    </div>
</section>

{{-- Pemberitahuan Kenaikan Risiko --}}
@if ($notifications->isNotEmpty())
    <section class="mt-5 rounded-xl border border-bad/40 bg-bad/10 p-4" aria-label="Pemberitahuan kenaikan risiko">
        <p class="text-xs font-semibold uppercase tracking-wider text-bad">Kenaikan Risiko ke Tinggi</p>
        <ul class="mt-2 space-y-1.5 text-sm">
            @foreach ($notifications as $notif)
                <li class="flex items-center justify-between gap-3">
                    <span>
                        @if (in_array($notif->id, $unreadNotifIds, true))
                            <strong class="text-bad">[Baru]</strong>
                        @endif
                        {{ $notif->message }}
                    </span>
                    <span class="mono text-xs text-ink-3">{{ $notif->created_at?->translatedFormat('j M, H:i') }}</span>
                </li>
            @endforeach
        </ul>
    </section>
@endif

@if ($visibleTotal === 0)
    <section class="mt-8 rounded-xl border border-dashed border-line-strong bg-surface p-8 text-center">
        <h2 class="text-xl font-medium">{{ $totalAll > 0 ? 'Belum ada mahasiswa yang memberi izin' : 'Belum ada mahasiswa bimbingan' }}</h2>
        <p class="mt-2 text-sm text-ink-2">{{ $totalAll > 0
            ? $totalAll.' mahasiswa bimbingan Anda belum mengaktifkan izin. Datanya muncul di sini setelah mereka menekan Berikan izin di menu Privasi.'
            : 'Daftar terisi setelah Sekretariat FTII menetapkan mahasiswa bimbingan dan mahasiswanya memberi izin.' }}</p>
    </section>
@else
    {{-- 4 Kartu Ringkasan DPA --}}
    <section class="dpa-kpi-grid mt-6" aria-label="Ringkasan utama DPA">
        <div class="dpa-kpi">
            <p class="text-xs font-medium text-ink-3">Anak Bimbingan Aktif</p>
            <p class="num mono mt-2 text-3xl font-semibold leading-none text-ink">
                {{ $visibleTotal }} <span class="text-sm font-normal text-ink-3">/ {{ $totalAll }}</span>
            </p>
            <p class="mt-2.5 text-xs text-ink-2">{{ ($pending ?? 0) > 0 ? $pending.' belum memberi izin' : 'Semua sudah memberi izin' }}</p>
        </div>

        <div class="dpa-kpi">
            <p class="text-xs font-medium text-ink-3">Perlu Perhatian</p>
            <p class="num mono mt-2 text-3xl font-semibold leading-none" style="color:{{ $counts['tinggi'] > 0 ? 'var(--bad)' : ($attentionCount > 0 ? 'var(--warn)' : 'var(--ink)') }};">
                {{ $attentionCount }}
            </p>
            <p class="mt-2.5 text-xs text-ink-2">
                <strong>{{ $counts['tinggi'] }}</strong> tinggi &middot;
                <strong>{{ $counts['sedang'] }}</strong> sedang
                @if ($escalatedCount > 0)
                    &middot; <span style="color:var(--bad);font-weight:600;">&uarr; {{ $escalatedCount }} naik</span>
                @endif
            </p>
        </div>

        <button type="button" class="dpa-kpi dpa-kpi-clickable" data-quick-priority>
            <p class="text-xs font-medium text-ink-3">Belum Dihubungi</p>
            <p class="num mono mt-2 text-3xl font-semibold leading-none" style="color:{{ $priorityCount > 0 ? 'var(--warn)' : 'var(--ink)' }};">
                {{ $priorityCount }}
            </p>
            <p class="mt-2.5 text-xs text-ink-2">
                @if ($priorityCount > 0)
                    Risiko tinggi/sedang &rarr; <span class="text-accent font-medium">Saring</span>
                @else
                    Semua yang berisiko sudah ditindaklanjuti
                @endif
            </p>
        </button>

        <div class="dpa-kpi">
            <p class="text-xs font-medium text-ink-3">Progres Perwalian</p>
            <p class="num mono mt-2 text-3xl font-semibold leading-none text-ink">{{ $handledPct }}%</p>
            <p class="mt-2.5 text-xs text-ink-2">{{ $handledCount }} dari {{ $visibleTotal }} sudah bimbingan / selesai</p>
        </div>
    </section>

    {{-- Visualisasi Grafik Khusus DPA --}}
    <section class="dpa-analytics-grid mt-6" aria-label="Visualisasi data anak bimbingan">
        {{-- Kiri: Donut Distribusi Risiko --}}
        <div class="dpa-panel">
            <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:0.75rem;">
                <div>
                    <h2 class="text-base font-semibold">Distribusi Risiko Bimbingan</h2>
                    <p class="mt-0.5 text-xs text-ink-3">Klik segmen atau kategori untuk menyaring daftar mahasiswa.</p>
                </div>
                <span class="mono text-xs text-ink-3" style="white-space:nowrap;flex-shrink:0;">{{ $attentionPct }}% atensi</span>
            </div>

            <div class="dpa-donut-wrap">
                <svg viewBox="0 0 148 148" width="142" height="142" role="img" aria-label="Diagram donat risiko mahasiswa bimbingan" style="flex-shrink:0;margin:0 auto;">
                    <circle cx="74" cy="74" r="{{ $donutRadius }}" fill="none" stroke="var(--bg)" stroke-width="18" />
                    @php $offset = 0; @endphp
                    @foreach ($donutSegments as $seg)
                        @if ($seg['count'] > 0 && $visibleTotal > 0)
                            @php
                                $dash = ($seg['count'] / $visibleTotal) * $donutCircumference;
                            @endphp
                            <circle
                                class="dpa-donut-seg"
                                data-filter-risk="{{ $seg['key'] }}"
                                cx="74" cy="74" r="{{ $donutRadius }}"
                                fill="none"
                                stroke="{{ $seg['color'] }}"
                                stroke-width="18"
                                stroke-dasharray="{{ number_format($dash, 2, '.', '') }} {{ number_format($donutCircumference, 2, '.', '') }}"
                                stroke-dashoffset="-{{ number_format($offset, 2, '.', '') }}"
                                transform="rotate(-90 74 74)"
                            >
                                <title>{{ $seg['label'] }}: {{ $seg['count'] }} mahasiswa ({{ $seg['pct'] }}%)</title>
                            </circle>
                            @php $offset += $dash; @endphp
                        @endif
                    @endforeach
                    <text x="74" y="70" text-anchor="middle" fill="var(--ink)" font-size="24" font-weight="700" font-family="ui-monospace, SFMono-Regular, monospace">{{ $visibleTotal }}</text>
                    <text x="74" y="88" text-anchor="middle" fill="var(--ink-3)" font-size="11">bimbingan</text>
                </svg>

                <div style="flex:1;min-width:0;display:flex;flex-direction:column;gap:0.25rem;">
                    @foreach ($donutSegments as $seg)
                        <button type="button" class="dpa-legend-btn" data-filter-risk="{{ $seg['key'] }}">
                            <span style="display:inline-flex;align-items:center;gap:0.5rem;min-width:0;">
                                <span style="width:9px;height:9px;border-radius:9999px;background:{{ $seg['color'] }};flex-shrink:0;"></span>
                                <span class="truncate">{{ $seg['label'] }}</span>
                            </span>
                            <span class="mono" style="flex-shrink:0;color:var(--ink-2);">
                                <strong style="color:var(--ink);">{{ $seg['count'] }}</strong> ({{ $seg['pct'] }}%)
                            </span>
                        </button>
                    @endforeach
                </div>
            </div>
        </div>

        {{-- Kanan: Panel Tab Tugas DPA / Semester / Faktor Dominan --}}
        <div class="dpa-panel">
            <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:0.75rem;">
                <div>
                    <h2 class="text-base font-semibold">Pantauan Tugas &amp; Sebaran</h2>
                    <p class="mt-0.5 text-xs text-ink-3">Klik baris grafik untuk langsung menyaring tabel di bawah.</p>
                </div>
                <div class="dpa-tabs" role="tablist" aria-label="Mode grafik DPA">
                    <button type="button" class="dpa-tab is-active" data-dpa-tab="status" role="tab" aria-selected="true">Tindak Lanjut</button>
                    <button type="button" class="dpa-tab" data-dpa-tab="semester" role="tab" aria-selected="false">Per Semester</button>
                    <button type="button" class="dpa-tab" data-dpa-tab="faktor" role="tab" aria-selected="false">Faktor Dominan</button>
                </div>
            </div>

            {{-- Tab 1: Progres Tindak Lanjut Perwalian --}}
            <div class="mt-4 space-y-2" data-dpa-panel="status">
                @foreach ($followUpMeta as $stKey => $meta)
                    @php
                        $cnt = (int) ($statusCounts[$stKey] ?? 0);
                        $pct = $visibleTotal > 0 ? round(($cnt / $visibleTotal) * 100) : 0;
                    @endphp
                    <div class="dpa-bar-row" data-filter-status="{{ $stKey }}" role="button" tabindex="0">
                        <div style="display:flex;align-items:center;justify-content:space-between;gap:0.5rem;margin-bottom:0.35rem;">
                            <div style="min-width:0;">
                                <span class="text-sm font-medium">{{ $meta['label'] }}</span>
                                <span class="ml-2 text-xs text-ink-3 hidden sm:inline">{{ $meta['desc'] }}</span>
                            </div>
                            <span class="mono text-xs" style="flex-shrink:0;">
                                <strong class="text-ink">{{ $cnt }}</strong>
                                <span class="text-ink-3">({{ $pct }}%)</span>
                            </span>
                        </div>
                        <div class="dpa-bar-track">
                            <div class="dpa-bar-fill" style="width:{{ $pct }}%;background:{{ $meta['color'] }};"></div>
                        </div>
                    </div>
                @endforeach
            </div>

            {{-- Tab 2: Sebaran Risiko per Semester --}}
            <div class="mt-4 space-y-2" data-dpa-panel="semester" style="display:none;">
                @forelse ($semesterStats as $sem)
                    @php
                        $barW = round(($sem['total'] / $maxSemTotal) * 100);
                        $wT = $sem['total'] > 0 ? ($sem['tinggi'] / $sem['total']) * 100 : 0;
                        $wS = $sem['total'] > 0 ? ($sem['sedang'] / $sem['total']) * 100 : 0;
                        $wR = $sem['total'] > 0 ? ($sem['rendah'] / $sem['total']) * 100 : 0;
                        $wB = $sem['total'] > 0 ? ($sem['belum'] / $sem['total']) * 100 : 0;
                    @endphp
                    <div class="dpa-bar-row" data-filter-sem="{{ $sem['key'] }}" role="button" tabindex="0">
                        <div style="display:flex;align-items:center;justify-content:space-between;gap:0.5rem;margin-bottom:0.35rem;">
                            <span class="text-sm font-medium">{{ $sem['label'] }}</span>
                            <span class="mono text-xs text-ink-3">
                                <strong class="text-ink">{{ $sem['total'] }} mhs</strong>
                                @if ($sem['tinggi'] > 0) &middot; <span style="color:var(--bad);">{{ $sem['tinggi'] }} T</span> @endif
                                @if ($sem['sedang'] > 0) &middot; <span style="color:var(--warn);">{{ $sem['sedang'] }} S</span> @endif
                                @if ($sem['rendah'] > 0) &middot; <span style="color:var(--ok);">{{ $sem['rendah'] }} R</span> @endif
                            </span>
                        </div>
                        <div class="dpa-bar-track">
                            <div class="dpa-bar-fill" style="width:{{ $barW }}%;">
                                @if ($wT > 0)<span style="width:{{ $wT }}%;background:var(--bad);"></span>@endif
                                @if ($wS > 0)<span style="width:{{ $wS }}%;background:var(--warn);"></span>@endif
                                @if ($wR > 0)<span style="width:{{ $wR }}%;background:var(--ok);"></span>@endif
                                @if ($wB > 0)<span style="width:{{ $wB }}%;background:var(--line-strong);"></span>@endif
                            </div>
                        </div>
                    </div>
                @empty
                    <p class="py-6 text-center text-sm text-ink-3">Belum ada data semester untuk ditampilkan.</p>
                @endforelse
            </div>

            {{-- Tab 3: Faktor Risiko Dominan --}}
            <div class="mt-4 space-y-2" data-dpa-panel="faktor" style="display:none;">
                @forelse ($topFactors as $fac)
                    @php $facW = round(($fac['count'] / $maxFactorCount) * 100); @endphp
                    <div class="dpa-bar-row" style="cursor:default;">
                        <div style="display:flex;align-items:center;justify-content:space-between;gap:0.5rem;margin-bottom:0.35rem;">
                            <span class="text-sm font-medium truncate">{{ $fac['label'] }}</span>
                            <span class="mono text-xs text-ink-2" style="flex-shrink:0;">
                                <strong class="text-ink">{{ $fac['count'] }}</strong> mahasiswa
                            </span>
                        </div>
                        <div class="dpa-bar-track">
                            <div class="dpa-bar-fill" style="width:{{ $facW }}%;background:var(--accent);"></div>
                        </div>
                    </div>
                @empty
                    <p class="py-6 text-center text-sm text-ink-3">Tidak ada faktor risiko dominan saat ini—seluruh mahasiswa bimbingan dalam kondisi aman.</p>
                @endforelse
            </div>
        </div>
    </section>

    {{-- Grafik Gelombang Sebaran Akademik Bimbingan (Clean, Proporsional & Skalabel) --}}
    @php
        $dpaIpsBuckets = [
            ['label' => '< 2,0', 'count' => 0],
            ['label' => '2,0–2,5', 'count' => 0],
            ['label' => '2,5–3,0', 'count' => 0],
            ['label' => '3,0–3,5', 'count' => 0],
            ['label' => '3,5–3,8', 'count' => 0],
            ['label' => '3,8–4,0', 'count' => 0],
        ];
        $dpaAttBuckets = [
            ['label' => '< 60%', 'count' => 0],
            ['label' => '60–74%', 'count' => 0],
            ['label' => '75–84%', 'count' => 0],
            ['label' => '85–94%', 'count' => 0],
            ['label' => '95–100%', 'count' => 0],
        ];
        $dpaRiskBuckets = [
            ['label' => '0–2 Aman', 'count' => 0],
            ['label' => '2–4 Rendah', 'count' => 0],
            ['label' => '4–6 Sedang', 'count' => 0],
            ['label' => '6–8 Tinggi', 'count' => 0],
            ['label' => '8–10 Kritis', 'count' => 0],
        ];

        $dIpsSum = 0.0; $dIpsN = 0; $dIpsGood = 0;
        $dAttSum = 0.0; $dAttN = 0; $dAttSafe = 0;
        $dRiskSum = 0.0; $dRiskN = 0;

        foreach ($rows as $rItem) {
            $rRes = $rItem['result'] ?? null;
            if (! $rRes) {
                continue;
            }
            $rFeat = is_array($rRes->features) ? $rRes->features : [];
            if (isset($rFeat['ips'])) {
                $v = (float) $rFeat['ips'];
                $dIpsSum += $v; $dIpsN++;
                if ($v >= 3.0) { $dIpsGood++; }
                if ($v < 2.0) { $dpaIpsBuckets[0]['count']++; }
                elseif ($v < 2.5) { $dpaIpsBuckets[1]['count']++; }
                elseif ($v < 3.0) { $dpaIpsBuckets[2]['count']++; }
                elseif ($v < 3.5) { $dpaIpsBuckets[3]['count']++; }
                elseif ($v < 3.8) { $dpaIpsBuckets[4]['count']++; }
                else { $dpaIpsBuckets[5]['count']++; }
            }
            if (isset($rFeat['attendance'])) {
                $a = (float) $rFeat['attendance'];
                $dAttSum += $a; $dAttN++;
                if ($a >= 75.0) { $dAttSafe++; }
                if ($a < 60.0) { $dpaAttBuckets[0]['count']++; }
                elseif ($a < 75.0) { $dpaAttBuckets[1]['count']++; }
                elseif ($a < 85.0) { $dpaAttBuckets[2]['count']++; }
                elseif ($a < 95.0) { $dpaAttBuckets[3]['count']++; }
                else { $dpaAttBuckets[4]['count']++; }
            }
            $sc = (float) $rRes->score;
            $dRiskSum += $sc; $dRiskN++;
            if ($sc < 2.0) { $dpaRiskBuckets[0]['count']++; }
            elseif ($sc < 4.0) { $dpaRiskBuckets[1]['count']++; }
            elseif ($sc < 6.0) { $dpaRiskBuckets[2]['count']++; }
            elseif ($sc < 8.0) { $dpaRiskBuckets[3]['count']++; }
            else { $dpaRiskBuckets[4]['count']++; }
        }

        $dpaDistWaves = [
            'ips' => [
                'buckets' => $dpaIpsBuckets,
                'total' => $dIpsN,
                'avg' => $dIpsN > 0 ? number_format($dIpsSum / $dIpsN, 2, ',', '.') : '-',
                'highlight' => $dIpsN > 0 ? round(($dIpsGood / $dIpsN) * 100).'% di atas 3,00' : '-',
                'color' => 'var(--ok)',
            ],
            'attendance' => [
                'buckets' => $dpaAttBuckets,
                'total' => $dAttN,
                'avg' => $dAttN > 0 ? number_format($dAttSum / $dAttN, 1, ',', '.').'%' : '-',
                'highlight' => $dAttN > 0 ? round(($dAttSafe / $dAttN) * 100).'% memenuhi syarat 75%' : '-',
                'color' => 'var(--accent)',
            ],
            'risk' => [
                'buckets' => $dpaRiskBuckets,
                'total' => $dRiskN,
                'avg' => $dRiskN > 0 ? number_format($dRiskSum / $dRiskN, 2, ',', '.').'/10' : '-',
                'highlight' => $dRiskN.' mahasiswa teranalisis',
                'color' => 'var(--warn)',
            ],
        ];

        $buildDpaDistSvg = function (array $series, int $w = 780, int $h = 225) {
            $buckets = $series['buckets'] ?? [];
            $padL = 40; $padR = 26; $padT = 32; $padB = 38;
            $innerPadX = 44;
            $plotW = $w - $padL - $padR;
            $plotH = $h - $padT - $padB;
            $n = count($buckets);

            $counts = array_map(fn ($b) => (int) ($b['count'] ?? 0), $buckets);
            $maxVal = max(1, $counts !== [] ? max($counts) : 1);
            $yMax = $maxVal <= 4 ? 4 : (int) (ceil($maxVal / 4) * 4);
            if ($yMax === $maxVal) {
                $yMax += max(1, (int) ceil($maxVal * 0.25));
            }

            $ticks = [];
            for ($k = 0; $k <= 4; $k++) {
                $ratio = $k / 4.0;
                $gy = round($padT + (1.0 - $ratio) * $plotH, 1);
                $ticks[] = ['y' => $gy, 'val' => (int) round($ratio * $yMax)];
            }

            $coords = [];
            $usableW = max(1, $plotW - ($innerPadX * 2));
            $peakIdx = 0;
            $peakCount = -1;
            foreach ($buckets as $i => $b) {
                $x = $n > 1 ? round($padL + $innerPadX + ($i / ($n - 1)) * $usableW, 1) : round($padL + ($plotW / 2), 1);
                $cnt = (int) ($b['count'] ?? 0);
                if ($cnt > $peakCount) {
                    $peakCount = $cnt;
                    $peakIdx = $i;
                }
                $y = round($padT + (1.0 - ($cnt / $yMax)) * $plotH, 1);
                $coords[] = ['x' => $x, 'y' => $y, 'label' => $b['label'], 'count' => $cnt];
            }

            $line = '';
            $area = '';
            if ($coords !== []) {
                $line = 'M '.$coords[0]['x'].' '.$coords[0]['y'];
                for ($i = 0; $i < count($coords) - 1; $i++) {
                    $p1 = $coords[$i];
                    $p2 = $coords[$i + 1];
                    $midX = round(($p1['x'] + $p2['x']) / 2, 1);
                    $line .= ' C '.$midX.' '.$p1['y'].', '.$midX.' '.$p2['y'].', '.$p2['x'].' '.$p2['y'];
                }
                $bottomY = $padT + $plotH;
                $area = $line.' L '.$coords[count($coords) - 1]['x'].' '.$bottomY.' L '.$coords[0]['x'].' '.$bottomY.' Z';
            }

            return [
                'w' => $w, 'h' => $h, 'padL' => $padL, 'padR' => $padR, 'padT' => $padT, 'padB' => $padB,
                'plotW' => $plotW, 'plotH' => $plotH, 'peakIdx' => $peakIdx,
                'ticks' => $ticks, 'coords' => $coords, 'line' => $line, 'area' => $area,
            ];
        };

        $dpaWaveTabs = [
            'ips' => ['title' => 'IPS', 'sub' => 'Rata-rata IPS'],
            'attendance' => ['title' => 'Kehadiran', 'sub' => 'Rata-rata Hadir'],
            'risk' => ['title' => 'Skor Risiko', 'sub' => 'Rata-rata Skor'],
        ];
    @endphp

    <section class="dpa-panel mt-6" style="padding:1.45rem 1.65rem;" aria-label="Sebaran akademik anak bimbingan">
        <div class="dpa-wave-head">
            <div>
                <h2 class="text-base font-semibold">Sebaran Akademik Bimbingan</h2>
                <p class="mt-0.5 text-xs text-ink-3">Jumlah mahasiswa bimbingan pada tiap rentang nilai.</p>
            </div>
            <div class="dpa-tabs" role="tablist" aria-label="Pilih metrik sebaran bimbingan">
                @foreach ($dpaWaveTabs as $tabKey => $tabMeta)
                    <button type="button" class="dpa-tab {{ $tabKey === 'ips' ? 'is-active' : '' }}" data-dpa-wave-tab="{{ $tabKey }}" onclick="dpaSwitchWaveTab('{{ $tabKey }}')">
                        {{ $tabMeta['title'] }}
                    </button>
                @endforeach
            </div>
        </div>

        @foreach ($dpaWaveTabs as $tabKey => $tabMeta)
            @php
                $series = $dpaDistWaves[$tabKey];
                $svg = $buildDpaDistSvg($series);
                $color = $series['color'];
                $totalN = max(0, (int) ($series['total'] ?? 0));
                $peakPt = $svg['coords'][$svg['peakIdx']] ?? null;
                $peakPct = ($peakPt && $totalN > 0) ? round(($peakPt['count'] / $totalN) * 100, 1) : 0;
            @endphp
            <div data-dpa-wave-panel="{{ $tabKey }}" style="{{ $tabKey === 'ips' ? '' : 'display:none;' }}">
                @if ($totalN === 0)
                    <p class="mt-4 text-sm text-ink-2">Belum ada data analisis akademik untuk mahasiswa bimbingan Anda.</p>
                @else
                    <div class="dpa-wave-stats">
                        <div>
                            <span class="text-xs text-ink-3">{{ $tabMeta['sub'] }}</span>
                            <div class="mono text-xl font-semibold text-ink" style="margin-top:2px;">{{ $series['avg'] }}</div>
                        </div>
                        <div class="dpa-wave-stat-sep">
                            <span class="text-xs text-ink-3">Ringkasan</span>
                            <div class="text-sm font-medium" style="color:{{ $color }};margin-top:3px;">{{ $series['highlight'] }}</div>
                        </div>
                    </div>

                    <div class="dpa-wave-wrap" id="dpa-wave-box-{{ $tabKey }}">
                        <div class="dpa-wave-scroll">
                            <svg class="dpa-wave-svg" viewBox="0 0 {{ $svg['w'] }} {{ $svg['h'] }}" role="img" aria-label="Grafik sebaran {{ $tabMeta['title'] }} mahasiswa bimbingan">
                                <defs>
                                    <linearGradient id="dpaDistGrad_{{ $tabKey }}" x1="0" y1="0" x2="0" y2="1">
                                        <stop offset="0%" stop-color="{{ $color }}" stop-opacity="0.24" />
                                        <stop offset="100%" stop-color="{{ $color }}" stop-opacity="0.01" />
                                    </linearGradient>
                                </defs>

                                @foreach ($svg['ticks'] as $tk)
                                    <line x1="{{ $svg['padL'] }}" y1="{{ $tk['y'] }}" x2="{{ $svg['padL'] + $svg['plotW'] }}" y2="{{ $tk['y'] }}"
                                          stroke="var(--line)" stroke-width="1" stroke-dasharray="3 4" />
                                    <text x="{{ $svg['padL'] - 10 }}" y="{{ $tk['y'] + 4 }}" text-anchor="end" font-size="12" fill="var(--ink-3)" class="mono">{{ $tk['val'] }}</text>
                                @endforeach

                                <path d="{{ $svg['area'] }}" fill="url(#dpaDistGrad_{{ $tabKey }})" />
                                <path d="{{ $svg['line'] }}" fill="none" stroke="{{ $color }}" stroke-width="3" stroke-linecap="round" />

                                @foreach ($svg['coords'] as $pt)
                                    @php $pct = $totalN > 0 ? round(($pt['count'] / $totalN) * 100, 1) : 0; @endphp
                                    <text x="{{ $pt['x'] }}" y="{{ $pt['y'] - 12 }}" text-anchor="middle" font-size="13" font-weight="600"
                                          fill="{{ $pt['count'] > 0 ? 'var(--ink)' : 'var(--ink-3)' }}" class="mono">{{ $pt['count'] }}</text>
                                    <circle cx="{{ $pt['x'] }}" cy="{{ $pt['y'] }}" r="6" fill="{{ $color }}" stroke="var(--surface)" stroke-width="2.4" class="dpa-wave-dot"
                                            onmouseenter="dpaShowWaveTip(event, '{{ $tabKey }}', @js($pt['label']), {{ $pt['count'] }}, {{ $pct }})"
                                            onmousemove="dpaShowWaveTip(event, '{{ $tabKey }}', @js($pt['label']), {{ $pt['count'] }}, {{ $pct }})"
                                            onclick="dpaShowWaveTip(event, '{{ $tabKey }}', @js($pt['label']), {{ $pt['count'] }}, {{ $pct }})"
                                            onmouseleave="dpaHideWaveTip('{{ $tabKey }}')" />
                                    <text x="{{ $pt['x'] }}" y="{{ $svg['padT'] + $svg['plotH'] + 26 }}" text-anchor="middle" font-size="12.5" fill="var(--ink-2)">{{ $pt['label'] }}</text>
                                @endforeach
                            </svg>
                        </div>
                        <div id="dpa-wave-tip-{{ $tabKey }}" class="dpa-wave-tip" role="status" aria-live="polite"></div>

                        @if ($peakPt)
                            <div id="dpa-wave-bar-{{ $tabKey }}" class="dpa-wave-mobile-bar">
                                <span>Rentang <strong class="text-ink">{{ $peakPt['label'] }}</strong></span>
                                <span class="mono font-semibold text-ink">{{ $peakPt['count'] }} mhs ({{ $peakPct }}%)</span>
                            </div>
                        @endif
                    </div>
                @endif
            </div>
        @endforeach
    </section>

    {{-- Daftar Mahasiswa Bimbingan --}}
    <section class="dpa-panel mt-6" id="dpa-table-section" aria-label="Daftar mahasiswa bimbingan">
        <div class="dpa-toolbar">
            <div>
                <h2 class="text-base font-semibold">Daftar Anak Bimbingan</h2>
                <p class="mt-0.5 text-xs text-ink-3">
                    Menampilkan <strong id="dpa-visible-count" class="text-ink">{{ $rows->count() }}</strong> dari {{ $rows->count() }} mahasiswa
                    <span id="dpa-active-filter-label" class="ml-1" style="color:var(--accent);"></span>
                </p>
            </div>
            <div style="display:flex;flex-wrap:wrap;align-items:center;gap:0.5rem;">
                <input type="search" id="dpa-search-input" class="dpa-search" placeholder="Cari nama atau NIM..." aria-label="Cari nama atau NIM mahasiswa">
                <select id="dpa-status-select" class="dpa-select" aria-label="Saring status tindak lanjut">
                    <option value="">Semua status tindak lanjut</option>
                    @foreach ($followUpMeta as $stKey => $meta)
                        <option value="{{ $stKey }}" @selected($statusFilter === $stKey)>{{ $meta['label'] }} ({{ $statusCounts[$stKey] ?? 0 }})</option>
                    @endforeach
                </select>
                <button type="button" id="dpa-reset-filters" class="btn btn-quiet btn-sm" style="display:none;">Reset filter</button>
            </div>
        </div>

        <div class="dpa-chip-row mt-4" role="group" aria-label="Saring menurut tingkat risiko">
            <button type="button" class="dpa-chip {{ $filter === null ? 'is-active' : '' }}" data-chip-risk="">
                Semua <span class="mono opacity-80">{{ $counts['semua'] }}</span>
            </button>
            @foreach (['tinggi' => 'Tinggi', 'sedang' => 'Sedang', 'rendah' => 'Rendah', 'belum' => 'Belum dihitung'] as $rKey => $rLabel)
                <button type="button" class="dpa-chip {{ $filter === $rKey ? 'is-active' : '' }}" data-chip-risk="{{ $rKey }}">
                    {{ $rLabel }} <span class="mono opacity-80">{{ $counts[$rKey] ?? 0 }}</span>
                </button>
            @endforeach
        </div>

        @if ($rows->isEmpty())
            <p class="mt-6 text-sm text-ink-2">Tidak ada mahasiswa pada filter ini. <a href="{{ route('dpa.bimbingan') }}" class="underline">Tampilkan semua</a>.</p>
        @else
            <div class="mt-4 overflow-x-auto">
                <table class="tbl min-w-[52rem]" id="dpa-student-table">
                    <thead>
                        <tr>
                            <th>Mahasiswa</th>
                            <th>Risiko &amp; Skor</th>
                            <th>Tren</th>
                            <th>Tindak Lanjut</th>
                            <th>Sem</th>
                            <th>Faktor Utama</th>
                            <th><span class="sr-only">Aksi</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            @php
                                $res = $row['result'];
                                $stKey = $row['follow_up_status'] ?? 'belum_dihubungi';
                                $stColor = $followUpMeta[$stKey]['color'] ?? 'var(--ink-3)';
                                $semKey = $res?->semester ? (string) ((int) $res->semester) : '0';
                            @endphp
                            <tr
                                data-row-search="{{ mb_strtolower($row['student']->name . ' ' . $row['student']->username) }}"
                                data-row-risk="{{ $row['level'] }}"
                                data-row-status="{{ $stKey }}"
                                data-row-sem="{{ $semKey }}"
                                data-row-priority="{{ ! empty($row['is_priority']) ? '1' : '0' }}"
                            >
                                <td>
                                    <p class="font-medium">
                                        {{ $row['student']->name }}
                                        @if (! empty($row['is_priority']))
                                            <span class="dpa-priority-tag">Prioritas</span>
                                        @endif
                                    </p>
                                    <p class="mono text-xs text-ink-3">{{ $row['student']->username }}</p>
                                </td>
                                <td>
                                    <div style="display:inline-flex;align-items:center;gap:0.45rem;">
                                        <x-risk :level="$row['level']" />
                                        @if ($res)
                                            <span class="mono text-xs text-ink-3">{{ number_format((float) $res->score, 2) }}</span>
                                        @endif
                                    </div>
                                </td>
                                <td class="text-xs">
                                    @if (! empty($row['escalated']))
                                        <span class="rounded border border-bad/40 bg-bad/10 px-2 py-0.5 font-medium text-bad">&uarr; Naik</span>
                                    @elseif (! empty($row['previous_level']))
                                        <span class="text-ink-3">Stabil</span>
                                    @else
                                        <span class="text-ink-3">-</span>
                                    @endif
                                </td>
                                <td>
                                    <span class="dpa-status-badge">
                                        <span style="width:7px;height:7px;border-radius:9999px;background:{{ $stColor }};"></span>
                                        {{ \App\Models\StudentSetting::followUpLabelFor($stKey) }}
                                    </span>
                                </td>
                                <td class="num">{{ $res?->semester ?? '-' }}</td>
                                <td class="text-sm text-ink-2">{{ $res && count($res->factors) ? $res->factors[0]['label'] : '-' }}</td>
                                <td class="text-right">
                                    @if ($res)
                                        <a href="{{ route('dpa.bimbingan.show', $row['student']) }}" class="btn btn-quiet btn-sm">Detail &rarr;</a>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p id="dpa-empty-filtered" class="mt-6 text-center text-sm text-ink-3" style="display:none;">
                Tidak ada mahasiswa yang cocok dengan filter saat ini.
            </p>
        @endif
    </section>

    <script>
        (function () {
            const state = {
                risk: @json($filter ?? ''),
                status: @json($statusFilter ?? ''),
                sem: '',
                priorityOnly: false,
                q: ''
            };

            const rows = Array.from(document.querySelectorAll('#dpa-student-table tbody tr'));
            const countEl = document.getElementById('dpa-visible-count');
            const filterLabelEl = document.getElementById('dpa-active-filter-label');
            const emptyEl = document.getElementById('dpa-empty-filtered');
            const resetBtn = document.getElementById('dpa-reset-filters');
            const searchInput = document.getElementById('dpa-search-input');
            const statusSelect = document.getElementById('dpa-status-select');

            function applyFilters(scrollToTable) {
                let shown = 0;
                const q = state.q.trim().toLowerCase();

                rows.forEach(function (tr) {
                    const okRisk = !state.risk || tr.dataset.rowRisk === state.risk;
                    const okStatus = !state.status || tr.dataset.rowStatus === state.status;
                    const okSem = !state.sem || tr.dataset.rowSem === state.sem;
                    const okPrio = !state.priorityOnly || tr.dataset.rowPriority === '1';
                    const okQ = !q || (tr.dataset.rowSearch || '').includes(q);
                    const visible = okRisk && okStatus && okSem && okPrio && okQ;
                    tr.style.display = visible ? '' : 'none';
                    if (visible) shown++;
                });

                if (countEl) countEl.textContent = String(shown);
                if (emptyEl) emptyEl.style.display = shown === 0 ? '' : 'none';

                const activeTags = [];
                if (state.priorityOnly) activeTags.push('Prioritas Segera Dihubungi');
                if (state.risk) activeTags.push('Risiko: ' + state.risk);
                if (state.status) activeTags.push('Status: ' + state.status.replace('_', ' '));
                if (state.sem) activeTags.push(state.sem === '0' ? 'Belum dihitung' : 'Semester ' + state.sem);

                if (filterLabelEl) {
                    filterLabelEl.textContent = activeTags.length ? '· Filter: ' + activeTags.join(', ') : '';
                }
                if (resetBtn) {
                    resetBtn.style.display = (activeTags.length || q) ? '' : 'none';
                }

                document.querySelectorAll('[data-chip-risk]').forEach(function (btn) {
                    btn.classList.toggle('is-active', !state.priorityOnly && (btn.dataset.chipRisk || '') === state.risk);
                });
                document.querySelectorAll('.dpa-legend-btn').forEach(function (btn) {
                    btn.classList.toggle('is-active', (btn.dataset.filterRisk || '') === state.risk && state.risk !== '');
                });
                document.querySelectorAll('[data-filter-status]').forEach(function (el) {
                    el.classList.toggle('is-active', (el.dataset.filterStatus || '') === state.status && state.status !== '');
                });
                document.querySelectorAll('[data-filter-sem]').forEach(function (el) {
                    el.classList.toggle('is-active', (el.dataset.filterSem || '') === state.sem && state.sem !== '');
                });
                if (statusSelect && statusSelect.value !== state.status) {
                    statusSelect.value = state.status;
                }

                if (scrollToTable) {
                    const target = document.getElementById('dpa-table-section');
                    if (target) target.scrollIntoView({ behavior: 'smooth', block: 'start' });
                }
            }

            // Tab switching
            document.querySelectorAll('[data-dpa-tab]').forEach(function (tab) {
                tab.addEventListener('click', function () {
                    const key = tab.dataset.dpaTab;
                    document.querySelectorAll('[data-dpa-tab]').forEach(function (t) {
                        const active = t.dataset.dpaTab === key;
                        t.classList.toggle('is-active', active);
                        t.setAttribute('aria-selected', active ? 'true' : 'false');
                    });
                    document.querySelectorAll('[data-dpa-panel]').forEach(function (p) {
                        p.style.display = p.dataset.dpaPanel === key ? '' : 'none';
                    });
                });
            });

            // Donut & legend click
            document.querySelectorAll('[data-filter-risk]').forEach(function (el) {
                el.addEventListener('click', function () {
                    const key = el.dataset.filterRisk || '';
                    state.priorityOnly = false;
                    state.risk = state.risk === key ? '' : key;
                    applyFilters(true);
                });
            });

            // Risk chips
            document.querySelectorAll('[data-chip-risk]').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    state.priorityOnly = false;
                    state.risk = btn.dataset.chipRisk || '';
                    applyFilters(false);
                });
            });

            // Status bars
            document.querySelectorAll('[data-filter-status]').forEach(function (el) {
                el.addEventListener('click', function () {
                    const key = el.dataset.filterStatus || '';
                    state.priorityOnly = false;
                    state.status = state.status === key ? '' : key;
                    applyFilters(true);
                });
            });

            // Semester bars
            document.querySelectorAll('[data-filter-sem]').forEach(function (el) {
                el.addEventListener('click', function () {
                    const key = el.dataset.filterSem || '';
                    state.priorityOnly = false;
                    state.sem = state.sem === key ? '' : key;
                    applyFilters(true);
                });
            });

            // Priority quick button & KPI card
            [document.getElementById('dpa-priority-cta'), document.querySelector('[data-quick-priority]')].forEach(function (el) {
                if (!el) return;
                el.addEventListener('click', function () {
                    state.risk = '';
                    state.status = '';
                    state.sem = '';
                    state.priorityOnly = !state.priorityOnly;
                    applyFilters(true);
                });
            });

            if (searchInput) {
                searchInput.addEventListener('input', function () {
                    state.q = searchInput.value;
                    applyFilters(false);
                });
            }
            if (statusSelect) {
                statusSelect.addEventListener('change', function () {
                    state.priorityOnly = false;
                    state.status = statusSelect.value;
                    applyFilters(false);
                });
            }
            if (resetBtn) {
                resetBtn.addEventListener('click', function () {
                    state.risk = '';
                    state.status = '';
                    state.sem = '';
                    state.priorityOnly = false;
                    state.q = '';
                    if (searchInput) searchInput.value = '';
                    applyFilters(false);
                });
            }

            applyFilters(false);
        })();
    
function dpaSwitchWaveTab(tab) {
    document.querySelectorAll('[data-dpa-wave-tab]').forEach(btn => {
        btn.classList.toggle('is-active', btn.dataset.dpaWaveTab === tab);
    });
    document.querySelectorAll('[data-dpa-wave-panel]').forEach(panel => {
        panel.style.display = panel.dataset.dpaWavePanel === tab ? '' : 'none';
    });
}

function dpaEscHtml(str) {
    return String(str ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
}

function dpaShowWaveTip(evt, key, label, count, pct) {
    const box = document.getElementById('dpa-wave-box-' + key);
    const tip = document.getElementById('dpa-wave-tip-' + key);
    const bar = document.getElementById('dpa-wave-bar-' + key);

    if (bar) {
        bar.innerHTML =
            '<span>Rentang <strong class="text-ink">' + dpaEscHtml(label) + '</strong></span>' +
            '<span class="mono font-semibold text-ink">' + count + ' mhs (' + pct + '%)</span>';
    }
    if (!box || !tip) return;

    tip.innerHTML =
        '<div style="font-weight:600;margin-bottom:3px;">Rentang ' + dpaEscHtml(label) + '</div>' +
        '<div style="display:flex;justify-content:space-between;gap:12px;"><span>Jumlah</span><strong class="mono">' + count + ' mahasiswa</strong></div>' +
        '<div style="display:flex;justify-content:space-between;gap:12px;"><span>Proporsi</span><strong class="mono">' + pct + '%</strong></div>';

    tip.style.display = 'block';
    const rect = box.getBoundingClientRect();
    let x = evt.clientX - rect.left + 14;
    let y = evt.clientY - rect.top - tip.offsetHeight - 10;
    if (x + tip.offsetWidth > rect.width - 6) x = evt.clientX - rect.left - tip.offsetWidth - 14;
    if (x < 6) x = 6;
    if (y < 4) y = Math.min(rect.height - tip.offsetHeight - 4, evt.clientY - rect.top + 14);
    if (y < 4) y = 4;
    tip.style.left = x + 'px';
    tip.style.top = y + 'px';
}

function dpaHideWaveTip(key) {
    const tip = document.getElementById('dpa-wave-tip-' + key);
    if (tip) tip.style.display = 'none';
}
</script>
@endif
@endsection