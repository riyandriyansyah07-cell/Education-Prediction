<?php

namespace App\Support;

use App\Models\AcademicRecord;
use App\Services\AcademicChatbot;
use Illuminate\Support\Collection;

/**
 * Jawaban chatbot berbasis kata kunci dan data sistem, dipakai saat LLM tidak aktif atau gagal.
 * Semua angka diambil langsung dari hasil perhitungan yang juga tampil di Ringkasan risiko.
 */
final class ChatRuleAnswer
{
    private const NO_DATA = 'Belum ada data akademik di akunmu, jadi aku belum bisa membaca kondisimu. Buka menu Impor data untuk mengunggah KHS (PDF, XLSX, atau CSV), atau tambahkan mata kuliah langsung di Ringkasan risiko.';

    /** @param array<string,mixed> $data hasil AcademicChatbot::studentData() */
    public static function answer(string $message, array $data, ChatMasker $masker): string
    {
        $q = mb_strtolower($message);
        $has = fn (string $pattern): bool => (bool) preg_match('/'.$pattern.'/u', $q);

        if ($has('\b(impor|import|unggah|upload|templat|template)')) {
            return "Cara memasukkan data nilai:\n- Buka menu Impor data, lalu pilih berkas KHS resmi (PDF), XLSX, atau CSV.\n- Kalau belum punya berkas, tambahkan mata kuliah langsung di Ringkasan risiko.\n- Setelah tersimpan, risiko dihitung otomatis.";
        }
        if ($has('(cara|bagaimana|gimana).*\bhitung|dihitung|\brumus|\bbobot|\bambang')) {
            return self::formula($data['thresholds']);
        }
        if ($has('\bskpi|\bpkm|\btoefl|\bbaps|sertifikat|pengayaan')) {
            return self::enrichment($data['progress']);
        }
        if ($has('privasi|rahasia|siapa.*(lihat|baca|buka)')) {
            return 'Hasil risikomu bisa dilihat kamu dan DPA pembimbingmu. Setiap akses tercatat di menu Catatan akses. Percakapan di chat ini hanya bisa dibuka dari akunmu dan bisa kamu hapus kapan saja lewat tombol hapus di atas.';
        }

        $asksUas = $has('\buas|target|minimal|\blulus');
        $asksAttendance = $has('hadir|absen|presensi|\bbolos');
        $asksRisk = $has('risiko|resiko|kenapa|mengapa|faktor|penyebab|\bskor');
        $asksAction = $has('saran|langkah|sebaiknya|harus|perbaik|naikin|menaikkan|meningkat|strategi|fokus|prioritas|\btips?\b');
        $asksGpa = $has('\bip[ks]\b|indeks prestasi');
        $courses = self::mentionedCourses($message, $data['current'], $masker);

        if (! ($asksUas || $asksAttendance || $asksRisk || $asksAction || $asksGpa || $courses->isNotEmpty())) {
            return $has('\bdpa\b|dosen|bimbingan|konsultasi') ? self::advisor($data['dpa_name']) : self::menu();
        }
        if (! $data['latest']) {
            return self::NO_DATA;
        }
        if ($courses->isNotEmpty() && ! $asksAttendance) {
            return $courses->map(fn (AcademicRecord $r) => self::courseDetail($r))->implode("\n\n");
        }

        return match (true) {
            $asksAttendance => self::attendance($courses->isNotEmpty() ? $courses : $data['current']),
            $asksUas => self::uasTargets($data['current']),
            $asksAction && ! $has('kenapa|mengapa|faktor|penyebab') => self::actions($data),
            $asksRisk => self::risk($data),
            default => self::gpa($data),
        };
    }

    /** @param array{sedang:string,tinggi:string} $thresholds */
    public static function formula(array $thresholds): string
    {
        return "Nilai mata kuliah: UAS 40%, UTS 30%, Tugas 20%, Keaktifan/Kehadiran 10%.\n\nSkor risiko 0-10: 75% dari semester berjalan dan 25% dari riwayat, ditambah pemantauan tugas akhir (semester 7+) serta SKS Pengayaan dan PKM (semester 5+).\n- Rendah: di bawah {$thresholds['sedang']}\n- Sedang: mulai {$thresholds['sedang']}\n- Tinggi: mulai {$thresholds['tinggi']}\n\nKehadiran di bawah 75% pada mata kuliah kelas membuat risiko minimal Sedang.";
    }

    /** @return Collection<int,AcademicRecord> */
    private static function mentionedCourses(string $message, Collection $current, ChatMasker $masker): Collection
    {
        $aliases = $masker->mentioned($message);

        return $current->filter(fn (AcademicRecord $r) => in_array($masker->alias($r->course_name), $aliases, true))->values();
    }

    private static function courseDetail(AcademicRecord $r): string
    {
        $score = fn (?float $v): string => $v === null ? 'belum diisi' : Fmt::num($v, 1);
        $lines = ["{$r->course_name} (semester {$r->semester}):", '- Kehadiran: '.Fmt::num($r->attendance, 1).'%'];

        if ($r->is_official_khs) {
            $lines[] = '- Nilai KHS: '.($r->grade_input ?? '-');
        } else {
            $lines[] = '- Tugas: '.$score($r->assignment_score).', UTS: '.$score($r->uts_score).', UAS: '.$score($r->uas_score);
            $lines[] = '- Nilai sementara: '.$score($r->projected_score);
        }
        if ($r->min_uas_for_c !== null) {
            $lines[] = '- UAS minimal: '.self::targets($r);
        }

        return implode("\n", $lines);
    }

