<?php

namespace Tests\Feature;

use App\Models\AcademicRecord;
use App\Models\ChatMessage;
use App\Models\User;
use App\Services\Pseudonym;
use App\Services\RiskService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ChatbotTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['risk.engine' => 'rule', 'services.llm.provider' => 'none', 'services.llm.api_key' => '']);
    }

    private function student(string $nim = '2303045009', string $name = 'Riyan Adriyansyah'): User
    {
        $dpa = User::firstOrCreate(
            ['username' => '0312058801'],
            ['name' => 'Dr. Hanafi Rahmat, M.Kom.', 'role' => User::ROLE_DPA, 'password' => 'rahasia123', 'is_active' => true]
        );

        return $this->allowExternalAi(User::create([
            'name' => $name, 'username' => $nim, 'role' => User::ROLE_STUDENT, 'password' => 'rahasia123',
            'student_ref' => Pseudonym::ref($nim), 'dpa_id' => $dpa->id, 'is_active' => true,
        ]));
    }

    private function withCourses(User $user): User
    {
        $base = ['student_ref' => $user->student_ref, 'semester' => 6, 'credits' => 3, 'is_official_khs' => false];
        AcademicRecord::create($base + ['course_code' => 'IF202', 'course_name' => 'Sistem Basis Data', 'attendance' => 90, 'uts_score' => 50, 'assignment_score' => 60]);
        AcademicRecord::create($base + ['course_code' => 'IF302', 'course_name' => 'Rekayasa Perangkat Lunak', 'attendance' => 68, 'uts_score' => 80, 'assignment_score' => 85]);
        app(RiskService::class)->refresh($user->student_ref);

        return $user;
    }

    private function useGemini(string $answer): void
    {
        config(['services.llm.provider' => 'gemini', 'services.llm.api_key' => 'kunci-uji']);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => $answer]]]]],
        ])]);
    }

    public function test_ai_menerima_data_tersamar_dan_jawabannya_memakai_nama_asli(): void
    {
        $user = $this->withCourses($this->student());
        $this->useGemini('**MK-1** butuh UAS minimal 65.');

        $this->actingAs($user)
            ->postJson(route('mhs.chatbot.kirim'), [
                'message' => 'Saya Riyan (2303045009), riyan@uhamka.ac.id, 0812-3456-7890. Kata Pak Hanafi nilai basis data dan RPL saya kurang?',
            ])
            ->assertOk()
            ->assertJsonPath('reply.source', 'ai')
            ->assertJsonPath('reply.content', 'Sistem Basis Data butuh UAS minimal 65.');

        Http::assertSent(function (Request $request) {
            $body = json_encode($request->data(), JSON_UNESCAPED_UNICODE);
            foreach (['Riyan', 'Adriyansyah', '2303045009', 'riyan@uhamka', '3456', 'Hanafi', 'Basis Data', 'basis data', 'RPL', 'Perangkat Lunak', 'IF202'] as $secret) {
                $this->assertStringNotContainsString($secret, $body);
            }
            $this->assertStringContainsString('nilai MK-1 dan MK-2 saya kurang?', $body);

            return $request->hasHeader('x-goog-api-key', 'kunci-uji') && ! str_contains($request->url(), 'kunci-uji');
        });
    }

    public function test_riwayat_ikut_dikirim_sebagai_konteks_dan_tetap_tersamar(): void
    {
        $user = $this->withCourses($this->student());
        $this->useGemini('MK-1 perlu dikejar.');

        $this->actingAs($user)->postJson(route('mhs.chatbot.kirim'), ['message' => 'Mana yang paling berat?'])->assertOk();
        $this->actingAs($user)->postJson(route('mhs.chatbot.kirim'), ['message' => 'Kenapa?'])->assertOk();

        $contents = Http::recorded()->last()[0]->data()['contents'];
        $this->assertSame(['user', 'model', 'user'], array_column($contents, 'role'));
        $this->assertSame('MK-1 perlu dikejar.', $contents[1]['parts'][0]['text']);
    }

    public function test_jawaban_cadangan_memakai_data_sistem_saat_ai_gagal(): void
    {
        $user = $this->withCourses($this->student());
        config(['services.llm.provider' => 'gemini', 'services.llm.api_key' => 'kunci-uji']);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response('kuota habis', 429)]);
        $ask = fn (string $q) => $this->actingAs($user)->postJson(route('mhs.chatbot.kirim'), ['message' => $q])
            ->assertOk()->assertJsonPath('reply.source', 'aturan')->json('reply.content');

        // (56 - 0,6 x (0,1x90 + 0,3x50 + 0,2x60)/0,6) / 0,4 = 50
        $this->assertStringContainsString('- Sistem Basis Data: C 50,0, B 80,0, A tidak terjangkau', $ask('Berapa nilai UAS minimal tiap mata kuliahku?'));
        $this->assertStringContainsString('Di bawah batas 75%: Rekayasa Perangkat Lunak', $ask('Gimana kehadiranku?'));
        $this->assertStringContainsString('Penyebab utamanya:', $ask('Kenapa risikoku sedang?'));
        $this->assertStringContainsString('Langkah yang disarankan', $ask('Apa yang sebaiknya aku lakukan minggu ini?'));
        $this->assertStringStartsWith('Sistem Basis Data (semester 6):', $ask('uas basis data berapa'));
        $this->assertStringContainsString('Syarat SKPI (0 dari 4 tuntas)', $ask('Bagaimana progres SKPI dan pengayaanku?'));
        $this->assertStringContainsString('UAS 40%, UTS 30%', $ask('Bagaimana risiko dihitung?'));
        $this->assertStringContainsString('Hanafi Rahmat', $ask('Siapa DPA aku?'));
    }

    public function test_chatbot_memakai_ambang_yang_sama_dengan_halaman(): void
    {
        $user = $this->withCourses($this->student());

        $this->actingAs($user)->postJson(route('mhs.chatbot.kirim'), ['message' => 'Bagaimana risiko dihitung?'])
            ->assertOk()->assertSee('Sedang: mulai 2,5')->assertSee('Tinggi: mulai 5,0');

        $this->useGemini('Baik.');
        $this->actingAs($user)->postJson(route('mhs.chatbot.kirim'), ['message' => 'Halo'])->assertOk();
        Http::assertSent(fn (Request $r) => str_contains($r->data()['systemInstruction']['parts'][0]['text'], 'sedang mulai 2,5; tinggi mulai 5,0'));
    }

    public function test_mahasiswa_tanpa_data_diarahkan_mengimpor(): void
    {
        $user = $this->student();

        $this->actingAs($user)->getJson(route('mhs.chatbot'))->assertOk()
            ->assertJsonPath('messages', [])
            ->assertJsonPath('starters.0', 'Bagaimana cara impor KHS?');
        $this->actingAs($user)->postJson(route('mhs.chatbot.kirim'), ['message' => 'Kenapa risikoku tinggi?'])->assertOk()
            ->assertSee('Belum ada data akademik');
    }

    public function test_pesan_menyakiti_diri_dijawab_dukungan_tanpa_dikirim_ke_ai(): void
    {
        $user = $this->withCourses($this->student());
        $this->useGemini('Aku di sini.');
        $crisis = 'aku capek hidup gara-gara nilai';

        $this->actingAs($user)->postJson(route('mhs.chatbot.kirim'), ['message' => $crisis])->assertOk()
            ->assertJsonPath('reply.source', 'bantuan')->assertSee('119 ekstensi 8');
        Http::assertNothingSent();

        $this->actingAs($user)->postJson(route('mhs.chatbot.kirim'), ['message' => 'iya'])->assertOk();
        $this->assertStringNotContainsString($crisis, json_encode(Http::recorded()->last()[0]->data()));

        // Kalimat akademik biasa tidak salah terdeteksi
        $this->actingAs($user)->postJson(route('mhs.chatbot.kirim'), ['message' => 'capek banget tugas numpuk, mau nyerah di RPL'])
            ->assertOk()->assertJsonPath('reply.source', 'ai');
    }

    public function test_riwayat_terisolasi_per_mahasiswa_dan_bisa_dihapus(): void
    {
        $riyan = $this->student();
        $lain = $this->student('2303045012', 'Nadia Putri');
        foreach ([$riyan, $lain] as $user) {
            $this->actingAs($user)->postJson(route('mhs.chatbot.kirim'), ['message' => "Halo dari {$user->username}"])->assertOk();
        }

        $this->actingAs($riyan)->getJson(route('mhs.chatbot'))->assertJsonCount(2, 'messages')
            ->assertSee('2303045009')->assertDontSee('2303045012');

        $this->actingAs($riyan)->delete(route('mhs.chatbot.hapus'))->assertRedirect();
        $this->assertSame([$lain->student_ref], ChatMessage::distinct()->pluck('student_ref')->all());
    }

    public function test_chatbot_hanya_untuk_mahasiswa_dan_dpa(): void
    {
        $student = $this->student();
        $this->getJson(route('mhs.chatbot'))->assertUnauthorized();
        $this->getJson(route('dpa.chatbot'))->assertUnauthorized();

        $this->actingAs($student)->get(route('mhs.ringkasan'))->assertOk()->assertSee(route('mhs.chatbot.kirim'));
        $this->actingAs($student)->postJson(route('dpa.chatbot.kirim'), ['message' => 'Halo'])->assertForbidden();
        $this->actingAs($student->dpa)->get(route('dpa.bimbingan'))->assertOk()->assertSee(route('dpa.chatbot.kirim'));
        $this->actingAs($student->dpa)->postJson(route('mhs.chatbot.kirim'), ['message' => 'Halo'])->assertForbidden();

        foreach ([User::ROLE_ADMIN => 'admin.akun', User::ROLE_VALIDATOR => 'validator.audit'] as $role => $page) {
            $user = User::create(['name' => $role, 'username' => $role, 'role' => $role, 'password' => 'rahasia123', 'is_active' => true]);
            $this->actingAs($user)->get(route($page))->assertOk()->assertDontSee('cb-panel');
            $this->actingAs($user)->postJson(route('mhs.chatbot.kirim'), ['message' => 'Halo'])->assertForbidden();
            $this->actingAs($user)->postJson(route('dpa.chatbot.kirim'), ['message' => 'Halo'])->assertForbidden();
        }
    }

    public function test_validasi_dan_batas_laju(): void
    {
        $user = $this->student();
        $this->actingAs($user)->postJson(route('mhs.chatbot.kirim'), ['message' => '   '])->assertUnprocessable();
        $this->actingAs($user)->postJson(route('mhs.chatbot.kirim'), ['message' => str_repeat('a', 1001)])->assertUnprocessable();

        for ($i = 0; $i < 10; $i++) {
            $this->actingAs($user)->postJson(route('mhs.chatbot.kirim'), ['message' => 'Halo'])->assertOk();
        }
        $this->actingAs($user)->postJson(route('mhs.chatbot.kirim'), ['message' => 'Halo'])->assertTooManyRequests();
    }

    public function test_menghapus_akun_ikut_menghapus_riwayat_chat(): void
    {
        $user = $this->student();
        $this->actingAs($user)->postJson(route('mhs.chatbot.kirim'), ['message' => 'Halo'])->assertOk();
        $admin = User::create(['name' => 'Admin', 'username' => 'admin', 'role' => User::ROLE_ADMIN, 'password' => 'rahasia123', 'is_active' => true]);

        $this->actingAs($admin)->delete(route('admin.akun.hapus', $user))->assertRedirect();
        $this->assertSame(0, ChatMessage::count());
    }
}
