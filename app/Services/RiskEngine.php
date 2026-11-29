<?php

namespace App\Services;

use App\Support\RiskModel;

/**
 * Menghitung tingkat risiko, skor, faktor penyebab, dan saran akademik.
 *
 * Mendukung dua mode melalui RISK_ENGINE di .env:
 * - "gemini" (AI Utama): LLM menilai 10 variabel inti & proyeksi semester terbaru
 *   untuk menentukan skor, level, faktor, kalimat penyemangat, dan saran via Structured JSON Output;
 *   otomatis jatuh ke model aturan PHP (RiskModel) bila API Key kosong atau gagal.
 * - "rule": Menggunakan model aturan berbobot murni di PHP (App\Support\RiskModel).
 */
class RiskEngine
{
    public const FEATURES = RiskModel::CORE_FEATURES;

    public function __construct(
        private ModelService $models,
        private ?LlmAdvisor $llm = null
    ) {
        $this->llm ??= app(LlmAdvisor::class);
    }

    /**
     * @param  list<array<string,mixed>>  $featureSets
     * @param  list<list<array<string,mixed>>>  $courseProjectionsList
     * @return list<array{
     *   score:float,
     *   level:string,
     *   factors:array,
     *   suggestions?:list<string>,
     *   encouragement?:string|null,
     *   llm_generated?:bool,
     *   model_version_id:int|null,
     *   explanation_unavailable?:bool
     * }>
     */
    public function assessMany(array $featureSets, array $courseProjectionsList = []): array
    {
        if ($featureSets === []) {
            return [];
        }

        $engine = strtolower(trim((string) config('risk.engine', 'gemini')));

        // 1. Mode AI Utama (Hybrid): LLM menilai semester terbaru, jatuh ke RiskModel bila gagal
        if (in_array($engine, ['gemini', 'llm'], true)) {
            $results = $this->rule($featureSets);
            $lastIdx = count($featureSets) - 1;
            $latestFeatures = $featureSets[$lastIdx];
            $latestCourses = $courseProjectionsList[$lastIdx] ?? [];

            $aiResult = $this->llm->assessRisk($latestFeatures, $latestCourses);
            if ($aiResult !== null) {
                $results[$lastIdx] = [
                    'score' => $aiResult['score'],
                    'level' => $aiResult['level'],
                    'factors' => $aiResult['factors'],
                    'suggestions' => $aiResult['suggestions'],
                    'encouragement' => $aiResult['encouragement'] ?? null,
                    'llm_generated' => true,
                    'model_version_id' => $results[$lastIdx]['model_version_id'],
                    'explanation_unavailable' => false,
                ];
            }

            return $results;
        }

        // 2. Mode Aturan PHP (Guardrail / Cadangan)
        return $this->rule($featureSets);
    }

    public function assess(array $features, array $courseProjections = []): array
    {
        return $this->assessMany([$features], [$courseProjections])[0];
    }

    private function rule(array $featureSets): array
    {
        $version = $this->models->ruleModel() ?? $this->models->active();
        $thresholds = ModelService::thresholdsOf($version);

        return array_map(function (array $f) use ($version, $thresholds) {
            $score = RiskModel::score($f);

            return [
                'score' => $score,
                'level' => RiskModel::classify($score, $thresholds),
                'factors' => RiskModel::factors($f),
                'model_version_id' => $version?->id,
                'explanation_unavailable' => false,
            ];
        }, $featureSets);
    }
}
