<?php

namespace App\Services;

use App\Models\AcademicRecord;
use App\Models\HistoricalDataset;
use App\Models\HistoricalRecord;
use App\Models\ModelVersion;
use App\Support\RiskModel;
use App\Support\ThresholdTrainer;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/** Pengelolaan versi ambang batas model aturan (guardrail 10 variabel inti FTII UHAMKA). */
class ModelService
{
    private ?ModelVersion $cached = null;

    private bool $loaded = false;

    public function active(): ?ModelVersion
    {
        if (! $this->loaded) {
            $this->cached = ModelVersion::where('is_active', true)->latest('id')->first();
            $this->loaded = true;
        }

        return $this->cached;
    }

    /** Model aturan aktif untuk perhitungan cadangan dan pembanding validator. */
    public function ruleModel(): ?ModelVersion
    {
        $active = $this->active();
        if ($active !== null) {
            return $active;
        }

        return ModelVersion::where('meets_target', true)->orderByDesc('id')->first();
    }

    /** @return array{sedang:float,tinggi:float} */
    public static function thresholdsOf(?ModelVersion $version): array
    {
        $p = $version?->params;

        return [
            'sedang' => (float) ($p['sedang'] ?? RiskModel::DEFAULT_THRESHOLDS['sedang']),
            'tinggi' => (float) ($p['tinggi'] ?? RiskModel::DEFAULT_THRESHOLDS['tinggi']),
        ];
    }

    /**
     * Kalibrasi ambang batas versi baru (belum aktif) pada satu dataset historis dengan 10 variabel inti.
     *
     * @throws InvalidArgumentException bila data tidak layak dilatih
     */
    public function train(HistoricalDataset $dataset): ModelVersion
    {
        $rows = $dataset->records()->orderBy('id')->get()->map(function (HistoricalRecord $r) {
            $att = (float) $r->attendance;
            $ips = (float) $r->ips;
            $failed = (float) $r->failed_ratio;

            return [
                'attendance' => $att,
                'min_attendance' => $r->min_attendance !== null ? (float) $r->min_attendance : max(0.0, $att - 5.0),
                'low_attendance_courses' => $r->low_attendance_courses !== null ? (int) $r->low_attendance_courses : ($att < 75.0 ? 1 : 0),
                'attendance_delta' => $r->attendance_delta !== null ? (float) $r->attendance_delta : 0.0,
                'ips' => $ips,
                'ipk' => $r->ipk !== null ? (float) $r->ipk : $ips,
                'ips_delta' => (float) $r->ips_delta,
                'failed_ratio' => $failed,
                'repeat_courses' => $r->repeat_courses !== null ? (int) $r->repeat_courses : ($failed >= 0.25 ? 2 : ($failed > 0 ? 1 : 0)),
                'credits_delta' => $r->credits_delta !== null ? (int) $r->credits_delta : 0,
                'label' => $r->label,
            ];
        })->all();

        $nextNumber = (int) ModelVersion::max('id') + 1;
        $name = (string) $nextNumber;

        $seed = crc32('version-seed-'.$name.'-'.$dataset->id);
        [$trainRows, $testRows] = ThresholdTrainer::split($rows, $seed);
        $rule = ThresholdTrainer::fitOn($trainRows, $testRows);

        $metrics = $rule['metrics'] + [
            'dataset' => $dataset->name,
            'is_synthetic' => (bool) ($dataset->is_synthetic ?? false),
        ];

        $meets = $metrics['macro_f1'] >= config('risk.target_macro_f1')
            && $metrics['recall_high'] >= config('risk.target_recall_high');

        return ModelVersion::create([
            'version' => 'aturan-v'.$name,
            'algorithm' => 'Aturan berbobot (10 variabel inti), ambang dikalibrasi',
            'params' => $rule['params'] + ['engine' => 'rule'],
            'macro_f1' => $metrics['macro_f1'],
            'recall_high' => $metrics['recall_high'],
            'metrics' => $metrics,
            'train_rows' => $rule['train_rows'],
            'test_rows' => $rule['test_rows'],
            'meets_target' => $meets,
            'is_active' => false,
            'trained_at' => now(),
        ]);
    }

    public function activate(ModelVersion $version): void
    {
        if (! $version->meets_target) {
            throw new RuntimeException('Metrik versi ini di bawah target. Model yang aktif tetap dipakai.');
        }

        DB::transaction(function () use ($version) {
            ModelVersion::where('is_active', true)->update(['is_active' => false]);
            $version->update(['is_active' => true]);
        });
        $this->loaded = false;

        $studentRefs = AcademicRecord::query()->distinct()->pluck('student_ref')->all();
        if ($studentRefs !== []) {
            $riskService = app(RiskService::class);
            foreach ($studentRefs as $ref) {
                $riskService->refresh((string) $ref);
            }
        }
    }
}
