<?php

namespace App\Services;

use App\Support\Fmt;
use App\Support\RiskModel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Layanan AI Utama (Gemini / DeepSeek):
 * 1. assessRisk(): Bertindak sebagai AI utama penentu parameter risiko (skor 0-10, level risiko,
 *    kalimat penyemangat adaptif, faktor penyebab beserta poin kontribusinya, dan saran tindak lanjut)
 *    menggunakan Structured JSON Output dengan temperature 0.0 serta guardrail aturan akademik UHAMKA.
 * 2. advise(): Menyusun saran tindak lanjut saja apabila perhitungan skor dilakukan oleh ml-service/aturan.
 * 3. chat(): Percakapan multi-giliran untuk asisten akademik (dipanggil lewat AcademicChatbot).
 *
 * Keamanan & Privasi: Tidak pernah mengirim NIM, nama mahasiswa, maupun nama mata kuliah ke API eksternal.
 */
class LlmAdvisor
{
    public const HEALTH_CACHE_KEY = 'llm:health';

    /** Jumlah mata kuliah terbanyak yang diringkas untuk AI. */
    private const MAX_COURSES = 12;

    /** @return array{status:string,model:string,consecutive_failures:int,last_success_at:?string,last_error_at:?string,last_error:?string} */
    public static function healthStatus(): array
    {
        $model = trim((string) config('services.llm.model', 'gemini-3.1-flash-lite')) ?: 'gemini-3.1-flash-lite';
        $cached = Cache::get(self::HEALTH_CACHE_KEY);

        if (! is_array($cached)) {
            return [
                'status' => 'ready',
                'model' => $model,
                'consecutive_failures' => 0,
                'last_success_at' => null,
                'last_error_at' => null,
                'last_error' => null,
            ];
        }

        return [
            'status' => (string) ($cached['status'] ?? 'ready'),
            'model' => (string) ($cached['model'] ?? $model),
            'consecutive_failures' => (int) ($cached['consecutive_failures'] ?? 0),
            'last_success_at' => $cached['last_success_at'] ?? null,
            'last_error_at' => $cached['last_error_at'] ?? null,
            'last_error' => $cached['last_error'] ?? null,
        ];
    }

    private static function recordHealth(bool $ok, string $model, ?string $error = null): void
    {
        $prev = Cache::get(self::HEALTH_CACHE_KEY);
        $prevFailures = is_array($prev) ? (int) ($prev['consecutive_failures'] ?? 0) : 0;

        $payload = $ok
            ? [
                'status' => 'healthy',
                'model' => $model,
                'consecutive_failures' => 0,
                'last_success_at' => now()->toIso8601String(),
                'last_error_at' => is_array($prev) ? ($prev['last_error_at'] ?? null) : null,
                'last_error' => null,
            ]
            : [
                'status' => 'degraded',
                'model' => $model,
                'consecutive_failures' => $prevFailures + 1,
                'last_success_at' => is_array($prev) ? ($prev['last_success_at'] ?? null) : null,
                'last_error_at' => now()->toIso8601String(),
                'last_error' => mb_substr(trim((string) $error), 0, 180),
            ];

        Cache::put(self::HEALTH_CACHE_KEY, $payload, now()->addDays(7));
    }
    /**
     * Evaluasi risiko utama oleh Gemini/DeepSeek menggunakan 10 variabel inti dan ringkasan proyeksi.
     *
     * @param  array<string,mixed>  $features
     * @param  list<array<string,mixed>>  $courseProjections
     * @return array{
     *   score:float,
     *   level:string,
     *   encouragement:string,
     *   factors:list<array{key:string,label:string,detail:string,points:float,share:float}>,
     *   suggestions:list<string>,
     *   llm_generated:bool
     * }|null
     */
    public function assessRisk(array $features, array $courseProjections = []): ?array
    {
        $provider = strtolower(trim((string) config('services.llm.provider', 'gemini')));
        $apiKey = trim((string) config('services.llm.api_key', ''));
        $timeout = max(3, min(30, (int) config('services.llm.timeout', 25)));
        $model = trim((string) config('services.llm.model', 'gemini-3.1-flash-lite')) ?: 'gemini-3.1-flash-lite';

        if ($provider === '' || $provider === 'none' || $apiKey === '') {
            return null;
        }

        $prompt = $this->buildAssessmentPrompt($features, $courseProjections);

        try {
            $rawJson = match ($provider) {
                'gemini' => $this->callGeminiJson($apiKey, $prompt, $timeout),
                'deepseek' => $this->callDeepSeekJson($apiKey, $prompt, $timeout),
                default => null,
            };

            if (! is_array($rawJson)) {
                self::recordHealth(false, $model, 'Respons JSON dari AI kosong atau terpotong.');

                return null;
            }

            self::recordHealth(true, $model);

            return $this->restoreCourseNames($this->validateAndApplyGuardrails($rawJson, $features), $courseProjections);
        } catch (Throwable $e) {
            self::recordHealth(false, $model, $e->getMessage());
            Log::warning("LlmAdvisor::assessRisk ({$provider}) gagal, beralih ke cadangan RiskModel: ".$e->getMessage());

            return null;
        }
    }

