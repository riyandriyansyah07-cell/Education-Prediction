<?php

namespace App\Support;

use App\Services\ModelService;
use Illuminate\Support\Collection;

/** Jawaban chatbot DPA berbasis kata kunci dan data sistem, dipakai saat LLM tidak aktif atau gagal. */
final class DpaRuleAnswer
{
    private const LIST_LIMIT = 10;

    /**
     * @param  Collection<int,array<string,mixed>>  $rows  hasil DpaChatbot::rows(), urut risiko tertinggi
     * @param  Collection<int,array<string,mixed>>  $mentioned  mahasiswa yang disebut pada pesan
     * @param  Collection<int,array<string,mixed>>  $focus  mahasiswa yang disebut, halamannya dibuka, atau terakhir dibahas
     */
    public static function answer(string $message, Collection $rows, Collection $mentioned, Collection $focus, bool $ambiguous): string
    {
        $q = mb_strtolower($message);
        $has = fn (string $pattern): bool => (bool) preg_match('/'.$pattern.'/u', $q);

        if ($has('(cara|bagaimana|gimana).*\bhitung|dihitung|\brumus|\bbobot|\bambang')) {
            return ChatRuleAnswer::formula(array_map(
                fn (float $t) => Fmt::num($t, 1),
                ModelService::thresholdsOf($rows->first()['latest']?->modelVersion ?? null)
            ));
        }
        if ($rows->isEmpty()) {
            return 'Belum ada mahasiswa bimbingan aktif yang ditetapkan untuk Anda. Hubungi admin sekretariat untuk penetapannya.';
        }
        if ($mentioned->isNotEmpty()) {
            return $mentioned->take(3)->map(fn (array $r) => self::student($r))->implode("\n\n");
        }
        if ($ambiguous) {
            return 'Ada lebih dari satu mahasiswa bimbingan dengan nama itu. Tulis nama lengkap atau NIM-nya.';
        }

        $asksList = $has('\bsiapa|\bmana\b|daftar|semua|berapa (orang|mahasiswa)|ringkas|rekap|rangkum');
        if (! $asksList && $focus->isNotEmpty()) {
            return $focus->map(fn (array $r) => self::student($r))->implode("\n\n");
        }

        return match (true) {
            $has('hadir|absen|presensi|\bbolos') => self::attendance($rows),
            $has('\bnaik|memburuk|meningkat|menurun|\bturun') => self::list(
                $rows->where('escalated', true),
                'Risikonya naik dibanding semester sebelumnya',
                fn (array $r) => "{$r['previous_level']} menjadi {$r['level']}, skor ".Fmt::num($r['latest']->score),
                'Tidak ada mahasiswa yang risikonya naik dibanding semester sebelumnya.'
            ),
            $has('belum.*(data|impor|isi|unggah)') => self::list(
                $rows->where('level', 'belum'),
                'Belum punya data akademik',
                fn (array $r) => $r['follow_up'],
                'Semua mahasiswa bimbingan sudah punya data akademik.'
            ),
            $has('tugas akhir|skripsi|sidang|proposal') => self::list(
                $rows->filter(fn (array $r) => ($r['latest']?->semester ?? 0) >= 7),
                'Tugas akhir mahasiswa semester 7 ke atas',
                fn (array $r) => self::thesisLabel($r['setting']?->thesis_status).', bimbingan terakhir '.self::lastGuidance($r),
                'Belum ada mahasiswa bimbingan di semester 7 ke atas.'
            ),
            $has('skpi|pengayaan|pkm|toefl|baps') => self::list(
                $rows->filter(fn (array $r) => ($r['latest']?->semester ?? 0) >= 5)->sortBy(fn (array $r) => $r['progress']['skpi']['completed']),
                'Progres SKPI mahasiswa semester 5 ke atas, dari yang paling sedikit',
                fn (array $r) => "SKPI {$r['progress']['skpi']['completed']} dari 4, pengayaan {$r['progress']['converted_sks']} dari {$r['progress']['target_sks']} SKS",
                'Belum ada mahasiswa bimbingan di semester 5 ke atas.'
            ),
            $has('ringkas|rekap|rangkum|kondisi|berapa') => self::summary($rows),
            $has('risiko|resiko|tinggi|prioritas|hubungi|temui|panggil|dulu|perlu|bimbing') => self::priority($rows),
            default => self::menu(),
        };
    }

