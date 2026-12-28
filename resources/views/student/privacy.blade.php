@extends('layouts.app')

@section('title', 'Privasi dan izin')

@section('content')
<style>
    .priv-info-grid {
        display: grid;
        grid-template-columns: 1fr;
        gap: 1.25rem;
        margin-top: 1.35rem;
        padding-top: 1.25rem;
        border-top: 1px solid var(--line);
    }
    @media (min-width: 640px) {
        .priv-info-grid {
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 1.75rem;
        }
    }
    .priv-remind-form {
        margin-top: 1.15rem;
        display: flex;
        flex-direction: column;
        gap: 0.9rem;
    }
    .priv-check-row {
        display: flex;
        align-items: center;
        gap: 0.7rem;
        padding: 0.78rem 0.95rem;
        border-radius: 12px;
        border: 1px solid var(--line);
        background: var(--sunken);
        cursor: pointer;
    }
</style>

<div>
    <h1 class="rise">Privasi &amp; izin</h1>
    <p class="rise mt-1.5 text-sm text-ink-2" style="--i: 1">Tentukan siapa yang boleh melihat hasil risikomu, apakah AI eksternal boleh dipakai, dan cara sistem mengingatkanmu.</p>
</div>

<div class="mt-6 grid gap-6 lg:grid-cols-12" style="align-items:start;">
    <section class="bg-surface lg:col-span-7" style="padding:1.55rem 1.65rem;" aria-labelledby="izin-dpa">
        <h2 id="izin-dpa" class="text-base font-semibold text-ink">Dosen Pembimbing Akademik</h2>
        @if (! $dpa)
            <p class="mt-3 text-sm text-ink-2">DPA belum ditetapkan. Hubungi sekretariat FTII.</p>
        @else
            <div style="margin-top:1rem;border-radius:14px;background:var(--sunken);border:1px solid var(--line);padding:1.15rem 1.25rem;">
                <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:0.75rem;">
                    <div style="min-width:0;">
                        <p class="text-base font-semibold text-ink" style="margin:0;">{{ $dpa->name }}</p>
                        <p class="text-xs text-ink-2" style="margin:0.3rem 0 0;line-height:1.5;">
                            Dosen Pembimbing Akademik pendamping
                            @if ($dpa->email)
                                &middot; <span class="mono">{{ $dpa->email }}</span>
                            @endif
                        </p>
                        <p class="text-xs text-ink-3" style="margin:0.3rem 0 0;line-height:1.5;">
                            Status tindak lanjut: <strong class="text-ink">{{ $settings->followUpLabel() }}</strong>
                            @if ($settings->last_guidance_at)
                                &middot; Bimbingan terakhir: <strong class="text-ink">{{ $settings->last_guidance_at->translatedFormat('j M Y') }}</strong>
                            @endif
                        </p>
                    </div>

                    <span class="mono" style="font-size:12px;font-weight:700;color:{{ $consent?->granted ? 'var(--ok)' : 'var(--ink-3)' }};flex-shrink:0;">
                        {{ $consent?->granted ? 'Izin aktif' : 'Belum diizinkan' }}
                    </span>
                </div>

                <form method="POST" action="{{ route('mhs.privasi.izin') }}" style="margin-top:0.95rem;padding-top:0.95rem;border-top:1px solid var(--line);display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:0.7rem;">
                    @csrf
                    <input type="hidden" name="granted" value="{{ $consent?->granted ? 0 : 1 }}">
                    <p class="text-xs text-ink-2" style="margin:0;max-width:38ch;line-height:1.55;">
                        @if ($consent?->granted)
                            DPA bisa melihat hasilmu sejak {{ $consent->changed_at->translatedFormat('j M Y, H:i') }}. Kamu bisa mencabutnya kapan saja.
                        @elseif ($consent)
                            Izin dicabut {{ $consent->changed_at->translatedFormat('j M Y, H:i') }}. DPA tidak bisa membuka datamu.
                        @else
                            DPA belum bisa membuka datamu. Berikan izin kalau kamu ingin didampingi.
                        @endif
                    </p>
                    <button type="submit" class="btn {{ $consent?->granted ? 'btn-quiet' : 'btn-primary' }} btn-sm" style="border-radius:9999px !important;">{{ $consent?->granted ? 'Cabut izin' : 'Berikan izin' }}</button>
                </form>

                @if ($dpa->email)
                    <div style="margin-top:0.9rem;">
                        <a href="mailto:{{ $dpa->email }}?subject={{ rawurlencode('Konsultasi Bimbingan Akademik - '.$user->name.' ('.$user->username.')') }}"
                           class="btn btn-quiet btn-sm" style="border-radius:9999px !important;font-size:12px;padding:0.4rem 0.9rem;">
                            <svg width="14" height="14" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2.5" y="4.5" width="15" height="11" rx="2"/><path d="M3.5 6l6.5 4.5L16.5 6"/></svg>
                            <span>Hubungi via Email</span>
                        </a>
                    </div>
                @endif
            </div>

            <div class="priv-info-grid text-xs text-ink-2">
                <div>
                    <p class="font-semibold text-ink" style="margin:0;">Terlihat oleh DPA setelah diizinkan</p>
                    <p style="margin:0.4rem 0 0;line-height:1.65;">Nama, NIM, skor risiko, faktor utama, serta progres 20 SKS pengayaan &amp; bukti 4 syarat SKPI.</p>
                </div>
                <div>
                    <p class="font-semibold text-ink" style="margin:0;">Privasi terjaga</p>
                    <p style="margin:0.4rem 0 0;line-height:1.65;">File impor KHS tidak disimpan; bukti SKPI disimpan privat dan setiap akses tercatat di <a href="{{ route('mhs.catatan') }}" class="font-medium text-accent hover:underline">Catatan akses</a>.</p>
                </div>
            </div>

            @php $guidanceNotes = $guidanceNotes ?? collect(); @endphp
            <div style="margin-top:1.45rem;padding-top:1.3rem;border-top:1px solid var(--line);">
                <div style="display:flex;align-items:baseline;justify-content:space-between;gap:0.5rem;">
                    <h3 class="text-sm font-semibold text-ink" style="margin:0;">Catatan Bimbingan Terbaru dari DPA</h3>
                    <span class="mono text-xs text-ink-3">{{ $guidanceNotes->count() }} terbaru</span>
                </div>
                @if ($guidanceNotes->isEmpty())
                    <p class="text-xs text-ink-3" style="margin:0.65rem 0 0;">Belum ada catatan bimbingan yang dicatat oleh DPA.</p>
                @else
                    <ul style="list-style:none;margin:0.85rem 0 0;padding:0;display:flex;flex-direction:column;">
                        @foreach ($guidanceNotes as $gn)
                            <li style="padding:0.9rem 0;{{ ! $loop->last ? 'border-bottom:1px solid var(--line);' : 'padding-bottom:0.25rem;' }}">
                                <div style="display:flex;flex-wrap:wrap;align-items:baseline;justify-content:space-between;gap:0.35rem 0.75rem;">
                                    <span class="text-sm font-semibold text-ink">{{ $gn->topic }}</span>
                                    <span class="mono text-xs text-ink-3">
                                        {{ $gn->guidance_date?->translatedFormat('j M Y') }} &middot; {{ $gn->followUpLabel() }}
                                    </span>
                                </div>
                                <p class="text-xs text-ink-2" style="margin:0.4rem 0 0;line-height:1.6;">{{ $gn->follow_up_action }}</p>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        @endif

        <p class="text-xs text-ink-3" style="margin:1.35rem 0 0;padding-top:1rem;border-top:1px solid var(--line);line-height:1.6;">
            NIM disamarkan (HMAC-SHA256) &middot; AI eksternal hanya dengan izinmu &middot; File impor KHS tidak disimpan &middot; Bukti SKPI tersimpan privat
        </p>
    </section>

    <div class="lg:col-span-5" style="display:flex;flex-direction:column;gap:1.5rem;">
    <section class="bg-surface" style="padding:1.55rem 1.65rem;" aria-labelledby="izin-ai">
        <div style="display:flex;align-items:baseline;justify-content:space-between;gap:0.75rem;">
            <h2 id="izin-ai" class="text-base font-semibold text-ink" style="margin:0;">Analisis AI eksternal</h2>
            <span class="mono" style="font-size:12px;font-weight:700;color:{{ $settings->allow_external_ai ? 'var(--ok)' : 'var(--ink-3)' }};flex-shrink:0;">{{ $settings->allow_external_ai ? 'Diizinkan' : 'Tidak dipakai' }}</span>
        </div>
        <p class="text-xs text-ink-2" style="margin:0.55rem 0 0;line-height:1.65;">
            Kalau diizinkan, ringkasan angka semester terbarumu (IPS, IPK, kehadiran, komponen nilai) dan pertanyaanmu ke asisten dikirim ke layanan AI di luar server aplikasi. Nama dan NIM tidak ikut dikirim.
            Kalau tidak, risikomu dihitung dengan rumus di server ini dan asisten menjawab dengan aturan bawaan.
        </p>
        <form method="POST" action="{{ route('mhs.privasi.ai') }}" style="margin-top:0.95rem;">
            @csrf
            <input type="hidden" name="allowed" value="{{ $settings->allow_external_ai ? 0 : 1 }}">
            <button type="submit" class="btn btn-quiet btn-sm" style="border-radius:9999px !important;">{{ $settings->allow_external_ai ? 'Cabut izin AI eksternal' : 'Izinkan AI eksternal' }}</button>
        </form>
    </section>

    <section class="bg-surface" style="padding:1.55rem 1.65rem;" aria-labelledby="pengingat">
        <h2 id="pengingat" class="text-base font-semibold text-ink" style="margin:0;">Pengingat risiko</h2>
        <p class="text-xs text-ink-3" style="margin:0.35rem 0 0;line-height:1.55;">Atur bagaimana sistem mengingatkan perubahan skor risiko atau kehadiran di bawah 75%.</p>

        <form method="POST" action="{{ route('mhs.privasi.pengingat') }}" class="priv-remind-form">
            @csrf
            <label class="priv-check-row text-sm">
                <input type="checkbox" name="remind_in_app" value="1" class="size-4 accent-[var(--accent)]" @checked(old('remind_in_app', $settings->remind_in_app))>
                <span>Notifikasi di aplikasi</span>
            </label>
            <label class="priv-check-row text-sm">
                <input type="checkbox" name="remind_email" value="1" class="size-4 accent-[var(--accent)]" @checked(old('remind_email', $settings->remind_email))>
                <span>Kirim ke email saat risiko Sedang/Tinggi</span>
            </label>
            <div style="margin-top:0.2rem;">
                <label for="email" class="label" style="margin-bottom:0.45rem;">Email penerima pengingat</label>
                <input id="email" name="email" type="email" autocomplete="email" class="input" placeholder="nama@uhamka.ac.id" value="{{ old('email', $user->email) }}">
                @error('email')<p class="field-error" role="alert">{{ $message }}</p>@enderror
            </div>
            <div style="margin-top:0.25rem;">
                <button type="submit" class="btn btn-primary w-full" style="border-radius:9999px !important;min-height:46px;font-weight:600;">Simpan preferensi</button>
            </div>
        </form>
    </section>
    </div>
</div>
@endsection
