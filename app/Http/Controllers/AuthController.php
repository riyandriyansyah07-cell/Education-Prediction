<?php

namespace App\Http\Controllers;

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

    /** Halaman pendaftaran mandiri instan khusus Mahasiswa. */
    public function showRegister(): View
    {
        return view('auth.register', [
            'programs' => AccountTicket::PROGRAMS,
        ]);
    }

    /** Proses pendaftaran mandiri Mahasiswa (role dikunci ke mahasiswa, HMAC student_ref, langsung masuk). */
    public function register(Request $request): RedirectResponse
    {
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
        $studentRef = Pseudonym::ref($nim);

        $user = DB::transaction(function () use ($data, $nim, $email, $studentRef) {
            $created = User::create([
                'name' => trim($data['name']),
                'username' => $nim,
                'email' => $email,
                'password' => Hash::make($data['password']),
                'role' => User::ROLE_STUDENT,
                'program_studi' => $data['program_studi'],
                'student_ref' => $studentRef,
                'is_active' => true,
            ]);

            StudentSetting::firstOrCreate(['student_ref' => $studentRef]);

            return $created;
        });

        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->route('beranda')
            ->with('status', 'Akun berhasil dibuat! Selamat datang, kamu bisa langsung mengisi atau mengimpor data akademikmu.');
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('landing');
    }
}