    /**
     * Hasilkan daftar saran tindak lanjut saja (dipakai ketika mode engine adalah ml-service atau rule).
     *
     * @param  array<string,mixed>  $features
     * @param  list<array{key:string,label:string,detail:string,points:float,share:float}>  $factors
     * @return array{suggestions:list<string>,llm_generated:bool}
     */
    public function advise(string $level, float $score, array $features, array $factors): array
    {
        $fallback = [
            'suggestions' => RiskModel::suggestions($level, $factors),
            'llm_generated' => false,
        ];

        $provider = strtolower(trim((string) config('services.llm.provider', '')));
        $apiKey = trim((string) config('services.llm.api_key', ''));
        $timeout = max(2, min(15, (int) config('services.llm.timeout', 10)));

        if ($provider === '' || $provider === 'none' || $apiKey === '') {
            return $fallback;
        }

        $prompt = $this->buildSanitizedPrompt($level, $score, $features, $factors);

        try {
            $lines = match ($provider) {
                'gemini' => $this->callGeminiText($apiKey, $prompt, $timeout),
                'deepseek' => $this->callDeepSeekText($apiKey, $prompt, $timeout),
                default => null,
            };

            if (is_array($lines) && count($lines) >= 2) {
                return [
                    'suggestions' => array_slice($lines, 0, 4),
                    'llm_generated' => true,
                ];
            }
        } catch (Throwable $e) {
            Log::warning("LlmAdvisor::advise ({$provider}) gagal, beralih ke saran statis: ".$e->getMessage());
        }

        return $fallback;
    }

    /**
     * Percakapan multi-giliran untuk asisten akademik (chatbot).
     * Pemanggil wajib menyamarkan data pribadi lebih dulu (lihat App\Support\ChatMasker).
     *
     * @param  list<array{role:string,content:string}>  $turns  giliran user/assistant, diakhiri pesan user
     * @return string|null null bila LLM tidak dikonfigurasi atau gagal
     */
    public function chat(string $system, array $turns): ?string
    {
        $provider = strtolower(trim((string) config('services.llm.provider', '')));
        $apiKey = trim((string) config('services.llm.api_key', ''));
        $timeout = max(3, min(25, (int) config('services.llm.timeout', 25)));
        $model = trim((string) config('services.llm.model', 'gemini-3.1-flash-lite')) ?: 'gemini-3.1-flash-lite';

        if (! in_array($provider, ['gemini', 'deepseek'], true) || $apiKey === '') {
            return null;
        }

        try {
            $text = $provider === 'gemini'
                ? $this->callGeminiChat($apiKey, $model, $system, $turns, $timeout)
                : $this->callDeepSeekChat($apiKey, $model, $system, $turns, $timeout);
            // Jawaban tampil sebagai teks polos, jadi sisa markdown dibuang
            $text = trim((string) preg_replace(['/\*\*|__/', '/^#{1,6}\s*/m', '/^\*\s+/m'], ['', '', '- '], $text));

            self::recordHealth($text !== '', $model, 'Jawaban chatbot kosong.');

            return $text !== '' ? $text : null;
        } catch (Throwable $e) {
            self::recordHealth(false, $model, $e->getMessage());
            Log::warning("LlmAdvisor::chat ({$provider}) gagal, beralih ke jawaban aturan: ".$e->getMessage());

            return null;
        }
    }

