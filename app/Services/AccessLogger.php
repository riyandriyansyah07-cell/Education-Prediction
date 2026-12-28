<?php

namespace App\Services;

use App\Models\AccessLog;
use App\Models\User;

class AccessLogger
{
    /** Satu aksi yang sama dari pelaku yang sama dalam 5 menit dicatat sekali. */
    public static function record(User $actor, ?string $studentRef, string $action): void
    {
        $query = AccessLog::where('actor_id', $actor->id)
            ->where('action', $action)
            ->where('created_at', '>=', now()->subMinutes(5));

        if ($studentRef === null) {
            $query->whereNull('student_ref');
        } else {
            $query->where('student_ref', $studentRef);
        }

        if (! $query->exists()) {
            AccessLog::create([
                'actor_id' => $actor->id,
                'actor_role' => $actor->role,
                'student_ref' => $studentRef,
                'action' => $action,
                'created_at' => now(),
            ]);
        }
    }

    /**
     * Catat satu aksi yang menampilkan data banyak mahasiswa sekaligus (daftar, rekap, ekspor).
     * Tiap mahasiswa mendapat barisnya sendiri supaya aksi itu terlihat di Catatan akses miliknya.
     *
     * @param  iterable<string|null>  $studentRefs
     */
    public static function recordMany(User $actor, iterable $studentRefs, string $action): void
    {
        $refs = collect($studentRefs)->filter()->unique()->values();

        foreach ($refs->chunk(500) as $chunk) {
            $recent = AccessLog::where('actor_id', $actor->id)
                ->where('action', $action)
                ->where('created_at', '>=', now()->subMinutes(5))
                ->whereIn('student_ref', $chunk)
                ->pluck('student_ref');

            AccessLog::insert($chunk->diff($recent)->map(fn (string $ref) => [
                'actor_id' => $actor->id,
                'actor_role' => $actor->role,
                'student_ref' => $ref,
                'action' => $action,
                'created_at' => now(),
            ])->values()->all());
        }
    }
}
