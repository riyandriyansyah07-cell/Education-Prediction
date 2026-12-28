@extends('layouts.base')

@section('title', 'Daftar Mandiri')

@section('body')
<style>
    .rg-shell {
        min-height: 100vh;
        display: grid;
        grid-template-columns: minmax(0, 1fr);
        background: var(--surface);
    }
    @media (min-width: 980px) {
        .rg-shell {
            grid-template-columns: minmax(0, 500px) minmax(0, 1fr);
        }
    }
    .rg-left {
        display: flex;
        flex-direction: column;
        justify-content: space-between;
        padding: 1.75rem clamp(1.35rem, 4vw, 3rem);
        background: var(--surface);
    }
    .rg-top {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 1rem;
    }
    .rg-brand {
        display: inline-flex;
        align-items: center;
        gap: 0.65rem;
        text-decoration: none;
        color: var(--ink);
        font-weight: 700;
        font-size: 0.95rem;
        letter-spacing: -0.015em;
    }
    .rg-form-wrap {
        width: 100%;
        max-width: 410px;
        margin: 1.75rem auto;
    }
    .rg-title {
        font-size: clamp(1.65rem, 3vw, 2rem);
        font-weight: 750;
        letter-spacing: -0.03em;
        line-height: 1.15;
        color: var(--ink);
    }
    .rg-sub {
        margin-top: 0.5rem;
        font-size: 0.88rem;
        color: var(--ink-2);
        line-height: 1.55;
    }
    .rg-row-2 {
        display: grid;
        gap: 0.9rem;
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
    @media (max-width: 520px) {
        .rg-row-2 { grid-template-columns: 1fr; }
    }
    .rg-submit {
        width: 100%;
        min-height: 46px;
        padding: 0.55rem 0.6rem 0.55rem 1.25rem;
        border-radius: 9999px;
        background: var(--ink);
        color: var(--surface);
        font-size: 0.92rem;
        font-weight: 600;
        border: 1px solid var(--ink);
        display: inline-flex;
        align-items: center;
        justify-content: space-between;
        cursor: pointer;
        transition: opacity 140ms ease;
    }
    .rg-submit:hover { opacity: 0.9; }
    .rg-submit-circle {
        width: 32px;
        height: 32px;
        border-radius: 9999px;
        background: var(--surface);
        color: var(--ink);
        display: inline-flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
    }
    .rg-right-wrap {
        display: none;
        padding: 1.25rem;
        background: var(--surface);
    }
    @media (min-width: 980px) {
        .rg-right-wrap { display: flex; }
    }
    .rg-right {
        flex: 1;
        border-radius: 24px;
        background: var(--bg);
        border: 1px solid var(--line);
        padding: 3rem;
        display: flex;
        flex-direction: column;
        justify-content: center;
    }
    .rg-right-inner { max-width: 480px; margin: 0 auto; width: 100%; }
    .rg-foot {
        display: flex;
        align-items: center;
        justify-content: space-between;
        font-size: 11.5px;
        color: var(--ink-3);
        padding-top: 1rem;
        border-top: 1px solid var(--line);
    }
</style>

<div class="rg-shell">
    <div class="rg-left">
        <div class="rg-top">
            <a href="{{ route('landing') }}" class="rg-brand">
                <x-brand-logo :size="32" />
                <span>Peringatan Dini</span>
            </a>
            <div style="display:flex;align-items:center;gap:0.6rem;">
                <a href="{{ route('login') }}" class="text-xs font-medium text-ink-2 hover:underline">&larr; Masuk</a>
                <button type="button" class="btn btn-quiet btn-sm" data-theme-toggle aria-label="Ganti tema" style="min-height:34px;padding:0.3rem 0.55rem;">
                    <x-icon name="sun" class="hidden dark:block" /><x-icon name="moon" class="dark:hidden" />
                </button>
            </div>
        </div>

        <div class="rg-form-wrap">
            <h1 class="rg-title">Daftar mandiri mahasiswa</h1>
            <p class="rg-sub">Isi data singkat dan buat kata sandimu sendiri. Setelah disetujui Admin Sekretariat, kamu bisa langsung masuk.</p>

            @include('partials.flash')

            <form method="POST" action="{{ route('register.store') }}" style="margin-top:1.35rem;display:flex;flex-direction:column;gap:0.95rem;" novalidate>
                @csrf

                <div>
                    <label for="name" class="label">Nama lengkap</label>
                    <input id="name" name="name" type="text" autocomplete="name" required autofocus
                           value="{{ old('name') }}" placeholder="Contoh: Riyan Adriyansyah" class="input">
                    @error('name')<p class="field-error" role="alert">{{ $message }}</p>@enderror
                </div>

                <div class="rg-row-2">
                    <div>
                        <label for="username" class="label">NIM</label>
                        <input id="username" name="username" type="text" inputmode="numeric" autocomplete="username" required
                               value="{{ old('username') }}" placeholder="2303045009" class="input mono">
                        @error('username')<p class="field-error" role="alert">{{ $message }}</p>@enderror
                    </div>

                    <div>
                        <label for="program_studi" class="label">Program Studi</label>
                        <select id="program_studi" name="program_studi" class="input" required>
                            <option value="">Pilih prodi</option>
                            @foreach ($programs as $prog)
                                <option value="{{ $prog }}" @selected(old('program_studi') === $prog)>{{ $prog }}</option>
                            @endforeach
                        </select>
                        @error('program_studi')<p class="field-error" role="alert">{{ $message }}</p>@enderror
                    </div>
                </div>

                <div>
                    <label for="email" class="label">Email aktif</label>
                    <input id="email" name="email" type="email" autocomplete="email" required
                           value="{{ old('email') }}" placeholder="nama@uhamka.ac.id" class="input">
                    @error('email')<p class="field-error" role="alert">{{ $message }}</p>@enderror
                </div>

                <div class="rg-row-2">
                    <div>
                        <label for="password" class="label">Kata sandi</label>
                        <input id="password" name="password" type="password" autocomplete="new-password" required minlength="8"
                               placeholder="Minimal 8 karakter" class="input">
                        @error('password')<p class="field-error" role="alert">{{ $message }}</p>@enderror
                    </div>

                    <div>
                        <label for="password_confirmation" class="label">Ulangi kata sandi</label>
                        <input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" required minlength="8"
                               placeholder="Ketik ulang sandi" class="input">
                    </div>
                </div>

                <p class="text-xs text-ink-2" style="margin:0.35rem 0 0;line-height:1.55;">Dengan mendaftar, kamu setuju angka akademikmu dinilai AI Gemini tanpa nama dan NIM.</p>

                <button type="submit" class="rg-submit">
                    <span>Daftar &amp; Ajukan Aktivasi</span>
                    <span class="rg-submit-circle" aria-hidden="true">
                        <svg width="14" height="14" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 14L14 6M8 6h6v6"/></svg>
                    </span>
                </button>
            </form>

            <p class="text-xs text-ink-2" style="margin-top:1.15rem;">
                Sudah punya akun?
                <a href="{{ route('login') }}" class="font-semibold text-ink hover:underline">Masuk di sini</a>
                &middot;
                <a href="{{ route('tiket.form') }}" class="text-ink-3 hover:underline">Lupa sandi / Bantuan</a>
            </p>
        </div>

        <div class="rg-foot">
            <span>Cegah Sebelum Terlambat &middot; FTII UHAMKA</span>
            <span>Privasi Zero-PII</span>
        </div>
    </div>

    <div class="rg-right-wrap">
        <div class="rg-right">
            <div class="rg-right-inner">
                <p class="text-xs font-semibold text-accent">Pendaftaran Mahasiswa FTII UHAMKA</p>
                <h2 class="mt-2 text-3xl font-semibold tracking-tight text-ink" style="line-height:1.18;">Pantau risiko semestermu sejak awal.</h2>
                <p class="mt-3 text-sm text-ink-2" style="line-height:1.6;">
                    Akunmu aktif setelah disetujui Admin Sekretariat, dan pemberitahuannya dikirim ke emailmu. Setelah itu kamu bisa memasukkan nilai mata kuliah atau mengimpor KHS/KRS, menghitung target UAS minimal, dan memantau progres 20 SKS Pengayaan serta 4 syarat SKPI.
                </p>

                <div style="margin-top:1.75rem;display:flex;flex-direction:column;gap:0.9rem;">
                    <div style="padding:0.95rem 1.1rem;border-radius:14px;border:1px solid var(--line);background:var(--surface);">
                        <p class="text-xs font-semibold text-ink">1. Identitas aman (Zero-PII)</p>
                        <p class="mt-0.5 text-xs text-ink-2">NIM disamarkan dengan HMAC-SHA256 saat analisis risiko berlangsung.</p>
                    </div>
                    <div style="padding:0.95rem 1.1rem;border-radius:14px;border:1px solid var(--line);background:var(--surface);">
                        <p class="text-xs font-semibold text-ink">2. Login fleksibel dengan NIM atau Email</p>
                        <p class="mt-0.5 text-xs text-ink-2">Kamu bebas masuk kembali menggunakan NIM maupun alamat email aktifmu.</p>
                    </div>
                    <div style="padding:0.95rem 1.1rem;border-radius:14px;border:1px solid var(--line);background:var(--surface);">
                        <p class="text-xs font-semibold text-ink">3. Akun DPA &amp; Reset Sandi tetap terverifikasi</p>
                        <p class="mt-0.5 text-xs text-ink-2">Pendaftaran mandiri khusus untuk mahasiswa; akun dosen/DPA tetap melalui verifikasi Sekretariat.</p>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