    /** Kalimat penyemangat cadangan yang adaptif sesuai tingkat risiko dan fase semester. */
    public static function defaultEncouragement(string $level, bool $isProjection = true): string
    {
        if (! $isProjection) {
            return match ($level) {
                'rendah' => 'Kerja bagus! Hasil semester ini berada di jalur yang sangat aman — pertahankan ritme belajarmu untuk semester berikutnya.',
                'sedang' => 'Hasil semester ini masih cukup baik, tetapi ada beberapa mata kuliah yang layak dievaluasi agar performa semester depan lebih mantap.',
                default => 'Jangan berkecil hati — hasil semester ini bisa jadi titik balik untuk bangkit. Diskusikan rencana perbaikan nilai dan strategi SKS semester depan bersama DPA.',
            };
        }

        return match ($level) {
            'rendah' => 'Kerja bagus! Ritme belajarmu sudah di jalur yang aman — pertahankan konsistensi kehadiran dan tugas hingga UAS.',
            'sedang' => 'Kamu masih punya banyak ruang untuk mengejar target nilai. Fokus pada 1–2 mata kuliah prioritas sebelum UAS, pasti terkejar.',
            default => 'Jangan panik — peringatan dini ini hadir agar kamu masih sempat memperbaiki keadaan sebelum UAS. Coba atur jadwal ngobrol dengan DPA untuk menyusun langkah prioritas.',
        };
    }

