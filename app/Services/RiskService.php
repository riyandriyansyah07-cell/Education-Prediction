<?php

namespace App\Services;

use App\Mail\ReminderMail;
use App\Models\AcademicCalendar;
use App\Models\AcademicRecord;
use App\Models\AiValidation;
use App\Models\Consent;
use App\Models\DpaNotification;
use App\Models\EnrichmentRecord;
use App\Models\ImportBatch;
use App\Models\Reminder;
use App\Models\RiskResult;
use App\Models\RiskSnapshot;
use App\Models\StudentSetting;
use App\Models\User;
use App\Support\EnrichmentCatalog;
use App\Support\Grades;
use App\Support\RiskModel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Throwable;

class RiskService
{
    public function __construct(
        private RiskEngine $engine,
        private ?LlmAdvisor $llm = null
    ) {
        $this->llm ??= app(LlmAdvisor::class);
    }

    /**
     * Hitung ulang risiko semua semester milik satu mahasiswa, perbarui proyeksi per mata kuliah,
     * sinkronkan otomatis MK Pengayaan dari KHS resmi ke enrichment_records, simpan jejak risk_snapshots,
     * buat pemberitahuan DPA bila naik ke Tinggi, dan kembalikan hasil terbaru.
     */
    public function refresh(string $ref, bool $force = false, ?string $phaseOverride = null): ?RiskResult
    {
        $bySemester = AcademicRecord::where('student_ref', $ref)->get()->groupBy('semester')->sortKeys();
        if ($bySemester->isEmpty()) {
            return null;
        }

        $batch = ImportBatch::where('student_ref', $ref)->latest('id')->first();
        $asOf = ($batch?->created_at ?? now())->toDateString();
        $settings = StudentSetting::firstOrCreate(['student_ref' => $ref]);
        $hasEnrichmentTable = Schema::hasTable('enrichment_records');

        $features = [];
        $courseProjectionsBySem = [];
        $previous = null;
        $allPriorSemesters = [];
        $lastSemesterKey = $bySemester->keys()->last();

        foreach ($bySemester as $semester => $records) {
            $courses = [];
            $semProjections = [];

            foreach ($records as $r) {
                $isOfficialKhs = (bool) ($r->is_official_khs ?? ($r->grade_point !== null && $r->uts_score === null && $r->assignment_score === null && $r->uas_score === null));
                $enrichmentMatch = EnrichmentCatalog::matchCourseName((string) $r->course_name);

                // Pengecualian aturan kehadiran 75% untuk 19 MK Pengayaan non-kelas (Bab 1.4 Panduan 2025)
                $effectiveAttendance = (float) $r->attendance;
                if ($enrichmentMatch && ! $enrichmentMatch['is_class_based'] && $effectiveAttendance < RiskModel::MIN_ATTENDANCE_LIMIT) {
                    $effectiveAttendance = 100.0;
                }

                // Auto-sinkronisasi MK Pengayaan yang sudah bernilai di KHS resmi ke tabel enrichment_records
                if ($enrichmentMatch && $isOfficialKhs && $r->grade_point !== null && $hasEnrichmentTable) {
                    $letter = Grades::pointToLetter((float) $r->grade_point);
                    $isFailed = $letter === 'E';
                    $existingEnr = EnrichmentRecord::where('student_ref', $ref)
                        ->where('course_code', $enrichmentMatch['code'])
                        ->first();

                    $defaultActivity = $isFailed ? 'Belum lulus KHS (perlu mengulang)' : 'Terkonversi otomatis dari KHS';
                    $defaultNotes = $isFailed
                        ? "Nilai E pada KHS semester {$semester} (tidak dihitung sebagai konversi SKS, perlu mengulang)."
                        : "Tersinkron otomatis dari KHS semester {$semester}.";

                    $keepActivity = $existingEnr?->activity_type
                        && ! (! $isFailed && $existingEnr->activity_type === 'Belum lulus KHS (perlu mengulang)');
                    $keepNotes = $existingEnr?->evidence_notes
                        && ! (! $isFailed && str_starts_with($existingEnr->evidence_notes, 'Nilai E pada KHS'));

                    EnrichmentRecord::updateOrCreate(
                        [
                            'student_ref' => $ref,
                            'course_code' => $enrichmentMatch['code'],
                        ],
                        [
                            'course_name' => $enrichmentMatch['name'],
                            'credits' => $enrichmentMatch['credits'],
                            'competency' => $enrichmentMatch['competency'],
                            'lecturer' => $enrichmentMatch['lecturer'],
                            'activity_type' => $keepActivity ? $existingEnr->activity_type : $defaultActivity,
                            'activity_semester' => $existingEnr?->activity_semester ?? (int) $semester,
                            'conversion_semester' => $isFailed ? null : (int) $semester,
                            'status' => $isFailed ? EnrichmentRecord::STATUS_DICICIL : EnrichmentRecord::STATUS_DIKONVERSI,
                            'grade' => $letter,
                            'evidence_notes' => $keepNotes ? $existingEnr->evidence_notes : $defaultNotes,
                        ]
                    );
                }

                $courseData = [
                    'id' => $r->id,
                    'course_code' => $r->course_code,
                    'course_name' => $r->course_name,
                    'credits' => (int) $r->credits,
                    'grade_point' => $r->grade_point !== null ? (float) $r->grade_point : null,
                    'grade_input' => $r->grade_input,
                    'attendance' => $effectiveAttendance,
                    'activity_score' => $r->activity_score !== null ? (float) $r->activity_score : null,
                    'uts_score' => $r->uts_score !== null ? (float) $r->uts_score : null,
                    'assignment_score' => $r->assignment_score !== null ? (float) $r->assignment_score : null,
                    'uas_score' => $r->uas_score !== null ? (float) $r->uas_score : null,
                    'assignment_source' => $r->assignment_source,
                    'is_official_khs' => $isOfficialKhs,
                    'dpa_confirmed_tasks' => false,
                ];

                $proj = RiskModel::projectCourse($courseData);

                $r->update([
                    'projected_score' => $proj['projected_score'],
                    'min_uas_for_c' => $proj['min_uas_for_c'],
                    'min_uas_for_b' => $proj['min_uas_for_b'],
                    'course_risk_level' => $proj['course_risk_level'],
                    'data_trust_level' => $proj['data_trust_level'],
                    'is_official_khs' => $courseData['is_official_khs'],
                ]);

                $courses[] = $courseData;
                $semProjections[] = [
                    'course_code' => $r->course_code,
                    'course_name' => $r->course_name,
                    'credits' => (int) $r->credits,
                    'projected_score' => $proj['projected_score'],
                    'min_uas_for_c' => $proj['min_uas_for_c'],
                    'min_uas_for_b' => $proj['min_uas_for_b'],
                    'course_risk_level' => $proj['course_risk_level'],
                    'components_count' => $proj['components_count'],
                    'data_trust_level' => $proj['data_trust_level'],
                ];
            }

            $dpaInput = ($semester === $lastSemesterKey) ? [
                'activity_points' => null,
                'thesis_points' => $settings->thesisRiskPoints((int) $semester),
            ] : [];

            $features[$semester] = RiskModel::featuresFrom($courses, $previous, $allPriorSemesters, $dpaInput);
            $courseProjectionsBySem[$semester] = $semProjections;

            $previous = $courses;
            $allPriorSemesters[] = $courses;
        }

        // Sisipkan ringkasan numerik progres 20 SKS MK Pengayaan FTII & bobot risikonya (mulai Sem 5+)
        if (isset($features[$lastSemesterKey]) && $hasEnrichmentTable) {
            $enrichmentRecords = EnrichmentRecord::where('student_ref', $ref)->get();
            $enrichmentProgress = EnrichmentCatalog::evaluateProgress($enrichmentRecords, (int) $lastSemesterKey, $settings);
            $features[$lastSemesterKey]['enrichment_converted_sks'] = $enrichmentProgress['converted_sks'];
            $features[$lastSemesterKey]['enrichment_ready_sks'] = $enrichmentProgress['ready_sks'];
            $features[$lastSemesterKey]['enrichment_in_progress_sks'] = $enrichmentProgress['in_progress_sks'];
            $features[$lastSemesterKey]['enrichment_remaining_sks'] = $enrichmentProgress['remaining_converted'];
            $features[$lastSemesterKey]['enrichment_semester'] = $enrichmentProgress['current_semester'];
            $features[$lastSemesterKey]['enrichment_risk_points'] = EnrichmentCatalog::riskPenalty($enrichmentProgress);
        }

        // Kirim juga ringkasan proyeksi per mata kuliah ke RiskEngine agar Gemini dapat mengevaluasinya
        $assessments = $this->engine->assessMany(
            array_values($features),
            array_values($courseProjectionsBySem),
            (bool) $settings->allow_external_ai
        );

        $latest = null;
        $previousLatestLevel = RiskResult::where('student_ref', $ref)
            ->where('semester', $lastSemesterKey)
            ->value('level');

        foreach (array_keys($features) as $i => $semester) {
            $assessment = $assessments[$i];
            $semesterFeatures = $features[$semester];
            if (! empty($assessment['explanation_unavailable'])) {
                $semesterFeatures['explanation_unavailable'] = true;
            }

            $isLatestSemester = ($semester === $lastSemesterKey);

            $gapFlagged = false;
            if (! ($semesterFeatures['is_projection'] ?? false)) {
                $lastProjectionSnap = RiskSnapshot::where('student_ref', $ref)
                    ->where('semester', $semester)
                    ->where('phase', '!=', RiskSnapshot::PHASE_KHS)
                    ->latest('id')
                    ->first();
                if ($lastProjectionSnap && abs((float) $lastProjectionSnap->score - (float) $assessment['score']) >= 2.0) {
                    $gapFlagged = true;
                }
            }

            // Jika RiskEngine (mode Gemini utama) sudah mengembalikan saran & faktor, langsung pakai tanpa panggil API 2 kali
            if (isset($assessment['suggestions']) && is_array($assessment['suggestions'])) {
                $suggestions = $assessment['suggestions'];
                $llmGenerated = (bool) ($assessment['llm_generated'] ?? false);
            } elseif ($isLatestSemester && $settings->allow_external_ai) {
                $advice = $this->llm->advise(
                    $assessment['level'],
                    (float) $assessment['score'],
                    $semesterFeatures,
                    $assessment['factors']
                );
                $suggestions = $advice['suggestions'];
                $llmGenerated = $advice['llm_generated'];
            } else {
                $suggestions = RiskModel::suggestions($assessment['level'], $assessment['factors']);
                $llmGenerated = false;
            }

            $semesterFeatures['encouragement'] = $assessment['encouragement']
                ?? LlmAdvisor::defaultEncouragement(
                    $assessment['level'],
                    (bool) ($semesterFeatures['is_projection'] ?? false)
                );

            $level = $this->levelWithOverride($ref, (int) $semester, $assessment['level'], $semesterFeatures);

            $latest = RiskResult::updateOrCreate(
                ['student_ref' => $ref, 'semester' => $semester],
                [
                    'level' => $level,
                    'score' => $assessment['score'],
                    'components_count' => $semesterFeatures['components_count'] ?? 4,
                    'data_trust_level' => $semesterFeatures['data_trust_level'] ?? AcademicRecord::TRUST_SYSTEM,
                    'is_projection' => (bool) ($semesterFeatures['is_projection'] ?? false),
                    'projection_gap_flagged' => $gapFlagged,
                    'features' => $semesterFeatures,
                    'factors' => $assessment['factors'],
                    'suggestions' => $suggestions,
                    'llm_generated' => $llmGenerated,
                    'data_as_of' => $asOf,
                    'model_version_id' => $assessment['model_version_id'],
                ]
            );
        }

        if ($latest) {
            $this->recordSnapshot($ref, $latest, $courseProjectionsBySem[$latest->semester] ?? [], $phaseOverride);
            $this->notifyDpaIfEscalated($ref, $latest, $previousLatestLevel);

            if ($force || $latest->wasRecentlyCreated || $latest->wasChanged('level')) {
                $this->remind($ref, $latest, $force);
            }
        }

        return $latest;
    }

