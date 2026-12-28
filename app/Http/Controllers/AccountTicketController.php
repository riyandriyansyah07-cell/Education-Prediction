<?php

namespace App\Http\Controllers;

use App\Mail\AccountTicketMail;
use App\Mail\AdminNewTicketMail;
use App\Models\AcademicRecord;
use App\Models\AccountTicket;
use App\Models\StudentSetting;
use App\Models\User;
use App\Services\Pseudonym;
use Illuminate\Contracts\View\View;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AccountTicketController extends Controller
{
    public const TOKEN_EXPIRY_HOURS = 24;

    /** Halaman publik pengajuan E-Ticket akun & cek status tiket (wajib 2 faktor: kode + NIM/Email). */
    public function showForm(Request $request): View
    {
        $code = strtoupper(trim((string) $request->query('kode', '')));
        $verification = trim((string) $request->query('verifikasi', ''));
        $checkedTicket = null;
        $lookupAttempted = $code !== '' || $verification !== '';
        $lookupError = null;

        if ($lookupAttempted) {
            if ($code === '' || $verification === '') {
                $lookupError = 'Masukkan kode tiket beserta NIM/ID atau email terdaftar untuk melihat status.';
            } else {
                $candidate = AccountTicket::where('ticket_code', $code)->first();
                $verifLower = strtolower($verification);

                if (
                    $candidate
                    && (
                        strtolower($candidate->username) === $verifLower
                        || strtolower((string) $candidate->email) === $verifLower
                    )
                ) {
                    $checkedTicket = $candidate;
                } else {
                    $lookupError = 'Tiket tidak ditemukan atau NIM/Email tidak cocok.';
                }
            }
        }

        return view('tickets.request', [
            'checkedTicket' => $checkedTicket,
            'searchCode' => $code,
            'searchVerification' => $verification,
            'lookupAttempted' => $lookupAttempted,
            'lookupError' => $lookupError,
        ]);
    }

    /** Simpan pengajuan E-Ticket baru dari halaman publik. */
    public function submit(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'request_type' => ['required', Rule::in([
                AccountTicket::TYPE_STUDENT,
                AccountTicket::TYPE_DPA,
                AccountTicket::TYPE_RESET,
                AccountTicket::TYPE_OTHER,
            ])],
            'name' => ['required', 'string', 'max:100'],
            'username' => ['required', 'string', 'max:32', 'regex:/^[A-Za-z0-9.\-]+$/'],
            'program_studi' => [Rule::requiredIf($request->input('request_type') === AccountTicket::TYPE_STUDENT), 'nullable', Rule::in(AccountTicket::PROGRAMS)],
            'email' => ['required', 'email', 'max:120'],
            'notes' => ['nullable', 'string', 'max:500'],
        ], [
            'username.regex' => 'NIM atau ID pegawai hanya boleh berisi huruf, angka, titik, dan strip.',
            'email.required' => 'Email aktif wajib diisi untuk menerima tautan pengaturan akun setelah disetujui.',
            'email.email' => 'Format alamat email tidak valid.',
        ]);

        $username = trim($data['username']);
        $email = strtolower(trim($data['email']));

        // Cegah duplikasi tiket menunggu untuk username yang sama
        $existingPending = AccountTicket::where('username', $username)
            ->where('status', AccountTicket::STATUS_PENDING)
            ->first();

        if ($existingPending) {
            return redirect()->route('tiket.form')
                ->with('status', 'Masih ada tiket aktif untuk NIM/ID ini yang sedang menunggu verifikasi sekretariat. Gunakan kode tiket dan NIM/Email pada panel Cek Status.');
        }

        $ticket = $this->createTicketWithRetry([
            'request_type' => $data['request_type'],
            'name' => trim($data['name']),
            'username' => $username,
            'program_studi' => $data['request_type'] === AccountTicket::TYPE_STUDENT
                ? ($data['program_studi'] ?? null)
                : null,
            'email' => $email,
            'notes' => ($data['notes'] ?? null) ?: null,
            'status' => AccountTicket::STATUS_PENDING,
        ]);

        // Kirim notifikasi email instan ke seluruh akun Admin aktif yang memiliki email (muncul meski browser tertutup)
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
            Log::warning('Email notifikasi E-Ticket baru ke Admin gagal dikirim: '.$e->getMessage());
        }

        return redirect()->route('tiket.form')
            ->with('status', "E-Ticket {$ticket->ticket_code} berhasil dibuat! Simpan kode ini. Setelah disetujui Admin Sekretariat, tautan aman untuk mengatur kata sandi akan dikirim ke {$ticket->email}.")
            ->with('created_ticket_code', $ticket->ticket_code)
            ->with('created_ticket_verif', $ticket->username);
    }

    /** Daftar tiket pengajuan akun di panel Admin Sekretariat. */
    public function adminIndex(Request $request): View
    {
        $status = $request->query('status');
        if (! in_array($status, [
            AccountTicket::STATUS_PENDING,
            AccountTicket::STATUS_APPROVED,
            AccountTicket::STATUS_REJECTED,
        ], true)) {
            $status = null;
        }

        $tickets = AccountTicket::with('processor')
            ->when($status !== null, fn ($q) => $q->where('status', $status))
            ->orderByRaw("CASE WHEN status = 'menunggu' THEN 0 ELSE 1 END")
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString();

        $pendingCount = AccountTicket::where('status', AccountTicket::STATUS_PENDING)->count();
        $processedCount = AccountTicket::whereIn('status', [
            AccountTicket::STATUS_APPROVED,
            AccountTicket::STATUS_REJECTED,
        ])->count();

        return view('admin.tickets', [
            'tickets' => $tickets,
            'status' => $status,
            'pendingCount' => $pendingCount,
            'processedCount' => $processedCount,
            'dpas' => User::where('role', User::ROLE_DPA)->where('is_active', true)->orderBy('name')->get(),
        ]);
    }

    /** Setujui tiket: aktifkan akun dan kirim tautan set-password sekali pakai bertoken ke email pemohon. */
    public function approve(Request $request, AccountTicket $ticket): RedirectResponse
    {
        if ($ticket->status !== AccountTicket::STATUS_PENDING) {
            return back()->with('status', 'Tiket ini sudah diproses sebelumnya.');
        }

        $data = $request->validate([
            'dpa_id' => [
                'nullable',
                'integer',
                Rule::exists('users', 'id')->where('role', User::ROLE_DPA),
            ],
            'admin_note' => ['nullable', 'string', 'max:300'],
        ]);

        // Tiket masalah akun / bantuan lainnya: cukup tandai selesai dengan catatan admin
        if ($ticket->request_type === AccountTicket::TYPE_OTHER) {
            $ticket->update([
                'status' => AccountTicket::STATUS_APPROVED,
                'admin_note' => ($data['admin_note'] ?? null) ?: 'Kendala akun telah ditindaklanjuti oleh Admin Sekretariat FTII.',
                'processed_by' => $request->user()->id,
                'processed_at' => now(),
            ]);

            return back()->with('status', "E-Ticket {$ticket->ticket_code} ditandai selesai ditindaklanjuti.");
        }

                // S3: Tiket reset kata sandi TIDAK boleh membuat akun baru bila username tidak ditemukan.
        if ($ticket->request_type === AccountTicket::TYPE_RESET) {
            $targetUser = User::where('username', $ticket->username)->first();
            if (! $targetUser) {
                return back()->withErrors([
                    'ticket' => "Akun tidak ditemukan untuk NIM/ID {$ticket->username}. Tiket reset sandi tidak dapat membuat akun baru — tolak tiket ini dan minta pemohon mengajukan tiket pembuatan akun baru.",
                ]);
            }
        }

        $isSelfRegistered = str_starts_with((string) $ticket->ticket_code, 'REG-');
        $rawToken = $isSelfRegistered ? null : Str::random(64);
        $targetEmail = strtolower(trim((string) $ticket->email));

        // S1: Cegah bentrok email duplikat antar pengguna berbeda sebelum transaksi database
        if ($targetEmail !== '') {
            $emailOwner = User::where('email', $targetEmail)
                ->where('username', '!=', $ticket->username)
                ->first();
            if ($emailOwner) {
                return back()->withErrors([
                    'ticket' => "Email {$targetEmail} sudah digunakan oleh akun lain ({$emailOwner->username}). Tolak tiket ini atau minta pemohon menggunakan email berbeda.",
                ]);
            }
        }

                DB::transaction(function () use ($ticket, $data, $request, $rawToken, $isSelfRegistered, &$targetEmail) {
            $existingUser = User::where('username', $ticket->username)->first();
            $placeholderPassword = Str::random(32);

            if ($ticket->request_type === AccountTicket::TYPE_RESET) {
                // Sudah diverifikasi di atas bahwa $existingUser ada.
                // Jika email akun kosong atau masih domain dummy (.test/.local/example.com), pakai email aktif dari tiket.
                $currentEmail = strtolower(trim((string) $existingUser->email));
                $useTicketEmail = $currentEmail === '' || self::isPlaceholderEmail($currentEmail);
                $resolvedEmail = $useTicketEmail
                    ? strtolower(trim((string) $ticket->email))
                    : $currentEmail;

                $existingUser->update([
                    'email' => $resolvedEmail ?: $existingUser->email,
                    'is_active' => true,
                ]);
                $targetEmail = $resolvedEmail ?: $targetEmail;
            } else {
                $role = $ticket->request_type === AccountTicket::TYPE_DPA ? User::ROLE_DPA : User::ROLE_STUDENT;
                if (! $existingUser) {
                    $ref = $role === User::ROLE_STUDENT ? Pseudonym::ref($ticket->username) : null;
                    User::create([
                        'name' => $ticket->name,
                        'username' => $ticket->username,
                        'program_studi' => $role === User::ROLE_STUDENT ? $ticket->program_studi : null,
                        'email' => $ticket->email,
                        'role' => $role,
                        'password' => $placeholderPassword,
                        'student_ref' => $ref,
                        'dpa_id' => $role === User::ROLE_STUDENT && ! empty($data['dpa_id']) ? (int) $data['dpa_id'] : null,
                        'is_active' => true,
                    ]);
                    if ($ref) {
                        StudentSetting::firstOrCreate(['student_ref' => $ref]);
                    }
                } else {
                    $resolvedEmail = strtolower(trim((string) ($existingUser->email ?: $ticket->email)));
                    $updatePayload = [
                        'email' => $resolvedEmail ?: $existingUser->email,
                        'program_studi' => $existingUser->program_studi ?: ($role === User::ROLE_STUDENT ? $ticket->program_studi : null),
                        'is_active' => true,
                    ];
                    if ($role === User::ROLE_STUDENT && ! empty($data['dpa_id'])) {
                        $updatePayload['dpa_id'] = (int) $data['dpa_id'];
                    }
                    $existingUser->update($updatePayload);
                    $targetEmail = $resolvedEmail ?: $targetEmail;
                }
            }

            if ($targetEmail !== '' && $rawToken !== null) {
                DB::table('password_reset_tokens')->updateOrInsert(
                    ['email' => $targetEmail],
                    [
                        'token' => Hash::make($rawToken),
                        'created_at' => now(),
                    ]
                );
            }

            $defaultNote = $isSelfRegistered
                ? 'Akun pendaftaran mandirimu sudah aktif. Silakan langsung masuk menggunakan NIM/Email dan kata sandi yang sudah kamu buat.'
                : 'Akun telah aktif dan tautan pengaturan kata sandi sekali pakai sudah dikirim ke email pemohon.';

            $ticket->update([
                'status' => AccountTicket::STATUS_APPROVED,
                'admin_note' => ($data['admin_note'] ?? null) ?: $defaultNote,
                'processed_by' => $request->user()->id,
                'processed_at' => now(),
            ]);
        });

        $mailNote = '';
        $fallbackUrl = null;
        if ($targetEmail !== '') {
            $setPasswordUrl = $rawToken !== null
                ? route('sandi.atur.form', ['token' => $rawToken, 'email' => $targetEmail])
                : null;

            [$sent, $mailNote] = $this->deliverTicketEmail(
                $ticket->fresh(),
                $targetEmail,
                $setPasswordUrl,
                $isSelfRegistered,
            );
            if (! $sent && $setPasswordUrl !== null) {
                $fallbackUrl = $setPasswordUrl;
            }
        }

        $redirect = redirect()->route('admin.tiket')->with(
            'status',
            "Tiket {$ticket->ticket_code} disetujui. Akun {$ticket->username} kini aktif.{$mailNote}"
        );

        return $fallbackUrl !== null
            ? $redirect->with('fallback_reset_url', $fallbackUrl)->with('fallback_reset_email', $targetEmail)
            : $redirect;
    }

    /** Kirim ulang tautan pengaturan/reset kata sandi sekali pakai untuk tiket yang sudah disetujui (BUG-002). */
    public function resendResetEmail(Request $request, AccountTicket $ticket): RedirectResponse
    {
        if ($ticket->status !== AccountTicket::STATUS_APPROVED || $ticket->request_type === AccountTicket::TYPE_OTHER) {
            return back()->withErrors(['ticket' => 'Kirim ulang email reset hanya tersedia untuk tiket akun/reset yang sudah disetujui.']);
        }

        $user = User::where('username', $ticket->username)->first();
        if (! $user) {
            return back()->withErrors(['ticket' => "Akun {$ticket->username} tidak ditemukan."]);
        }

        $currentEmail = strtolower(trim((string) $user->email));
        $targetEmail = ($currentEmail !== '' && ! self::isPlaceholderEmail($currentEmail))
            ? $currentEmail
            : strtolower(trim((string) $ticket->email));

        if ($targetEmail === '') {
            return back()->withErrors(['ticket' => 'Alamat email tujuan kosong. Perbarui email akun terlebih dahulu.']);
        }

        $emailOwner = User::where('email', $targetEmail)->where('id', '!=', $user->id)->first();
        if ($emailOwner) {
            return back()->withErrors(['ticket' => "Email {$targetEmail} sudah digunakan oleh akun lain ({$emailOwner->username})."]);
        }

        $rawToken = Str::random(64);
        DB::transaction(function () use ($user, $targetEmail, $rawToken) {
            if (strtolower((string) $user->email) !== $targetEmail) {
                $user->update(['email' => $targetEmail, 'is_active' => true]);
            }
            DB::table('password_reset_tokens')->updateOrInsert(
                ['email' => $targetEmail],
                [
                    'token' => Hash::make($rawToken),
                    'created_at' => now(),
                ]
            );
        });

        $setPasswordUrl = route('sandi.atur.form', ['token' => $rawToken, 'email' => $targetEmail]);
        [$sent, $mailNote] = $this->deliverTicketEmail($ticket, $targetEmail, $setPasswordUrl, false);

        $redirect = redirect()->route('admin.tiket')->with(
            'status',
            "Pengiriman ulang tautan sandi untuk {$ticket->ticket_code}:{$mailNote}"
        );

        return ! $sent
            ? $redirect->with('fallback_reset_url', $setPasswordUrl)->with('fallback_reset_email', $targetEmail)
            : $redirect;
    }

    /**
     * Kirim email tiket dan deteksi konfigurasi mailer non-produksi (log) agar Admin tidak tertipu status terkirim.
     *
     * @return array{0:bool,1:string}
     */
    private function deliverTicketEmail(
        AccountTicket $ticket,
        string $targetEmail,
        ?string $setPasswordUrl,
        bool $isSelfRegistered,
    ): array {
        $mailer = (string) config('mail.default', 'log');
        if ($mailer === 'log' && app()->environment('production')) {
            Log::warning("MAIL_MAILER masih 'log' di production saat mengirim tiket {$ticket->ticket_code} ke {$targetEmail}.");

            return [false, " Perhatian: MAIL_MAILER masih 'log' sehingga email tidak keluar ke inbox {$targetEmail}. Gunakan tautan cadangan di bawah atau aktifkan MAIL_MAILER=appsscript / smtp di .env."];
        }

        try {
            Mail::to($targetEmail)->send(new AccountTicketMail(
                $ticket,
                $setPasswordUrl,
                self::TOKEN_EXPIRY_HOURS,
            ));

            $note = $isSelfRegistered
                ? " Email pemberitahuan aktivasi dan tautan login telah dikirim ke {$targetEmail}."
                : " Tautan pengaturan kata sandi sekali pakai (berlaku ".self::TOKEN_EXPIRY_HOURS." jam) telah dikirim ke {$targetEmail}.";

            return [true, $note];
        } catch (\Throwable $e) {
            Log::warning('Email notifikasi tiket gagal dikirim: '.$e->getMessage());

            return [false, " Namun email gagal terkirim ke {$targetEmail} — cek pengaturan MAIL_MAILER (appsscript/smtp) di .env atau salin tautan cadangan di bawah."];
        }
    }

    private static function isPlaceholderEmail(string $email): bool
    {
        return (bool) preg_match('/@(?:.+\.)?(?:test|local|invalid|example\.com)$/i', $email);
    }

    /** Tolak tiket pengajuan akun dengan catatan alasan. */
    public function reject(Request $request, AccountTicket $ticket): RedirectResponse
    {
        if ($ticket->status !== AccountTicket::STATUS_PENDING) {
            return back()->with('status', 'Tiket ini sudah diproses sebelumnya.');
        }

        $data = $request->validate([
            'admin_note' => ['required', 'string', 'max:300'],
        ], [
            'admin_note.required' => 'Tuliskan alasan penolakan agar pemohon mengetahuinya.',
        ]);

        DB::transaction(function () use ($ticket, $data, $request) {
            $this->deletePendingRegistration($ticket);

            $ticket->update([
                'status' => AccountTicket::STATUS_REJECTED,
                'admin_note' => trim($data['admin_note']),
                'processed_by' => $request->user()->id,
                'processed_at' => now(),
            ]);
        });

        $mailNote = '';
        if ($ticket->email) {
            try {
                Mail::to($ticket->email)->send(new AccountTicketMail($ticket->fresh()));
                $mailNote = " Notifikasi dikirim ke {$ticket->email}.";
            } catch (\Throwable $e) {
                Log::warning('Email notifikasi penolakan tiket gagal dikirim: '.$e->getMessage());
                $mailNote = ' Namun email notifikasi gagal terkirim.';
            }
        }

        return redirect()->route('admin.tiket')->with('status', "Tiket {$ticket->ticket_code} ditolak.{$mailNote}");
    }

    /** Hapus satu tiket. Tiket pendaftaran yang masih menunggu ikut menghapus akun nonaktifnya agar NIM bisa didaftarkan ulang. */
    public function destroy(AccountTicket $ticket): RedirectResponse
    {
        $code = $ticket->ticket_code;
        $accountDeleted = DB::transaction(function () use ($ticket) {
            $deleted = $ticket->status === AccountTicket::STATUS_PENDING && $this->deletePendingRegistration($ticket);
            $ticket->delete();

            return $deleted;
        });

        return back()->with('status', $accountDeleted
            ? "Tiket {$code} dan akun pendaftaran yang belum aktif berhasil dihapus."
            : "Riwayat tiket {$code} berhasil dihapus.");
    }

    /** Hapus akun nonaktif hasil pendaftaran mandiri (tiket REG-) selama belum punya data akademik. */
    private function deletePendingRegistration(AccountTicket $ticket): bool
    {
        if (! str_starts_with((string) $ticket->ticket_code, 'REG-')) {
            return false;
        }

        $pendingUser = User::where('username', $ticket->username)
            ->where('is_active', false)
            ->first();

        if (! $pendingUser
            || ($pendingUser->student_ref && AcademicRecord::where('student_ref', $pendingUser->student_ref)->exists())) {
            return false;
        }

        if ($pendingUser->student_ref) {
            StudentSetting::where('student_ref', $pendingUser->student_ref)->delete();
        }

        return (bool) $pendingUser->delete();
    }

    /** Hapus seluruh riwayat tiket yang sudah disetujui atau ditolak. */
    public function clearProcessed(): RedirectResponse
    {
        $deleted = AccountTicket::whereIn('status', [
            AccountTicket::STATUS_APPROVED,
            AccountTicket::STATUS_REJECTED,
        ])->delete();

        return redirect()->route('admin.tiket')
            ->with('status', $deleted > 0 ? "{$deleted} riwayat tiket selesai berhasil dihapus." : 'Tidak ada riwayat tiket selesai untuk dihapus.');
    }

    /**
     * Buat tiket dengan kode acak 10 karakter (23 karakter total, sesuai kolom varchar(24))
     * dan retry otomatis bila terjadi tabrakan unique constraint.
     *
     * @param  array<string,mixed>  $attributes
     */
    private function createTicketWithRetry(array $attributes, int $maxAttempts = 5): AccountTicket
    {
        $attempt = 0;

        while (true) {
            $attempt++;
            $ticketCode = 'TKT-'.now()->format('Ymd').'-'.strtoupper(Str::random(10));

            try {
                return AccountTicket::create($attributes + ['ticket_code' => $ticketCode]);
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= $maxAttempts) {
                    throw $e;
                }
            } catch (QueryException $e) {
                $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
                if (! in_array($sqlState, ['23000', '23505'], true) || $attempt >= $maxAttempts) {
                    throw $e;
                }
            }
        }
    }
}