    private function buildAssessmentPrompt(array $f, array $courseProjections): string
    {
        $courses = array_slice(array_values($courseProjections), 0, self::MAX_COURSES);
        $payload = [
            'variabel_inti' => [
                'kehadiran_rata_rata_persen' => (float) ($f['attendance'] ?? 85),
                'kehadiran_terendah_persen' => (float) ($f['min_attendance'] ?? ($f['attendance'] ?? 85)),
                'jumlah_mk_kehadiran_bawah_75' => (int) ($f['low_attendance_courses'] ?? 0),
                'tren_kehadiran_persen' => (float) ($f['attendance_delta'] ?? 0),
                'ips_berjalan' => (float) ($f['ips'] ?? 3.0),
                'ipk_kumulatif' => (float) ($f['ipk'] ?? ($f['ips'] ?? 3.0)),
                'tren_ips' => (float) ($f['ips_delta'] ?? 0),
                'rasio_sks_bawah_c' => (float) ($f['failed_ratio'] ?? 0),
                'jumlah_mk_mengulang_de' => (int) ($f['repeat_courses'] ?? 0),
                'perubahan_beban_sks' => (int) ($f['credits_delta'] ?? 0),
            ],
            'proyeksi_semester' => [
                'apakah_proyeksi_berjalan' => (bool) ($f['is_projection'] ?? false),
                'komponen_terisi_dari_4' => (int) ($f['components_count'] ?? 4),
                'poin_dpa_keaktifan' => $f['dpa_activity_points'] ?? null,
                'poin_dpa_tugas_akhir' => $f['dpa_thesis_points'] ?? null,
                'ringkasan_mk_anonim' => array_map(fn ($c, $i) => [
                    'kode' => 'MK-'.($i + 1),
                    'sks' => (int) ($c['credits'] ?? 3),
                    'proyeksi_nilai_N' => $c['projected_score'] ?? null,
                    'uas_min_untuk_C' => $c['min_uas_for_c'] ?? null,
                    'uas_min_untuk_B' => $c['min_uas_for_b'] ?? null,
                    'risiko_mk' => $c['course_risk_level'] ?? 'rendah',
                ], $courses, array_keys($courses)),
            ],
            'sks_pengayaan_ftii' => [
                'semester_mahasiswa' => (int) ($f['enrichment_semester'] ?? 1),
                'target_wajib_sks' => 20,
                'terkonversi_krs_sks' => (int) ($f['enrichment_converted_sks'] ?? 0),
                'bukti_siap_rekognisi_sks' => (int) ($f['enrichment_ready_sks'] ?? 0),
                'sedang_dicicil_sks' => (int) ($f['enrichment_in_progress_sks'] ?? 0),
                'sisa_wajib_sks' => (int) ($f['enrichment_remaining_sks'] ?? 20),
                'penalti_risiko_pengayaan' => (float) ($f['enrichment_risk_points'] ?? 0.0),
            ],
        ];

        $jsonInput = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

        return <<<PROMPT
Kamu adalah mesin AI utama penilai risiko akademik mahasiswa FTII UHAMKA. Tugasmu mengevaluasi 10 variabel inti dan ringkasan proyeksi nilai mata kuliah anonim berikut, lalu menghitung parameter risiko akademik secara objektif.

Pedoman Penilaian UHAMKA:
1. Skala nilai huruf: A (80-100), B (68-79), C (56-67), D (45-55), E (0-44).
2. Syarat minimal kehadiran ujian adalah 75%. Jika jumlah_mk_kehadiran_bawah_75 >= 1 atau kehadiran_terendah_persen < 75, risiko TIDAK BOLEH "rendah" (minimal "sedang", atau "tinggi" jika ada faktor lain).
3. Ambang skor 0.00 sampai 10.00:
   - "rendah": skor < 2.50
   - "sedang": skor 2.50 sampai 4.99
   - "tinggi": skor >= 5.00
4. Kunci faktor yang valid untuk array factors: "attendance", "min_attendance", "low_attendance_courses", "attendance_delta", "ips", "ipk", "ips_delta", "failed_ratio", "repeat_courses", "credits_delta", "dpa_assessment", "enrichment_sks".
5. Field "encouragement" berisi 1-2 kalimat penyemangat singkat bahasa Indonesia yang hangat, objektif, dan tidak menghakimi sesuai tingkat risiko (apresiasi jika rendah, dorongan fokus jika sedang, tenang dan mengajak diskusi ke DPA jika tinggi). Jika apakah_proyeksi_berjalan bernilai false (UAS/KHS sudah selesai), jangan menyebut "hingga UAS" — arahkan ke evaluasi hasil semester ini dan persiapan semester berikutnya.
6. Mahasiswa FTII UHAMKA wajib menuntaskan 20 SKS Mata Kuliah Pengayaan di luar kelas (bisa dicicil sejak semester 1, mulai dikonversi ke KRS sejak semester 5). Jika semester_mahasiswa < 5, JANGAN tambahkan penalti skor dari SKS Pengayaan. Jika semester_mahasiswa >= 5 dan penalti_risiko_pengayaan > 0, sertakan faktor "enrichment_sks" (dengan poin sekitar penalti_risiko_pengayaan) dan 1 butir saran konkret untuk mengejar atau mengonversi SKS Pengayaan agar tidak menghambat kelulusan.
7. Bila menyebut satu mata kuliah, tulis kodenya persis seperti di data, misalnya MK-2. Jangan menulis "MK anonim" atau urutannya.

Data Akademik Anonim Mahasiswa:
{$jsonInput}

Kembalikan HANYA objek JSON valid (tanpa teks pembuka/penutup) dengan struktur persis berikut:
{
  "score": 0.0,
  "level": "rendah | sedang | tinggi",
  "encouragement": "1-2 kalimat penyemangat adaptif sesuai tingkat risiko dan fase semester",
  "factors": [
    {
      "key": "salah_satu_kunci_di_atas",
      "label": "Nama faktor singkat bahasa Indonesia",
      "detail": "Penjelasan 1 kalimat menyebut angka fakta dari data di atas",
      "points": 0.0,
      "share": 0.0
    }
  ],
  "suggestions": [
    "Saran langkah konkret 1",
    "Saran langkah konkret 2",
    "Saran langkah konkret 3"
  ]
}
PROMPT;
    }

