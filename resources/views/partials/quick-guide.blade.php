{{-- Panduan singkat per peran. Tampil sampai ditutup, dan bisa dibuka lagi dari bagian bawah halaman. --}}
@php
    $guide = match (true) {
        $user->isStudent() => [
            ['mhs.impor', 'Impor data', 'Unggah KHS berbentuk CSV, XLSX, atau PDF. Skor langsung dihitung.'],
            ['mhs.ringkasan', 'Ringkasan risiko', 'Baca skor, penyebabnya, dan nilai UAS minimal tiap mata kuliah.'],
            ['mhs.privasi', 'Privasi & izin', 'Lihat DPA-mu, pilih izin AI eksternal, dan nyalakan pengingat.'],
            ['mhs.pengayaan', 'Pengayaan & SKPI', 'Catat 20 SKS pengayaan dan unggah 4 bukti SKPI.'],
        ],
        $user->isDpa() => [
            ['dpa.bimbingan', 'Mahasiswa bimbingan', 'Klik Prioritas Dihubungi untuk melihat siapa yang perlu dibantu dulu.'],
            ['dpa.bimbingan', 'Detail', 'Klik Detail pada satu mahasiswa untuk melihat penyebab dan target UAS.'],
            ['dpa.riwayat', 'Riwayat bimbingan', 'Catat hasil bimbingan di halaman detail, lalu lihat semuanya di sini.'],
        ],
        $user->isValidator() => [
            ['validator.audit', 'Audit & Validasi AI', 'Bandingkan skor yang tampil dengan skor rumus.'],
            ['validator.audit', 'Keputusan', 'Pilih Sesuai atau Perlu Koreksi, lalu simpan.'],
            ['validator.audit', 'Laporan', 'Unduh laporan setelah semua hasil diperiksa.'],
        ],
        default => [
            ['admin.tiket', 'Tiket pengajuan akun', 'Setujui pendaftaran dan permintaan reset kata sandi.'],
            ['admin.akun', 'Akun dan peran', 'Tambah akun dan tentukan DPA tiap mahasiswa.'],
            ['admin.skpi', 'Verifikasi SKPI', 'Periksa bukti yang diunggah mahasiswa.'],
            ['admin.dasbor', 'Dasbor ringkasan', 'Pantau sebaran risiko, lalu unduh rekapnya.'],
        ],
    };
@endphp
<section class="no-print mb-6 rounded-xl border border-line bg-surface p-5" aria-labelledby="panduan-singkat">
    <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:0.75rem;">
        <h2 id="panduan-singkat" class="text-sm font-semibold text-ink" style="margin:0;">Mulai dari sini, {{ $user->name }}</h2>
        <form method="POST" action="{{ route('onboarding.dismiss') }}">
            @csrf
            <button type="submit" class="btn btn-quiet btn-sm" style="white-space:nowrap;">Mengerti, sembunyikan</button>
        </form>
    </div>
    <ol style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:1rem;margin:1rem 0 0;padding:0;list-style:none;">
        @foreach ($guide as $i => [$route, $label, $text])
            <li style="display:flex;gap:0.65rem;min-width:0;">
                <span class="mono" aria-hidden="true" style="flex-shrink:0;width:24px;height:24px;border-radius:9999px;background:var(--accent);color:var(--accent-ink);font-size:12px;font-weight:700;display:inline-flex;align-items:center;justify-content:center;">{{ $i + 1 }}</span>
                <span style="min-width:0;">
                    <a href="{{ route($route) }}" class="text-sm font-semibold text-ink underline" style="text-underline-offset:3px;">{{ $label }}</a>
                    <span class="mt-1 block text-xs text-ink-2" style="line-height:1.55;">{{ $text }}</span>
                </span>
            </li>
        @endforeach
    </ol>
</section>