    /**
     * Pertahankan koreksi level dari Validator AI selama data dasar perhitungan tidak berubah.
     * Bila data berubah, koreksi dianggap kedaluwarsa dan level hasil mesin dipakai lagi.
     */
    private function levelWithOverride(string $ref, int $semester, string $level, array $features): string
    {
        if (! Schema::hasTable('ai_validations')) {
            return $level;
        }

        $existing = RiskResult::where('student_ref', $ref)->where('semester', $semester)->first();
        if (! $existing) {
            return $level;
        }

        $validation = AiValidation::where('risk_result_id', $existing->id)->where('override_applied', true)->first();
        if (! $validation || ! $validation->expected_level) {
            return $level;
        }

        $keys = [...RiskModel::CORE_FEATURES, 'current_semester_points', 'components_count', 'is_projection',
            'dpa_activity_points', 'dpa_thesis_points', 'enrichment_risk_points'];
        foreach ($keys as $key) {
            if (round((float) ($existing->features[$key] ?? 0), 4) !== round((float) ($features[$key] ?? 0), 4)) {
                $validation->update(['override_applied' => false]);

                return $level;
            }
        }

        return $validation->expected_level;
    }

    private function recordSnapshot(string $ref, RiskResult $result, array $courseProjections, ?string $phaseOverride = null): void
    {
        $phase = $phaseOverride;
        if (! $phase) {
            if (! $result->is_projection) {
                $phase = RiskSnapshot::PHASE_KHS;
            } else {
                $calendar = AcademicCalendar::current();
                $phase = $calendar
                    ? $calendar->detectPhase()
                    : match ((int) $result->components_count) {
                        1 => RiskSnapshot::PHASE_AWAL,
                        2 => RiskSnapshot::PHASE_UTS,
                        3 => RiskSnapshot::PHASE_PRA_UAS,
                        default => RiskSnapshot::PHASE_KHS,
                    };
            }
        }

        RiskSnapshot::create([
            'student_ref' => $ref,
            'risk_result_id' => $result->id,
            'semester' => $result->semester,
            'phase' => $phase,
            'level' => $result->level,
            'score' => $result->score,
            'components_count' => $result->components_count ?? 4,
            'data_trust_level' => $result->data_trust_level ?? AcademicRecord::TRUST_SYSTEM,
            'features' => $result->features,
            'course_projections' => $courseProjections,
            'checked_at' => now(),
        ]);
    }