    /**
     * Kembalikan kode samaran (MK-1, MK-2, ...) menjadi nama mata kuliah setelah jawaban AI diterima.
     * Nama mata kuliah tidak pernah dikirim ke layanan AI.
     *
     * @param  array<string,mixed>|null  $result
     * @param  list<array<string,mixed>>  $courseProjections
     * @return array<string,mixed>|null
     */
    private function restoreCourseNames(?array $result, array $courseProjections): ?array
    {
        if ($result === null) {
            return null;
        }

        $names = array_map(
            fn ($c) => trim((string) ($c['course_name'] ?? '')),
            array_slice(array_values($courseProjections), 0, self::MAX_COURSES)
        );
        $nameAt = fn (int $n): string => ($names[$n - 1] ?? '') !== '' ? $names[$n - 1] : 'salah satu mata kuliah';
        $ordinals = ['pertama' => 1, 'kedua' => 2, 'ketiga' => 3, 'keempat' => 4, 'kelima' => 5, 'keenam' => 6, 'ketujuh' => 7, 'kedelapan' => 8, 'kesembilan' => 9, 'kesepuluh' => 10];

        $restore = function (string $text) use ($nameAt, $ordinals): string {
            $text = (string) preg_replace_callback(
                '/\b(?:MK|mata kuliah) anonim(?:\s+(?:ke-?\s?|nomor\s+)?(\d{1,2}|'.implode('|', array_keys($ordinals)).')\b)?/iu',
                fn ($m) => isset($m[1]) ? $nameAt($ordinals[mb_strtolower($m[1])] ?? (int) $m[1]) : 'mata kuliah',
                $text
            );

            return (string) preg_replace_callback(
                '/(?:\b(?:mata kuliah|MK)\s+)?[\[(]?\bMK-(\d{1,2})\b[\])]?/u',
                fn ($m) => $nameAt((int) $m[1]),
                $text
            );
        };

        $result['encouragement'] = $restore($result['encouragement']);
        $result['suggestions'] = array_map($restore, $result['suggestions']);
        foreach ($result['factors'] as &$factor) {
            $factor['label'] = $restore($factor['label']);
            $factor['detail'] = $restore($factor['detail']);
        }
        unset($factor);

        return $result;
    }