    private static function targets(AcademicRecord $r): string
    {
        $parts = [];
        foreach (['C' => $r->min_uas_for_c, 'B' => $r->min_uas_for_b, 'A' => AcademicChatbot::minUasForA($r)] as $letter => $min) {
            $parts[] = $letter.' '.($min > 100 ? 'tidak terjangkau' : Fmt::num($min, 1));
        }

        return implode(', ', $parts);
    }

    private static function uasTargets(Collection $current): string
    {
        $pending = $current->filter(fn (AcademicRecord $r) => $r->min_uas_for_c !== null)->sortByDesc('min_uas_for_c');
        if ($pending->isEmpty()) {
            return 'Semua mata kuliah di semester terakhirmu sudah punya nilai UAS atau KHS, jadi tidak ada target UAS yang perlu dikejar.';
        }

        return "Nilai UAS minimal per mata kuliah, dari yang paling berat:\n"
            .$pending->map(fn (AcademicRecord $r) => "- {$r->course_name}: ".self::targets($r))->implode("\n")
            ."\n\nHitungan ini memakai komponen yang sudah kamu isi. Lengkapi UTS dan Tugas di Ringkasan risiko supaya lebih tepat.";
    }

    private static function attendance(Collection $courses): string
    {
        $low = $courses->filter(fn (AcademicRecord $r) => $r->attendance < RiskModel::MIN_ATTENDANCE_LIMIT && ! AcademicChatbot::isAttendanceExempt($r));
        $list = $courses->sortBy('attendance')
            ->map(fn (AcademicRecord $r) => "- {$r->course_name}: ".Fmt::num($r->attendance, 1).'%'.(AcademicChatbot::isAttendanceExempt($r) ? ' (bebas syarat hadir)' : ''))
            ->implode("\n");

        return "Kehadiranmu:\n{$list}\n\n".($low->isNotEmpty()
            ? 'Di bawah batas 75%: '.$low->pluck('course_name')->implode(', ').'. Segera hubungi dosen pengampu atau DPA untuk memastikan syarat ikut UAS.'
            : 'Semuanya memenuhi syarat minimal 75%.');
    }

    private static function risk(array $data): string
    {
        $r = $data['latest'];
        $head = "Risikomu di semester {$r->semester}: ".ucfirst($r->level).', skor '.Fmt::num($r->score).' dari 10. '.$r->completenessSummary().'.';
        $factors = array_slice($r->factors ?? [], 0, 3);

        return $factors === []
            ? $head."\n\nTidak ada faktor risiko yang menonjol."
            : $head."\n\nPenyebab utamanya:\n".implode("\n", array_map(fn (array $f) => "- {$f['label']}: {$f['detail']}", $factors));
    }

    private static function actions(array $data): string
    {
        return "Langkah yang disarankan dari hasil semester {$data['latest']->semester}:\n"
            .implode("\n", array_map(fn (string $s) => '- '.$s, $data['latest']->suggestions ?? []));
    }

    private static function gpa(array $data): string
    {
        $f = $data['latest']->features;
        $delta = (float) ($f['ips_delta'] ?? 0);

        return "IPS semester {$data['latest']->semester}: ".Fmt::num($f['ips'] ?? 0)
            .($data['latest']->is_projection ? ' (perkiraan, nilai akhir belum terbit)' : '')
            .'. IPK kumulatif: '.Fmt::num($f['ipk'] ?? 0).'.'
            .($delta === 0.0 ? '' : ' IPS '.($delta > 0 ? 'naik ' : 'turun ').Fmt::num(abs($delta)).' dari semester sebelumnya.');
    }

    private static function enrichment(array $p): string
    {
        $items = array_map(fn (array $i) => "- {$i['title']}: {$i['status_label']}", $p['skpi']['items']);

        return "SKS Pengayaan: {$p['converted_sks']} SKS terkonversi, {$p['ready_sks']} SKS siap rekognisi, {$p['in_progress_sks']} SKS dicicil, dari target {$p['target_sks']} SKS.\n{$p['status_message']}\n\n"
            ."Syarat SKPI ({$p['skpi']['completed']} dari 4 tuntas):\n".implode("\n", $items)
            ."\n\nPerbarui bukti dan statusnya di menu Pengayaan & SKPI.";
    }

    private static function advisor(?string $name): string
    {
        return $name
            ? "DPA kamu {$name}. Kontak dan catatan bimbingan terakhir ada di menu Privasi & pengingat."
            : 'DPA kamu belum ditetapkan. Hubungi sekretariat FTII supaya bisa segera dipasangkan.';
    }

    private static function menu(): string
    {
        return "Aku belum menangkap pertanyaanmu. Aku bisa bantu soal:\n- Penyebab risiko dan saran langkahnya\n- Nilai UAS minimal per mata kuliah\n- Kehadiran, IPS, dan IPK\n- SKS Pengayaan dan syarat SKPI\n- Cara impor data dan cara risiko dihitung";
    }
}
