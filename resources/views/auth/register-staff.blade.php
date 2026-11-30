@extends('layouts.base')

@section('title', 'Pendaftaran Khusus Dosen & Validator')

@section('body')
<style>
    .st-shell {
        min-height: 100vh;
        display: flex;
        flex-direction: column;
        justify-content: space-between;
        padding: 1.75rem clamp(1.25rem, 4vw, 2.5rem);
        background: var(--bg);
    }
    .st-top, .st-foot {
        max-width: 520px;
        width: 100%;
        margin: 0 auto;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 1rem;
    }
    .st-foot {
        font-size: 11.5px;
        color: var(--ink-3);
        padding-top: 1rem;
    }
    .st-card {
        max-width: 520px;
        width: 100%;
        margin: 1.75rem auto;
        padding: 2rem;
        border-radius: 20px;
        border: 1px solid var(--line);
        background: var(--surface);
        box-shadow: var(--shadow-card);
    }
    .st-row-2 {
        display: grid;
        gap: 0.9rem;
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
    @media (max-width: 520px) {
        .st-card { padding: 1.35rem; }
        .st-row-2 { grid-template-columns: 1fr; }
    }
    .st-submit {
        width: 100%;
        min-height: 46px;
        padding: 0.6rem 1.25rem;
        border-radius: 9999px;
        background: var(--ink);
        color: var(--surface);
        font-size: 0.92rem;
        font-weight: 600;
        border: 1px solid var(--ink);
        cursor: pointer;
        transition: opacity 140ms ease;
    }
    .st-submit:hover { opacity: 0.9; }
</style>

<div class="st-shell">
    <div class="st-top">
        <a href="{{ route('landing') }}" style="display:inline-flex;align-items:center;gap:0.6rem;text-decoration:none;color:var(--ink);font-weight:700;font-size:0.95rem;">
            <x-brand-logo :size="30" />
            <span>Peringatan Dini</span>
        </a>
        <a href="{{ route('login') }}" class="text-xs font-medium text-ink-2 hover:underline">&larr; Halaman Masuk</a>
    </div>

    <div class="st-card">
        <p class="text-xs font-semibold text-accent">Undangan Internal Staf FTII UHAMKA</p>
        <h1 class="mt-1 text-2xl font-semibold tracking-tight text-ink">Daftar Akun DPA / Validator</h1>
        <p class="mt-1.5 text-sm text-ink-2" style="line-height:1.55;">
            Khusus dosen pembimbing akademik dan validator. Akun akan aktif setelah diverifikasi oleh Admin Sekretariat.
        </p>

        @include('partials.flash')

        <form method="POST" action="{{ route('register.staff.store') }}" style="margin-top:1.35rem;display:flex;flex-direction:column;gap:0.95rem;" novalidate>
            @csrf

            <div>
                <label for="name" class="label">Nama lengkap &amp; gelar</label>
                <input id="name" name="name" type="text" autocomplete="name" required autofocus
                       value="{{ old('name') }}" placeholder="Contoh: Erizal, S.Kom., M.Kom." class="input">
                @error('name')<p class="field-error" role="alert">{{ $message }}</p>@enderror
            </div>

            <div class="st-row-2">
                <div>
                    <label for="username" class="label">NIDN / ID Pegawai</label>
                    <input id="username" name="username" type="text" autocomplete="username" required
                           value="{{ old('username') }}" placeholder="Contoh: 0312048501" class="input mono">
                    @error('username')<p class="field-error" role="alert">{{ $message }}</p>@enderror
                </div>

                <div>
                    <label for="role" class="label">Peran akun</label>
                    <select id="role" name="role" class="input" required>
                        <option value="dpa" @selected(old('role', 'dpa') === 'dpa')>Dosen Pembimbing (DPA)</option>
                        <option value="validator" @selected(old('role') === 'validator')>Validator AI</option>
                    </select>
                    @error('role')<p class="field-error" role="alert">{{ $message }}</p>@enderror
                </div>
            </div>

            <div>
                <label for="email" class="label">Email aktif</label>
                <input id="email" name="email" type="email" autocomplete="email" required
                       value="{{ old('email') }}" placeholder="nama@uhamka.ac.id" class="input">
                @error('email')<p class="field-error" role="alert">{{ $message }}</p>@enderror
            </div>

            <div class="st-row-2">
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

            <div>
                <label for="invite_code" class="label">Kode akses staf</label>
                <input id="invite_code" name="invite_code" type="text" autocomplete="off" required
                       value="{{ old('invite_code') }}" placeholder="Masukkan kode undangan dari Sekretariat" class="input mono">
                @error('invite_code')<p class="field-error" role="alert">{{ $message }}</p>@enderror
            </div>

            <button type="submit" class="st-submit" style="margin-top:0.3rem;">Daftar &amp; Ajukan Aktivasi</button>
        </form>
    </div>

    <div class="st-foot">
        <span>Cegah Sebelum Terlambat &middot; FTII UHAMKA</span>
        <span>Halaman Khusus Staf</span>
    </div>
</div>
@endsection