    private function validateAndApplyGuardrails(array $raw, array $features): ?array
    {
        if (! isset($raw['score']) || ! is_numeric($raw['score'])) {
            return null;
        }

        $score = round(min(RiskModel::MAX_SCORE, max(0.0, (float) $raw['score'])), 2);
        // Selaraskan level awal dengan ambang skor sebelum evaluasi guardrail
        $level = RiskModel::classify($score);

        // Guardrail aturan akademik: kehadiran di bawah 75% tidak boleh diklasifikasikan rendah
        $lowAtt = (int) ($features['low_attendance_courses'] ?? 0);
        $minAtt = (float) ($features['min_attendance'] ?? 100.0);
        if (($lowAtt > 0 || $minAtt < RiskModel::MIN_ATTENDANCE_LIMIT) && $level === 'rendah') {
            $score = max($score, 3.0);
            $level = RiskModel::classify($score);
        }

        $factors = [];
        if (isset($raw['factors']) && is_array($raw['factors'])) {
            foreach ($raw['factors'] as $item) {
                if (! is_array($item) || empty($item['label'])) {
                    continue;
                }
                $pts = round(max(0.0, (float) ($item['points'] ?? 0.0)), 2);
                if ($pts <= 0.0 || $this->isHallucinatedFactor($item, $features)) {
                    continue;
                }
                $factors[] = [
                    'key' => (string) ($item['key'] ?? 'ips'),
                    'label' => (string) $item['label'],
                    'detail' => (string) ($item['detail'] ?? ''),
                    'points' => $pts,
                    'share' => round(max(0.0, min(100.0, (float) ($item['share'] ?? 0.0))), 1),
                ];
            }
        }

        if ($factors === [] && $score > 0.0) {
            $factors = RiskModel::factors($features);
        } else {
            // Normalisasi persentase share agar totalnya 100%
            $totalPts = array_sum(array_column($factors, 'points'));
            if ($totalPts > 0.0) {
                foreach ($factors as &$fac) {
                    $fac['share'] = round(($fac['points'] / $totalPts) * 100, 1);
                }
                unset($fac);
            }
            usort($factors, fn ($a, $b) => $b['points'] <=> $a['points']);
        }

        $suggestions = [];
        if (isset($raw['suggestions']) && is_array($raw['suggestions'])) {
            foreach ($raw['suggestions'] as $s) {
                $clean = trim(str_replace(['**', '__'], '', (string) $s));
                if (mb_strlen($clean) >= 12) {
                    $suggestions[] = $clean;
                }
            }
        }
        if ($suggestions === []) {
            $suggestions = RiskModel::suggestions($level, $factors);
        }

        $encouragement = trim(str_replace(['**', '__'], '', (string) ($raw['encouragement'] ?? '')));
        if (mb_strlen($encouragement) < 15) {
            $encouragement = self::defaultEncouragement($level, (bool) ($features['is_projection'] ?? false));
        }

        return [
            'score' => $score,
            'level' => $level,
            'encouragement' => $encouragement,
            'factors' => array_slice($factors, 0, 5),
            'suggestions' => array_slice(array_values(array_unique($suggestions)), 0, 4),
            'llm_generated' => true,
        ];
    }

    /**
     * Saring faktor risiko halusinasi AI yang bertentangan dengan data numerik aktual mahasiswa.
     *
     * @param  array<string,mixed>  $item
     * @param  array<string,mixed>  $features
     */
    private function isHallucinatedFactor(array $item, array $features): bool
    {
        $key = mb_strtolower(trim((string) ($item['key'] ?? '')));
        $label = mb_strtolower(trim((string) ($item['label'] ?? '')));

        if (($key === 'failed_ratio' || str_contains($label, 'kegagalan') || str_contains($label, 'gagal'))
            && (float) ($features['failed_ratio'] ?? 0.0) <= 0.0) {
            return true;
        }

        if (($key === 'ipk' || str_contains($label, 'kumulatif') || $label === 'ipk')
            && isset($features['ipk']) && (float) $features['ipk'] >= 3.25) {
            return true;
        }

        if (($key === 'ips' || (str_contains($label, 'prestasi semester') && ! str_contains($label, 'tren')))
            && isset($features['ips']) && (float) $features['ips'] >= 3.25) {
            return true;
        }

        if (($key === 'attendance' || str_contains($label, 'kehadiran') || str_contains($label, 'presensi'))
            && isset($features['attendance']) && (float) $features['attendance'] >= 85.0
            && (int) ($features['low_attendance_courses'] ?? 0) === 0) {
            return true;
        }

        if (($key === 'ips_delta' || (str_contains($label, 'tren') && ! str_contains($label, 'kehadiran') && ! str_contains($label, 'presensi')))
            && isset($features['ips_delta']) && (float) $features['ips_delta'] >= 0.0) {
            return true;
        }

        if (($key === 'attendance_delta' || (str_contains($label, 'tren') && (str_contains($label, 'kehadiran') || str_contains($label, 'presensi'))))
            && isset($features['attendance_delta']) && (float) $features['attendance_delta'] >= 0.0) {
            return true;
        }

        if ((in_array($key, ['enrichment', 'enrichment_sks'], true) || str_contains($label, 'pengayaan'))
            && (float) ($features['enrichment_risk_points'] ?? 0.0) <= 0.0) {
            return true;
        }

        return false;
    }

