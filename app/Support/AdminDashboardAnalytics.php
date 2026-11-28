<?php

namespace App\Support;

use App\Models\EnrichmentRecord;
use App\Models\RiskResult;
use App\Models\SkpiDocument;
use App\Models\StudentSetting;
use App\Models\User;
use Illuminate\Support\Facades\Schema;

final class AdminDashboardAnalytics
{
    /**
     * Hitung data grafik gelombang distribusi (IPS, Kehadiran, Skor Risiko),
     * progres kesiapan kelulusan (20 SKS Pengayaan + 4 SKPI), dan tindak lanjut DPA.
     *
     * @return array{
     *   distributionWaves: array<string, mixed>,
     *   graduationReadiness: list<array<string, mixed>>,
     *   pendingSkpiProofs: int,
     *   followUpStats: list<array<string, mixed>>
     * }
     */
    public static function build(): array
    {
        $students = User::where('role', User::ROLE_STUDENT)->get(['id', 'student_ref']);
        $totalStudents = $students->count();
        $studentRefs = $students->pluck('student_ref')->filter()->values()->all();

        $latestRisks = collect();
        if ($studentRefs !== []) {
            $allRisks = RiskResult::whereIn('student_ref', $studentRefs)
                ->orderBy('semester')
                ->get();
            foreach ($allRisks as $r) {
                $latestRisks->put($r->student_ref, $r);
            }
        }

        $settingsByRef = $studentRefs !== []
            ? StudentSetting::whereIn('student_ref', $studentRefs)->get()->keyBy('student_ref')
            : collect();

        $enrichmentSksByRef = [];
        if ($studentRefs !== [] && Schema::hasTable('enrichment_records')) {
            $enrRecords = EnrichmentRecord::whereIn('student_ref', $studentRefs)
                ->where('status', EnrichmentRecord::STATUS_DIKONVERSI)
                ->get(['student_ref', 'grade', 'credits']);
            foreach ($enrRecords as $er) {
                if (strtoupper((string) $er->grade) === 'E') {
                    continue;
                }
                $enrichmentSksByRef[$er->student_ref] = ($enrichmentSksByRef[$er->student_ref] ?? 0) + (int) $er->credits;
            }
        }

        $skpiDocsByRef = [];
        $pendingSkpiProofs = 0;
        if ($studentRefs !== [] && Schema::hasTable('skpi_documents')) {
            $skpiDocs = SkpiDocument::whereIn('student_ref', $studentRefs)->get(['student_ref', 'type', 'verification_status']);
            foreach ($skpiDocs as $doc) {
                $skpiDocsByRef[$doc->student_ref][$doc->type] = $doc->verification_status;
                if ($doc->verification_status === SkpiDocument::STATUS_MENUNGGU) {
                    $pendingSkpiProofs++;
                }
            }
        }

        $ipsBuckets = [
            ['label' => '< 2,0', 'count' => 0],
            ['label' => '2,0–2,5', 'count' => 0],
            ['label' => '2,5–3,0', 'count' => 0],
            ['label' => '3,0–3,5', 'count' => 0],
            ['label' => '3,5–3,8', 'count' => 0],
            ['label' => '3,8–4,0', 'count' => 0],
        ];
        $attBuckets = [
            ['label' => '< 60%', 'count' => 0],
            ['label' => '60–74%', 'count' => 0],
            ['label' => '75–84%', 'count' => 0],
            ['label' => '85–94%', 'count' => 0],
            ['label' => '95–100%', 'count' => 0],
        ];
        $riskBuckets = [
            ['label' => '0–2 Aman', 'count' => 0],
            ['label' => '2–4 Rendah', 'count' => 0],
            ['label' => '4–6 Sedang', 'count' => 0],
            ['label' => '6–8 Tinggi', 'count' => 0],
            ['label' => '8–10 Kritis', 'count' => 0],
        ];

        $gradBuckets = [
            'pengayaan' => ['label' => 'Pengayaan 20 SKS', 'hint' => 'Minimal 20 SKS terkonversi', 'done' => 0, 'in_progress' => 0, 'pending' => 0],
            'it' => ['label' => 'Sertifikat IT', 'hint' => 'Sertifikat kompetensi IT', 'done' => 0, 'in_progress' => 0, 'pending' => 0],
            'baps' => ['label' => 'BAPS', 'hint' => 'Baitul Arqam Purna Studi', 'done' => 0, 'in_progress' => 0, 'pending' => 0],
            'pkm' => ['label' => 'PKM (Univ+)', 'hint' => 'Minimal lolos tingkat universitas', 'done' => 0, 'in_progress' => 0, 'pending' => 0],
            'toefl' => ['label' => 'TOEFL UHAMKA', 'hint' => 'Sertifikat TOEFL UHAMKA', 'done' => 0, 'in_progress' => 0, 'pending' => 0],
        ];

        $followUpMeta = [
            StudentSetting::STATUS_BELUM => ['label' => 'Belum dihubungi', 'color' => 'var(--line-strong)', 'count' => 0, 'priority_count' => 0],
            StudentSetting::STATUS_DIJADWALKAN => ['label' => 'Dijadwalkan', 'color' => 'var(--warn)', 'count' => 0, 'priority_count' => 0],
            StudentSetting::STATUS_SUDAH => ['label' => 'Sudah bimbingan', 'color' => 'var(--accent)', 'count' => 0, 'priority_count' => 0],
            StudentSetting::STATUS_SELESAI => ['label' => 'Selesai ditangani', 'color' => 'var(--ok)', 'count' => 0, 'priority_count' => 0],
        ];

        $ipsSum = 0.0; $ipsN = 0; $ipsGood = 0;
        $attSum = 0.0; $attN = 0; $attSafe = 0;
        $riskSum = 0.0; $riskN = 0; $analyzedCount = 0;

        foreach ($students as $student) {
            $ref = (string) $student->student_ref;
            /** @var RiskResult|null $res */
            $res = $ref !== '' ? $latestRisks->get($ref) : null;
            $features = is_array($res?->features) ? $res->features : [];
            $level = $res ? (string) $res->level : 'belum';
            $setting = $ref !== '' ? $settingsByRef->get($ref) : null;
            $docs = $skpiDocsByRef[$ref] ?? [];

            if ($res !== null) {
                $analyzedCount++;
                if (isset($features['ips'])) {
                    $v = (float) $features['ips'];
                    $ipsSum += $v; $ipsN++;
                    if ($v >= 3.0) { $ipsGood++; }
                    if ($v < 2.0) { $ipsBuckets[0]['count']++; }
                    elseif ($v < 2.5) { $ipsBuckets[1]['count']++; }
                    elseif ($v < 3.0) { $ipsBuckets[2]['count']++; }
                    elseif ($v < 3.5) { $ipsBuckets[3]['count']++; }
                    elseif ($v < 3.8) { $ipsBuckets[4]['count']++; }
                    else { $ipsBuckets[5]['count']++; }
                }
                if (isset($features['attendance'])) {
                    $a = (float) $features['attendance'];
                    $attSum += $a; $attN++;
                    if ($a >= 75.0) { $attSafe++; }
                    if ($a < 60.0) { $attBuckets[0]['count']++; }
                    elseif ($a < 75.0) { $attBuckets[1]['count']++; }
                    elseif ($a < 85.0) { $attBuckets[2]['count']++; }
                    elseif ($a < 95.0) { $attBuckets[3]['count']++; }
                    else { $attBuckets[4]['count']++; }
                }
                $s = (float) $res->score;
                $riskSum += $s; $riskN++;
                if ($s < 2.0) { $riskBuckets[0]['count']++; }
                elseif ($s < 4.0) { $riskBuckets[1]['count']++; }
                elseif ($s < 6.0) { $riskBuckets[2]['count']++; }
                elseif ($s < 8.0) { $riskBuckets[3]['count']++; }
                else { $riskBuckets[4]['count']++; }
            }

            // Kesiapan kelulusan
            $sks = $ref !== '' ? (int) ($enrichmentSksByRef[$ref] ?? 0) : 0;
            if ($sks >= EnrichmentCatalog::TARGET_SKS) { $gradBuckets['pengayaan']['done']++; }
            elseif ($sks > 0) { $gradBuckets['pengayaan']['in_progress']++; }
            else { $gradBuckets['pengayaan']['pending']++; }

            $itDoc = $docs[SkpiDocument::TYPE_IT] ?? null;
            $itStatus = (string) ($setting?->skpi_it_status ?? StudentSetting::SKPI_BELUM);
            if ($itDoc === SkpiDocument::STATUS_TERVERIFIKASI || $itStatus === StudentSetting::SKPI_SELESAI) { $gradBuckets['it']['done']++; }
            elseif ($itDoc === SkpiDocument::STATUS_MENUNGGU || $itStatus === StudentSetting::SKPI_PROSES) { $gradBuckets['it']['in_progress']++; }
            else { $gradBuckets['it']['pending']++; }

            $bapsDoc = $docs[SkpiDocument::TYPE_BAPS] ?? null;
            $bapsStatus = (string) ($setting?->skpi_baps_status ?? StudentSetting::SKPI_BELUM);
            if ($bapsDoc === SkpiDocument::STATUS_TERVERIFIKASI || $bapsStatus === StudentSetting::SKPI_SELESAI) { $gradBuckets['baps']['done']++; }
            elseif ($bapsDoc === SkpiDocument::STATUS_MENUNGGU || $bapsStatus === StudentSetting::BAPS_TERDAFTAR) { $gradBuckets['baps']['in_progress']++; }
            else { $gradBuckets['baps']['pending']++; }

            $pkmDoc = $docs[SkpiDocument::TYPE_PKM] ?? null;
            $pkmStage = (string) ($setting?->skpi_pkm_stage ?? StudentSetting::PKM_BELUM);
            if ($pkmDoc === SkpiDocument::STATUS_TERVERIFIKASI || in_array($pkmStage, [StudentSetting::PKM_UNIVERSITAS, StudentSetting::PKM_PENDANAAN], true)) { $gradBuckets['pkm']['done']++; }
            elseif ($pkmDoc === SkpiDocument::STATUS_MENUNGGU || $pkmStage === StudentSetting::PKM_FAKULTAS) { $gradBuckets['pkm']['in_progress']++; }
            else { $gradBuckets['pkm']['pending']++; }

            $toeflDoc = $docs[SkpiDocument::TYPE_TOEFL] ?? null;
            $toeflStatus = (string) ($setting?->skpi_toefl_status ?? StudentSetting::SKPI_BELUM);
            if ($toeflDoc === SkpiDocument::STATUS_TERVERIFIKASI || $toeflStatus === StudentSetting::SKPI_SELESAI) { $gradBuckets['toefl']['done']++; }
            elseif ($toeflDoc === SkpiDocument::STATUS_MENUNGGU || $toeflStatus === StudentSetting::SKPI_PROSES) { $gradBuckets['toefl']['in_progress']++; }
            else { $gradBuckets['toefl']['pending']++; }

            // Tindak lanjut DPA
            $fuKey = $setting?->follow_up_status ?? StudentSetting::STATUS_BELUM;
            if (! isset($followUpMeta[$fuKey])) {
                $fuKey = StudentSetting::STATUS_BELUM;
            }
            $followUpMeta[$fuKey]['count']++;
            if (in_array($level, ['tinggi', 'sedang'], true)) {
                $followUpMeta[$fuKey]['priority_count']++;
            }
        }

        $graduationReadiness = [];
        foreach ($gradBuckets as $k => $b) {
            $graduationReadiness[] = [
                'key' => $k,
                'label' => $b['label'],
                'hint' => $b['hint'],
                'done' => $b['done'],
                'in_progress' => $b['in_progress'],
                'pending' => $b['pending'],
                'total' => $totalStudents,
                'done_pct' => $totalStudents > 0 ? round(($b['done'] / $totalStudents) * 100, 1) : 0.0,
                'progress_pct' => $totalStudents > 0 ? round(($b['in_progress'] / $totalStudents) * 100, 1) : 0.0,
            ];
        }

        $followUpStats = [];
        foreach ($followUpMeta as $statusKey => $meta) {
            $followUpStats[] = [
                'key' => $statusKey,
                'label' => $meta['label'],
                'color' => $meta['color'],
                'count' => $meta['count'],
                'priority_count' => $meta['priority_count'],
                'pct' => $totalStudents > 0 ? round(($meta['count'] / $totalStudents) * 100, 1) : 0.0,
            ];
        }

        return [
            'distributionWaves' => [
                'ips' => [
                    'buckets' => $ipsBuckets,
                    'total' => $ipsN,
                    'avg' => $ipsN > 0 ? number_format($ipsSum / $ipsN, 2, ',', '.') : '-',
                    'highlight' => $ipsN > 0 ? round(($ipsGood / $ipsN) * 100).'% di atas 3,00' : '-',
                    'color' => 'var(--ok)',
                ],
                'attendance' => [
                    'buckets' => $attBuckets,
                    'total' => $attN,
                    'avg' => $attN > 0 ? number_format($attSum / $attN, 1, ',', '.').'%' : '-',
                    'highlight' => $attN > 0 ? round(($attSafe / $attN) * 100).'% memenuhi syarat 75%' : '-',
                    'color' => 'var(--accent)',
                ],
                'risk' => [
                    'buckets' => $riskBuckets,
                    'total' => $riskN,
                    'avg' => $riskN > 0 ? number_format($riskSum / $riskN, 2, ',', '.').'/10' : '-',
                    'highlight' => $analyzedCount.' mahasiswa teranalisis',
                    'color' => 'var(--warn)',
                ],
            ],
            'graduationReadiness' => $graduationReadiness,
            'pendingSkpiProofs' => $pendingSkpiProofs,
            'followUpStats' => $followUpStats,
        ];
    }
}