    private function notifyDpaIfEscalated(string $ref, RiskResult $latest, ?string $previousLevel): void
    {
        if ($latest->level !== 'tinggi') {
            return;
        }

        if ($previousLevel === null) {
            $previousLevel = RiskResult::where('student_ref', $ref)
                ->where('semester', '<', $latest->semester)
                ->orderByDesc('semester')
                ->value('level');
        }

        if ($previousLevel === 'tinggi') {
            return;
        }

        $student = User::where('student_ref', $ref)->first();
        if (! $student || ! $student->dpa_id) {
            return;
        }
        $consented = Consent::where('student_ref', $ref)->where('dpa_id', $student->dpa_id)->where('granted', true)->exists();
        if (! $consented) {
            return;
        }

        $fromText = $previousLevel ? "dari tingkat {$previousLevel} " : '';
        $message = "Mahasiswa bimbingan {$student->name} ({$student->username}) naik {$fromText}ke risiko Tinggi pada semester {$latest->semester}.";

        DpaNotification::firstOrCreate(
            [
                'dpa_id' => $student->dpa_id,
                'student_ref' => $ref,
                'semester' => $latest->semester,
                'current_level' => 'tinggi',
            ],
            [
                'risk_result_id' => $latest->id,
                'previous_level' => $previousLevel,
                'message' => $message,
            ]
        );
    }