    private function callGeminiJson(string $apiKey, string $prompt, int $timeout): ?array
    {
        $model = trim((string) config('services.llm.model', 'gemini-3.1-flash-lite')) ?: 'gemini-3.1-flash-lite';
        $endpoint = sprintf(
            'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent?key=%s',
            urlencode($model),
            urlencode($apiKey)
        );

        $response = Http::timeout($timeout)
            ->acceptJson()
            ->post($endpoint, [
                'contents' => [['parts' => [['text' => $prompt]]]],
                'generationConfig' => [
                    'temperature' => 0.0,
                    'responseMimeType' => 'application/json',
                    'maxOutputTokens' => 1000,
                ],
            ])
            ->throw();

        $text = (string) data_get($response->json(), 'candidates.0.content.parts.0.text', '');

        return $this->decodeJson($text);
    }

    private function callDeepSeekJson(string $apiKey, string $prompt, int $timeout): ?array
    {
        $model = trim((string) config('services.llm.model', 'deepseek-chat')) ?: 'deepseek-chat';
        $baseUrl = rtrim((string) config('services.llm.base_url', 'https://api.deepseek.com'), '/');

        $response = Http::timeout($timeout)
            ->withToken($apiKey)
            ->acceptJson()
            ->post($baseUrl.'/v1/chat/completions', [
                'model' => $model,
                'messages' => [
                    ['role' => 'system', 'content' => 'Kamu adalah mesin evaluasi risiko akademik. Kembalikan hanya JSON valid.'],
                    ['role' => 'user', 'content' => $prompt],
                ],
                'temperature' => 0.0,
                'response_format' => ['type' => 'json_object'],
                'max_tokens' => 1000,
            ])
            ->throw();

        $text = (string) data_get($response->json(), 'choices.0.message.content', '');

        return $this->decodeJson($text);
    }

    private function decodeJson(string $text): ?array
    {
        $cleaned = trim($text);
        $cleaned = (string) preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $cleaned);
        $decoded = json_decode($cleaned, true);

