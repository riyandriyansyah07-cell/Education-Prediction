<?php

namespace Tests\Feature;

use App\Models\AcademicRecord;
use App\Models\ModelVersion;
use App\Models\User;
use App\Services\ModelService;
use App\Services\Pseudonym;
use App\Services\RiskService;
use App\Support\RiskModel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Label risiko, bilah skor, dan metodologi harus memakai ambang yang sama (2,5 dan 5,0). */
class RiskThresholdTest extends TestCase
{
    use RefreshDatabase;

    private function legacyCalibratedVersion(): ModelVersion
    {
        return ModelVersion::create([
            'version' => 'aturan-lama', 'algorithm' => 'Aturan berbobot (10 variabel inti), ambang dikalibrasi',
            'params' => ['sedang' => 1.75, 'tinggi' => 5.75, 'engine' => 'rule'],
            'meets_target' => true, 'is_active' => true, 'trained_at' => now(),
        ]);
    }

    public function test_versi_aturan_lama_yang_terkalibrasi_tetap_memakai_ambang_resmi(): void
    {
        $this->legacyCalibratedVersion();
        config(['risk.engine' => 'gemini', 'services.llm.provider' => 'gemini', 'services.llm.api_key' => 'kunci-uji']);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => '{"score":2.2,"factors":[],"suggestions":[]}']]]]],
        ])]);
        $nim = '2303045009';
        $user = User::create(['name' => 'Riyan', 'username' => $nim, 'role' => User::ROLE_STUDENT, 'password' => 'rahasia123', 'student_ref' => Pseudonym::ref($nim), 'is_active' => true]);
        $this->allowExternalAi($user);
        AcademicRecord::create(['student_ref' => $user->student_ref, 'semester' => 1, 'course_code' => 'IF101', 'course_name' => 'Algoritma', 'credits' => 3, 'attendance' => 95, 'uts_score' => 85, 'is_official_khs' => false]);

        $this->assertSame('rendah', app(RiskService::class)->refresh($user->student_ref)->level);

        $html = $this->actingAs($user)->get(route('mhs.ringkasan'))->assertOk()->getContent();
        $this->assertStringContainsString('left: 25%">2,5</span>', $html);
        $this->assertStringContainsString('left: 50%">5,0</span>', $html);
        $this->assertStringNotContainsString('>5,8</span>', $html);
    }

    public function test_mesin_aturan_memberi_label_dengan_ambang_resmi(): void
    {
        $this->assertSame(RiskModel::DEFAULT_THRESHOLDS, ModelService::thresholdsOf($this->legacyCalibratedVersion()));
        $this->assertSame(RiskModel::DEFAULT_THRESHOLDS, ModelService::thresholdsOf(null));
    }

    public function test_model_ml_tetap_memakai_ambang_hasil_latihnya(): void
    {
        $ml = new ModelVersion(['params' => ['sedang' => 2.0, 'tinggi' => 5.75, 'engine' => 'ml']]);

        $this->assertSame(['sedang' => 2.0, 'tinggi' => 5.75], ModelService::thresholdsOf($ml));
    }
}
