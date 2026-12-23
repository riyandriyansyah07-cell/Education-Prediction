<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AcademicRecord;
use App\Models\AccountTicket;
use App\Models\ChatMessage;
use App\Models\Consent;
use App\Models\DpaNotification;
use App\Models\EnrichmentRecord;
use App\Models\GuidanceNote;
use App\Models\ImportBatch;
use App\Models\Reminder;
use App\Models\RiskResult;
use App\Models\RiskSnapshot;
use App\Models\SkpiDocument;
use App\Models\StudentSetting;
use App\Models\User;
use App\Services\Pseudonym;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AccountController extends Controller
{
    public function index(Request $request): View
    {
        $q = trim((string) $request->query('q'));
        $role = $request->query('peran');
        $like = '%'.mb_strtolower($q, 'UTF-8').'%';

        $users = User::query()
            ->when($q !== '', fn ($query) => $query->where(fn ($w) => $w
                ->whereRaw('LOWER(name) LIKE ?', [$like])
                ->orWhereRaw('LOWER(username) LIKE ?', [$like])))
            ->when(in_array($role, ['mahasiswa', 'dpa', 'validator', 'admin'], true), fn ($query) => $query->where('role', $role))
            ->with('dpa')
            ->orderBy('role')->orderBy('name')
            ->paginate(15)->withQueryString();

        return view('admin.accounts.index', [
            'users' => $users,
            'q' => $q,
            'role' => in_array($role, ['mahasiswa', 'dpa', 'validator', 'admin'], true) ? $role : null,
            'totals' => User::selectRaw('role, count(*) as n')->groupBy('role')->pluck('n', 'role'),
        ]);
    }

    public function create(): View
    {
        return view('admin.accounts.form', [
            'account' => new User(['role' => 'mahasiswa', 'is_active' => true]),
            'dpas' => $this->dpas(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        if ($request->exists('email')) {
            $request->merge([
                'email' => $request->filled('email') ? Str::lower(trim((string) $request->input('email'))) : null,
            ]);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'username' => ['required', 'string', 'max:32', 'regex:/^[A-Za-z0-9.\-]+$/', 'unique:users,username'],
            'program_studi' => ['nullable', 'string', Rule::in(AccountTicket::PROGRAMS)],
            'email' => ['nullable', 'email', 'max:120', 'unique:users,email'],
            'role' => ['required', Rule::in(['mahasiswa', 'dpa', 'validator', 'admin'])],
            'password' => ['required', 'string', 'min:8', 'max:72'],
            'dpa_id' => [
                'nullable',
                'integer',
                Rule::exists('users', 'id')->where('role', User::ROLE_DPA),
            ],
        ], [
            'username.regex' => 'NIM atau ID hanya boleh berisi huruf, angka, titik, dan strip.',
            'dpa_id.exists' => 'DPA yang dipilih tidak valid.',
        ]);

        $dpaId = $data['role'] === User::ROLE_STUDENT && ! empty($data['dpa_id'])
            ? (int) $data['dpa_id']
            : null;

        $prodi = $data['role'] === User::ROLE_STUDENT && ! empty($data['program_studi'])
            ? $data['program_studi']
            : null;

        User::create([
            'name' => $data['name'],
            'username' => $data['username'],
            'program_studi' => $prodi,
            'email' => ($data['email'] ?? null) ?: null,
            'role' => $data['role'],
            'password' => $data['password'],
            'student_ref' => $data['role'] === 'mahasiswa' ? Pseudonym::ref($data['username']) : null,
            'dpa_id' => $dpaId,
            'is_active' => true,
        ]);

        return redirect()->route('admin.akun')->with('status', 'Akun '.$data['username'].' dibuat.');
    }

    public function edit(User $user): View
    {
        return view('admin.accounts.form', [
            'account' => $user,
            'dpas' => $this->dpas($user->dpa_id),
        ]);
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        if ($request->exists('email')) {
            $request->merge([
                'email' => $request->filled('email') ? Str::lower(trim((string) $request->input('email'))) : null,
            ]);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'program_studi' => ['nullable', 'string', Rule::in(AccountTicket::PROGRAMS)],
            'email' => ['nullable', 'email', 'max:120', Rule::unique('users', 'email')->ignore($user->id)],
            'password' => ['nullable', 'string', 'min:8', 'max:72'],
            'dpa_id' => [
                'nullable',
                'integer',
                Rule::exists('users', 'id')->where('role', User::ROLE_DPA),
            ],
        ], [
            'dpa_id.exists' => 'DPA yang dipilih tidak valid.',
        ]);

        $active = $request->has('is_active') ? $request->boolean('is_active') : (bool) $user->is_active;
        if ($user->id === $request->user()->id && ! $active) {
            return back()->withErrors(['is_active' => 'Kamu tidak bisa menonaktifkan akunmu sendiri.'])->withInput();
        }

        if ($user->role === User::ROLE_STUDENT) {
            $dpaId = $request->exists('dpa_id')
                ? (! empty($data['dpa_id']) ? (int) $data['dpa_id'] : null)
                : $user->dpa_id;
            $prodi = $request->exists('program_studi')
                ? (($data['program_studi'] ?? null) ?: null)
                : $user->program_studi;
        } else {
            $dpaId = null;
            $prodi = null;
        }

        $email = $request->exists('email')
            ? (($data['email'] ?? null) ?: null)
            : $user->email;

        $user->fill([
            'name' => $data['name'],
            'program_studi' => $prodi,
            'email' => $email,
            'dpa_id' => $dpaId,
            'is_active' => $active,
        ]);
        if (! empty($data['password'])) {
            $user->password = $data['password'];
        }
        $user->save();

        if (! $active && Schema::hasTable('sessions')) {
            DB::table('sessions')->where('user_id', $user->id)->delete();
        }

        return redirect()->route('admin.akun')->with('status', 'Akun '.$user->username.' diperbarui.');
    }

    public function destroy(Request $request, User $user): RedirectResponse
    {
        if ($user->id === $request->user()->id) {
            return back()->withErrors(['delete' => 'Kamu tidak bisa menghapus akunmu sendiri.']);
        }

        if ($user->role === User::ROLE_ADMIN && $user->is_active) {
            $activeAdmins = User::where('role', User::ROLE_ADMIN)->where('is_active', true)->count();
            if ($activeAdmins <= 1) {
                return back()->withErrors(['delete' => 'Tidak bisa menghapus satu-satunya admin aktif.']);
            }
        }

        $label = "{$user->name} ({$user->username})";

        DB::transaction(function () use ($user) {
            if ($user->student_ref) {
                $ref = $user->student_ref;
                AcademicRecord::where('student_ref', $ref)->delete();
                RiskSnapshot::where('student_ref', $ref)->delete();
                DpaNotification::where('student_ref', $ref)->delete();
                Reminder::where('student_ref', $ref)->delete();
                RiskResult::where('student_ref', $ref)->delete();
                ImportBatch::where('student_ref', $ref)->delete();
                Consent::where('student_ref', $ref)->delete();
                GuidanceNote::where('student_ref', $ref)->delete();
                StudentSetting::where('student_ref', $ref)->delete();
                ChatMessage::where('student_ref', $ref)->delete();
                // Percakapan DPA bisa memuat nama dan nilai mahasiswa ini, jadi ikut dibersihkan
                if ($user->dpa_id) {
                    ChatMessage::where('dpa_id', $user->dpa_id)->delete();
                }

                if (Schema::hasTable('enrichment_records')) {
                    EnrichmentRecord::where('student_ref', $ref)->delete();
                }

                if (Schema::hasTable('skpi_documents')) {
                    $disk = Storage::disk('local');
                    $docs = SkpiDocument::where('student_ref', $ref)->get();
                    foreach ($docs as $doc) {
                        if ($doc->file_path && $disk->exists($doc->file_path)) {
                            $disk->delete($doc->file_path);
                        }
                    }
                    SkpiDocument::where('student_ref', $ref)->delete();
                }
            }

            if (Schema::hasTable('sessions')) {
                DB::table('sessions')->where('user_id', $user->id)->delete();
            }

            $user->delete();
        });

        return redirect()->route('admin.akun')->with('status', "Akun {$label} beserta seluruh data terkait berhasil dihapus.");
    }

    private function dpas(?int $includeId = null)
    {
        return User::where('role', User::ROLE_DPA)
            ->where(function ($query) use ($includeId) {
                $query->where('is_active', true);
                if ($includeId !== null) {
                    $query->orWhere('id', $includeId);
                }
            })
            ->orderBy('name')
            ->get();
    }
}