        return is_array($decoded) ? $decoded : null;
    }

    private function buildSanitizedPrompt(string $level, float $score, array $features, array $factors): string
    {
        $factorLines = [];
        foreach (array_slice($factors, 0, 4) as $f) {
            $factorLines[] = sprintf(
                '- %s (+%s poin, porsi %s%%): %s',
                $f['label'] ?? 'Faktor',
                Fmt::num((float) ($f['points'] ?? 0), 2),
                Fmt::num((float) ($f['share'] ?? 0), 1),
                $f['detail'] ?? ''
            );
        }
        $factorText = $factorLines !== []
            ? implode("\n", $factorLines)
            : '- Tidak ada faktor risiko yang menonjol pada semester ini.';

        $att = Fmt::pct((float) ($features['attendance'] ?? 0));
        $ips = Fmt::num((float) ($features['ips'] ?? 0));
        $ipk = Fmt::num((float) ($features['ipk'] ?? ($features['ips'] ?? 0)));
        $lowAtt = (int) ($features['low_attendance_courses'] ?? 0);

        return <<<PROMPT
Kamu adalah asisten akademik perguruan tinggi di Indonesia. Tugasmu menyusun 3 sampai 4 butir saran langkah belajar yang netral, praktis, dan tidak menghakimi untuk mahasiswa berdasarkan indikator numerik anonim berikut:

- Tingkat risiko saat ini: {$level} (skor {$score} dari 10)
- Kehadiran rata-rata: {$att} ({$lowAtt} mata kuliah di bawah batas kehadiran 75%)
- IPS semester berjalan: {$ips} | IPK kumulatif: {$ipk}
- Faktor penyumbang utama:
{$factorText}

Tulis tepat 3 atau 4 baris saran dalam bahasa Indonesia tanpa markdown tebal (**). Pisahkan tiap butir dengan baris baru.
PROMPT;
    }

    /** @return list<string>|null */
    private function callGeminiText(string $apiKey, string $prompt, int $timeout): ?array
    {
        $model = trim((string) config('services.llm.model', 'gemini-3.1-flash-lite')) ?: 'gemini-3.1-flash-lite';
        $endpoint = sprintf(
            'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent?key=%s',
            urlencode($model),
            urlencode($apiKey)
        );

        $response = Http::timeout($timeout)
            ->acceptJson()
            ->post($endpoint, [
                'contents' => [['parts' => [['text' => $prompt]]]],
                'generationConfig' => ['temperature' => 0.3, 'maxOutputTokens' => 350],
            ])
            ->throw();

        return $this->parseLines((string) data_get($response->json(), 'candidates.0.content.parts.0.text', ''));
    }

    /** @return list<string>|null */
    private function callDeepSeekText(string $apiKey, string $prompt, int $timeout): ?array
    {
        $model = trim((string) config('services.llm.model', 'deepseek-chat')) ?: 'deepseek-chat';
        $baseUrl = rtrim((string) config('services.llm.base_url', 'https://api.deepseek.com'), '/');

        $response = Http::timeout($timeout)
            ->withToken($apiKey)
            ->acceptJson()
            ->post($baseUrl.'/v1/chat/completions', [
                'model' => $model,
                'messages' => [
                    ['role' => 'system', 'content' => 'Kamu adalah konselor akademik perguruan tinggi yang menyusun saran belajar singkat, objektif, dan suportif.'],
                    ['role' => 'user', 'content' => $prompt],
                ],
                'temperature' => 0.3,
                'max_tokens' => 350,
            ])
            ->throw();

        return $this->parseLines((string) data_get($response->json(), 'choices.0.message.content', ''));
    }

    private function callGeminiChat(string $apiKey, string $model, string $system, array $turns, int $timeout): string
    {
        // Kunci API dikirim lewat header agar tidak ikut tercatat di log saat koneksi gagal
        $response = Http::timeout($timeout)
            ->acceptJson()
            ->withHeaders(['x-goog-api-key' => $apiKey])
            ->post('https://generativelanguage.googleapis.com/v1beta/models/'.urlencode($model).':generateContent', [
                'systemInstruction' => ['parts' => [['text' => $system]]],
                'contents' => array_map(fn (array $t) => [
                    'role' => $t['role'] === 'assistant' ? 'model' : 'user',
                    'parts' => [['text' => $t['content']]],
                ], $turns),
                'generationConfig' => ['temperature' => 0.3, 'maxOutputTokens' => 1000],
            ])
            ->throw();

        return implode('', array_column((array) data_get($response->json(), 'candidates.0.content.parts', []), 'text'));
    }

    private function callDeepSeekChat(string $apiKey, string $model, string $system, array $turns, int $timeout): string
    {
        $baseUrl = rtrim((string) config('services.llm.base_url', 'https://api.deepseek.com'), '/');

        $response = Http::timeout($timeout)
            ->withToken($apiKey)
            ->acceptJson()
            ->post($baseUrl.'/v1/chat/completions', [
                'model' => $model,
                'messages' => [['role' => 'system', 'content' => $system], ...$turns],
                'temperature' => 0.3,
                'max_tokens' => 1000,
            ])
            ->throw();

        return (string) data_get($response->json(), 'choices.0.message.content', '');
    }

    /** @return list<string> */
    private function parseLines(string $raw): array
    {
        $lines = preg_split('/\r\n|\r|\n/', trim($raw)) ?: [];
        $cleaned = [];
        foreach ($lines as $line) {
            $line = trim((string) preg_replace('/^(\d+[\.\)]\s*|[-*•]\s*)/u', '', trim($line)));
            $line = str_replace(['**', '__'], '', $line);
            if (mb_strlen($line) >= 18) {
                $cleaned[] = $line;
            }
        }

        return array_values(array_unique($cleaned));
    }
}