    public static function thesisLabel(?string $status): string
    {
        return match ($status) {
            'belum_mulai' => 'Belum mulai',
            'proposal' => 'Proposal',
            'pengerjaan' => 'Pengerjaan',
            'sidang_terjadwal' => 'Sidang terjadwal / selesai',
            default => 'Belum diisi',
        };
    }

    private static function student(array $r): string
    {
        $name = "{$r['student']->name} ({$r['student']->username})";
        $latest = $r['latest'];
        if (! $latest) {
            return "{$name}: belum mengimpor data akademik, jadi belum ada hasil risiko. Tindak lanjut: {$r['follow_up']}.";
        }

        $lines = [
            "{$name}, semester {$latest->semester}: risiko ".ucfirst($r['level']).', skor '.Fmt::num($latest->score).' dari 10'
                .($r['escalated'] ? ", naik dari {$r['previous_level']}" : '').'.',
            '- IPS '.Fmt::num($latest->features['ips'] ?? 0).', IPK '.Fmt::num($latest->features['ipk'] ?? 0),
        ];
        foreach (array_slice($latest->factors ?? [], 0, 3) as $f) {
            $lines[] = "- {$f['label']}: {$f['detail']}";
        }
        if ($r['low_attendance']->isNotEmpty()) {
            $lines[] = '- Hadir di bawah 75%: '.self::courses($r);
        }
        $lines[] = "- Tindak lanjut: {$r['follow_up']}, bimbingan terakhir ".self::lastGuidance($r);

        return implode("\n", $lines);
    }

    private static function priority(Collection $rows): string
    {
        return self::list(
            $rows->where('is_priority', true),
            'Perlu dihubungi lebih dulu (risiko tinggi atau sedang dan belum dihubungi)',
            fn (array $r) => ucfirst($r['level']).', skor '.Fmt::num($r['latest']->score)
                .($r['escalated'] ? ', risiko naik' : '')
                .(isset($r['latest']->factors[0]) ? ", {$r['latest']->factors[0]['label']}" : ''),
            'Tidak ada mahasiswa berisiko tinggi atau sedang yang belum dihubungi.'
        );
    }

    private static function attendance(Collection $rows): string
    {
        return self::list(
            $rows->filter(fn (array $r) => $r['low_attendance']->isNotEmpty()),
            'Punya mata kuliah dengan kehadiran di bawah 75%',
            fn (array $r) => self::courses($r),
            'Tidak ada mahasiswa bimbingan dengan kehadiran di bawah 75%.'
        );
    }

    private static function summary(Collection $rows): string
    {
        $level = $rows->countBy('level');

        return "Anda membimbing {$rows->count()} mahasiswa aktif:\n"
            .'- Risiko tinggi: '.($level['tinggi'] ?? 0)."\n"
            .'- Risiko sedang: '.($level['sedang'] ?? 0)."\n"
            .'- Risiko rendah: '.($level['rendah'] ?? 0)."\n"
            .'- Belum ada data: '.($level['belum'] ?? 0)."\n\n"
            ."{$rows->where('is_priority', true)->count()} mahasiswa berisiko tinggi atau sedang belum dihubungi, dan risiko {$rows->where('escalated', true)->count()} mahasiswa naik dibanding semester sebelumnya.";
    }

    private static function list(Collection $rows, string $title, callable $describe, string $empty): string
    {
        if ($rows->isEmpty()) {
            return $empty;
        }
        $rest = $rows->count() - self::LIST_LIMIT;

        return "{$title}:\n"
            .$rows->take(self::LIST_LIMIT)->map(fn (array $r) => "- {$r['student']->name}: ".$describe($r))->implode("\n")
            .($rest > 0 ? "\n\nMasih ada {$rest} mahasiswa lain. Lihat semuanya di menu Mahasiswa bimbingan." : '');
    }

    private static function courses(array $r): string
    {
        return $r['low_attendance']->map(fn ($c) => "{$c->course_name} (".Fmt::num($c->attendance, 1).'%)')->implode(', ');
    }

    private static function lastGuidance(array $r): string
    {
        return $r['setting']?->last_guidance_at?->translatedFormat('j M Y') ?? 'belum tercatat';
    }

    private static function menu(): string
    {
        return "Saya belum menangkap pertanyaannya. Saya bisa membantu soal:\n- Siapa yang perlu dihubungi dulu\n- Mahasiswa yang risikonya naik atau kehadirannya kurang\n- Penyebab risiko satu mahasiswa (sebutkan nama atau NIM)\n- Progres SKPI dan tugas akhir\n- Ringkasan bimbingan dan cara risiko dihitung";
    }
}
