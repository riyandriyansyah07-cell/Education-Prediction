<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Mail\ReminderMail;
use App\Models\ChatMessage;
use App\Models\Consent;
use App\Models\DpaNotification;
use App\Models\GuidanceNote;
use App\Models\RiskResult;
use App\Models\StudentSetting;
use App\Services\AccessLogger;
use App\Services\RiskService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

class PrivacyController extends Controller
{
    public function show(Request $request): View
    {
        $user = $request->user();
        $ref = $user->student_ref;

        $guidanceNotes = Schema::hasTable('guidance_notes')
            ? GuidanceNote::with('dpa')
                ->where('student_ref', $ref)
                ->orderByDesc('guidance_date')
                ->orderByDesc('id')
                ->limit(3)
                ->get()
            : collect();

        return view('student.privacy', [
            'user' => $user,
            'dpa' => $user->dpa,
            'consent' => $user->dpa_id
                ? Consent::where('student_ref', $ref)->where('dpa_id', $user->dpa_id)->first()
                : null,
            'settings' => StudentSetting::firstOrCreate(['student_ref' => $ref]),
            'guidanceNotes' => $guidanceNotes,
        ]);
    }

    public function consent(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->dpa_id, 422, 'Belum ada DPA yang ditetapkan untukmu.');

        $granted = $request->boolean('granted');
        $ref = $user->student_ref;

        DB::transaction(function () use ($user, $ref, $granted) {
            $before = Consent::where('student_ref', $ref)->where('dpa_id', $user->dpa_id)->first();
            if (($before?->granted ?? false) === $granted) {
                return;
            }

            Consent::updateOrCreate(
                ['student_ref' => $ref, 'dpa_id' => $user->dpa_id],
                ['granted' => $granted, 'changed_at' => now()]
            );
            AccessLogger::recordMany($user, [$ref], $granted ? 'izin_dpa_diberikan' : 'izin_dpa_dicabut');

            if (! $granted) {
                // Salinan di sisi DPA (pemberitahuan dan percakapan asisten) bisa memuat nama dan skor mahasiswa ini
                DpaNotification::where('student_ref', $ref)->where('dpa_id', $user->dpa_id)->delete();
                ChatMessage::where('dpa_id', $user->dpa_id)->delete();
            }
        });

        return redirect()->route('mhs.privasi')->with('status', $granted
            ? 'Izin disimpan. DPA kini bisa melihat hasil risikomu.'
            : 'Izin dicabut. DPA langsung tidak bisa melihat hasilmu lagi.');
    }

    /** Izin mengirim ringkasan angka akademik (tanpa nama dan NIM) ke layanan AI di luar server kampus. */
    public function externalAi(Request $request, RiskService $risk): RedirectResponse
    {
        $user = $request->user();
        $allowed = $request->boolean('allowed');
        $settings = StudentSetting::firstOrCreate(['student_ref' => $user->student_ref]);

        if ((bool) $settings->allow_external_ai !== $allowed) {
            $settings->update(['allow_external_ai' => $allowed, 'external_ai_changed_at' => now()]);
            AccessLogger::recordMany($user, [$user->student_ref], $allowed ? 'izin_ai_diberikan' : 'izin_ai_dicabut');
            $risk->refresh($user->student_ref);
        }

        return redirect()->route('mhs.privasi')->with('status', $allowed
            ? 'Izin disimpan. Hasil risiko berikutnya memakai analisis AI eksternal.'
            : 'Izin dicabut. Risikomu kini dihitung dengan rumus di server aplikasi, tanpa AI eksternal.');
    }

    public function reminders(Request $request): RedirectResponse
    {
        $user = $request->user();
        $request->merge([
            'email' => $request->filled('email') ? Str::lower(trim((string) $request->input('email'))) : null,
        ]);
        $data = $request->validate([
            'email' => ['nullable', 'email', 'max:120', Rule::unique('users', 'email')->ignore($user->id)],
        ]);

        $emailValue = ($data['email'] ?? null) ?: null;
        $email = $request->boolean('remind_email');
        if ($email && $emailValue === null) {
            return back()->withErrors(['email' => 'Isi alamat email kalau kamu mau pengingat lewat email.'])->withInput();
        }

        $previous = StudentSetting::where('student_ref', $user->student_ref)->first();
        $needsConfirmation = $email && (! $previous?->remind_email || $user->email !== $emailValue);

        $user->update(['email' => $emailValue]);
        StudentSetting::updateOrCreate(
            ['student_ref' => $user->student_ref],
            ['remind_in_app' => $request->boolean('remind_in_app'), 'remind_email' => $email]
        );

        $status = 'Pengaturan pengingat disimpan.';
        if ($needsConfirmation) {
            try {
                $latest = RiskResult::where('student_ref', $user->student_ref)->orderByDesc('semester')->first();
                Mail::to($emailValue)->send(new ReminderMail($user, ReminderMail::KIND_CONFIRM, $latest));
                $status .= ' Email konfirmasi dikirim ke '.$emailValue.'. Cek juga folder Spam.';
            } catch (Throwable $e) {
                Log::warning('Email konfirmasi pengingat gagal dikirim: '.$e->getMessage());
                $status .= ' Email konfirmasi belum bisa terkirim. Pastikan alamatnya benar, lalu simpan lagi.';
            }
        }

        return redirect()->route('mhs.privasi')->with('status', $status);
    }
}