    private function remind(string $ref, RiskResult $result, bool $force = false): void
    {
        if ($result->level === 'rendah') {
            return;
        }
        $settings = StudentSetting::firstOrCreate(['student_ref' => $ref]);

        $message = 'Hasil semester '.$result->semester.' menunjukkan risiko '.$result->level
            .'. Buka ringkasan risiko untuk melihat penyebab, proyeksi UAS minimal, dan saran langkahnya.';

        if ($settings->remind_in_app) {
            Reminder::firstOrCreate(
                ['student_ref' => $ref, 'risk_result_id' => $result->id, 'level' => $result->level],
                ['message' => $message]
            );
        }

        if ($settings->remind_email) {
            $hours = (int) config('mail.risk_throttle_hours', 24);
            $key = 'risk-email:'.$ref.':'.$result->level;
            $throttled = $hours > 0;

            if ($throttled && Cache::has($key)) {
                Log::info('Pengingat email dilewati: sudah terkirim dalam '.$hours.' jam terakhir untuk '.$ref);

                return;
            }

            $user = User::where('student_ref', $ref)->first();
            if ($user?->email) {
                try {
                    Mail::to($user->email)->send(new ReminderMail($user, ReminderMail::KIND_RISK, $result));
                    if ($throttled) {
                        Cache::put($key, 1, now()->addHours($hours));
                    }
                    Log::info('Pengingat email terkirim ke '.$user->email);
                } catch (Throwable $e) {
                    Log::warning('Pengingat email gagal dikirim: '.$e->getMessage());
                }
            }
        }
    }
}