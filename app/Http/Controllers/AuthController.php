<?php

namespace App\Http\Controllers;

use App\Mail\AdminNewTicketMail;
use App\Models\AccountTicket;
use App\Models\StudentSetting;
use App\Models\User;
use App\Services\Pseudonym;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class AuthController extends Controller
{
    public function show(): View
    {
        // Akun contoh hanya tampil di lingkungan lokal, untuk memudahkan uji alur tiap peran.
        $demo = collect();
        if (app()->environment('local')) {
            $demo = $demo
                ->concat(User::where('role', 'mahasiswa')->orderBy('id')->limit(3)->get())
                ->concat(User::where('role', 'dpa')->orderBy('id')->limit(1)->get())
                ->concat(User::where('role', 'validator')->orderBy('id')->limit(1)->get())
                ->concat(User::where('role', 'admin')->orderBy('id')->limit(1)->get());
        }

        return view('auth.login', ['demo' => $demo]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'username' => ['required', 'string', 'max:120'],
            'password' => ['required', 'string'],
        ]);

        $login = trim($data['username']);
        $key = Str::lower($login).'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            $seconds = RateLimiter::availableIn($key);

            return back()->withInput($request->only('username'))
                ->withErrors(['username' => "Terlalu banyak percobaan. Coba lagi dalam {$seconds} detik."]);
        }

        $candidate = str_contains($login, '@')
            ? User::where('email', Str::lower($login))->first()
            : User::where('username', $login)->first();

        if ($candidate && ! $candidate->is_active && Hash::check($data['password'], (string) $candidate->password)) {
            return back()->withInput($request->only('username'))
                ->withErrors(['username' => 'Akunmu sudah terdaftar dan sedang menunggu aktivasi oleh Admin Sekretariat FTII.']);
        }

        $credentials = str_contains($login, '@')
            ? ['email' => Str::lower($login), 'password' => $data['password'], 'is_active' => true]
            : ['username' => $login, 'password' => $data['password'], 'is_active' => true];

        $ok = Auth::attempt($credentials);
        if (! $ok) {
            RateLimiter::hit($key, 60);

            return back()->withInput($request->only('username'))
                ->withErrors(['username' => 'NIM/Email atau kata sandi tidak cocok.']);
        }

        RateLimiter::clear($key);
        $request->session()->regenerate();

        return redirect()->intended(route('beranda'));
    }

    /** Halaman pendaftaran mandiri Mahasiswa. */
    public function showRegister(): View
    {
        return view('auth.register', [
            'programs' => AccountTicket::PROGRAMS,
        ]);
    }

    /** Proses pendaftaran mandiri Mahasiswa: buat akun nonaktif + tiket persetujuan aktivasi Admin. */
    public function register(Request $request): RedirectResponse
    {
        if ($request->filled('email')) {
            $request->merge(['email' => Str::lower(trim((string) $request->input('email')))]);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'username' => ['required', 'string', 'max:32', 'regex:/^[A-Za-z0-9.\-]+$/', 'unique:users,username'],
            'program_studi' => ['required', 'string', Rule::in(AccountTicket::PROGRAMS)],
            'email' => ['required', 'email', 'max:120', 'unique:users,email'],
            'password' => ['required', 'confirmed', Password::min(8)],
        ], [
            'username.regex' => 'NIM hanya boleh berisi huruf, angka, titik, dan strip.',
            'username.unique' => 'NIM ini sudah terdaftar. Silakan langsung masuk menggunakan NIM atau emailmu.',
            'email.unique' => 'Email ini sudah digunakan oleh akun lain.',
            'password.confirmed' => 'Konfirmasi kata sandi tidak cocok.',
            'password.min' => 'Kata sandi minimal 8 karakter.',
        ]);

        $nim = trim($data['username']);
        $email = Str::lower(trim($data['email']));
        $name = trim($data['name']);
        $studentRef = Pseudonym::ref($nim);

        $ticket = DB::transaction(function () use ($data, $name, $nim, $email, $studentRef) {
            User::create([
                'name' => $name,
                'username' => $nim,
                'email' => $email,
                'password' => Hash::make($data['password']),
                'role' => User::ROLE_STUDENT,
                'program_studi' => $data['program_studi'],
                'student_ref' => $studentRef,
                'is_active' => false,
            ]);

            StudentSetting::firstOrCreate(['student_ref' => $studentRef]);

            return AccountTicket::create([
                'ticket_code' => 'REG-'.now()->format('Ymd').'-'.strtoupper(Str::random(4)),
                'request_type' => AccountTicket::TYPE_STUDENT,
                'name' => $name,
                'username' => $nim,
                'program_studi' => $data['program_studi'],
                'email' => $email,
                'notes' => 'Pendaftaran mandiri mahasiswa (kata sandi sudah diatur sendiri). Menunggu persetujuan aktivasi Admin.',
                'status' => AccountTicket::STATUS_PENDING,
            ]);
        });

        try {
            $adminEmails = User::where('role', User::ROLE_ADMIN)
                ->where('is_active', true)
                ->whereNotNull('email')
                ->where('email', '!=', '')
                ->pluck('email')
                ->unique()
                ->values();
            foreach ($adminEmails as $adminEmail) {
                Mail::to($adminEmail)->send(new AdminNewTicketMail($ticket));
            }
        } catch (\Throwable $e) {
            Log::warning('Gagal mengirim notifikasi pendaftaran mandiri ke Admin: '.$e->getMessage());
        }

        return redirect()->route('login')
            ->with('status', "Pendaftaran berhasil (Kode {$ticket->ticket_code})! Akunmu sedang menunggu persetujuan aktivasi Admin Sekretariat FTII. Setelah disetujui, langsung masuk dengan NIM/Email dan kata sandi yang sudah kamu buat.");
    }

    /** Halaman pendaftaran khusus DPA / Validator AI (tidak ditautkan di halaman publik). */
    public function showStaffRegister(): View
    {
        return view('auth.register-staff');
    }

    /** Proses pendaftaran khusus DPA / Validator AI: wajib kode akses staf + tetap butuh aktivasi Admin. */
    public function registerStaff(Request $request): RedirectResponse
    {
        if ($request->filled('email')) {
            $request->merge(['email' => Str::lower(trim((string) $request->input('email')))]);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'username' => ['required', 'string', 'max:32', 'regex:/^[A-Za-z0-9.\-]+$/', 'unique:users,username'],
            'role' => ['required', 'string', Rule::in([User::ROLE_DPA, User::ROLE_VALIDATOR])],
            'email' => ['required', 'email', 'max:120', 'unique:users,email'],
            'password' => ['required', 'confirmed', Password::min(8)],
            'invite_code' => ['required', 'string', 'max:64'],
        ], [
            'username.regex' => 'NIDN / ID pegawai hanya boleh berisi huruf, angka, titik, dan strip.',
            'username.unique' => 'NIDN / ID pegawai ini sudah terdaftar.',
            'email.unique' => 'Email ini sudah digunakan oleh akun lain.',
            'password.confirmed' => 'Konfirmasi kata sandi tidak cocok.',
            'password.min' => 'Kata sandi minimal 8 karakter.',
            'invite_code.required' => 'Kode akses staf wajib diisi.',
        ]);

        $expectedCode = trim((string) config('risk.staff_invite_code', ''));
        $givenCode = trim((string) $data['invite_code']);
        if ($expectedCode === '' || ! hash_equals($expectedCode, $givenCode)) {
            return back()
                ->withInput($request->except(['password', 'password_confirmation', 'invite_code']))
                ->withErrors(['invite_code' => 'Kode akses staf tidak valid. Hubungi Sekretariat FTII untuk mendapatkan kode terbaru.']);
        }

        $username = trim($data['username']);
        $email = Str::lower(trim($data['email']));
        $name = trim($data['name']);
        $role = $data['role'];
        $roleLabel = $role === User::ROLE_VALIDATOR ? 'Validator AI' : 'DPA';

        $ticket = DB::transaction(function () use ($name, $username, $email, $role, $roleLabel, $data) {
            User::create([
                'name' => $name,
                'username' => $username,
                'email' => $email,
                'password' => Hash::make($data['password']),
                'role' => $role,
                'program_studi' => null,
                'student_ref' => null,
                'is_active' => false,
            ]);

            return AccountTicket::create([
                'ticket_code' => 'REG-DPA-'.now()->format('Ymd').'-'.strtoupper(Str::random(4)),
                'request_type' => AccountTicket::TYPE_DPA,
                'name' => $name,
                'username' => $username,
                'program_studi' => null,
                'email' => $email,
                'notes' => "Pendaftaran mandiri staf ({$roleLabel}, kata sandi sudah diatur sendiri). Menunggu verifikasi & aktivasi Admin.",
                'status' => AccountTicket::STATUS_PENDING,
            ]);
        });

        try {
            $adminEmails = User::where('role', User::ROLE_ADMIN)
                ->where('is_active', true)
                ->whereNotNull('email')
                ->where('email', '!=', '')
                ->pluck('email')
                ->unique()
                ->values();
            foreach ($adminEmails as $adminEmail) {
                Mail::to($adminEmail)->send(new AdminNewTicketMail($ticket));
            }
        } catch (\Throwable $e) {
            Log::warning('Gagal mengirim notifikasi pendaftaran staf ke Admin: '.$e->getMessage());
        }

        return redirect()->route('login')
            ->with('status', "Pendaftaran akun {$roleLabel} berhasil (Kode {$ticket->ticket_code})! Menunggu aktivasi Admin Sekretariat FTII. Setelah disetujui, langsung masuk dengan NIDN/Email dan kata sandi yang sudah dibuat.");
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('landing');
    }
}
