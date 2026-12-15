<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\EmailOptOut;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Pengecualian email per user (opt-out).
 *
 * Dipakai halaman "Penerima Email" untuk mematikan email satu orang tanpa
 * mengubah baris role/TO/CC — mis. user BLC yang tidak perlu menerima
 * pengingat validasi SJ, tetapi tetap menerima email lain.
 */
class EmailOptOutController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = EmailOptOut::query()
            ->with('user:id,full_name,email')
            ->latest('id');

        if ($request->filled('document_type')) {
            $documentType = $request->input('document_type');
            $query->whereIn('document_type', [$documentType, EmailOptOut::ALL]);
        }

        if ($request->filled('trigger')) {
            $trigger = $request->input('trigger');
            $query->whereIn('trigger', [$trigger, EmailOptOut::ALL]);
        }

        if ($request->filled('search')) {
            $pattern = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], (string) $request->input('search')).'%';
            $query->whereHas('user', fn ($user) => $user->where(function ($q) use ($pattern): void {
                $q->whereRaw('full_name LIKE ? ESCAPE ?', [$pattern, '\\'])
                    ->orWhereRaw('email LIKE ? ESCAPE ?', [$pattern, '\\']);
            }));
        }

        return response()->json(['data' => $query->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'document_type' => ['nullable', 'string', Rule::in(array_keys(EmailRecipientController::DOCUMENT_TRIGGERS))],
            'trigger' => ['nullable', 'string'],
        ]);

        $user = User::findOrFail($validated['user_id']);
        if ($user->status !== 'active' || blank($user->email)) {
            throw ValidationException::withMessages([
                'user_id' => ['User tidak aktif atau tidak memiliki email — tidak ada email yang perlu dikecualikan.'],
            ]);
        }

        $documentType = $validated['document_type'] ?? EmailOptOut::ALL;
        $trigger = $validated['trigger'] ?? EmailOptOut::ALL;
        $this->assertTriggerApplies($documentType, $trigger);

        $duplicate = EmailOptOut::query()
            ->where('user_id', $validated['user_id'])
            ->where('document_type', $documentType)
            ->where('trigger', $trigger)
            ->exists();

        if ($duplicate) {
            throw ValidationException::withMessages([
                'user_id' => ['Pengecualian yang sama sudah ada untuk user ini.'],
            ]);
        }

        $optOut = EmailOptOut::create([
            'user_id' => $validated['user_id'],
            'document_type' => $documentType,
            'trigger' => $trigger,
        ]);

        return response()->json([
            'message' => 'Pengecualian email ditambahkan',
            'data' => $optOut->load('user:id,full_name,email'),
        ], 201);
    }

    public function destroy(EmailOptOut $emailOptOut): JsonResponse
    {
        $emailOptOut->delete();

        return response()->json(['message' => 'Pengecualian email dihapus']);
    }

    /**
     * Trigger harus masuk akal untuk dokumennya; input `*` pada dokumen
     * berarti trigger apa pun sah. Validasi ini mencegah baris pengecualian
     * yang tak akan pernah cocok (mis. `receiving` + `reminder`).
     */
    private function assertTriggerApplies(string $documentType, string $trigger): void
    {
        if ($trigger === EmailOptOut::ALL || $documentType === EmailOptOut::ALL) {
            if ($trigger !== EmailOptOut::ALL) {
                $known = array_values(array_unique(array_merge(...array_values(EmailRecipientController::DOCUMENT_TRIGGERS))));
                if (! in_array($trigger, $known, true)) {
                    throw ValidationException::withMessages([
                        'trigger' => ["Trigger {$trigger} tidak dikenal."],
                    ]);
                }
            }

            return;
        }

        if (! in_array($trigger, EmailRecipientController::DOCUMENT_TRIGGERS[$documentType] ?? [], true)) {
            throw ValidationException::withMessages([
                'trigger' => ["Trigger {$trigger} tidak berlaku untuk dokumen {$documentType}."],
            ]);
        }
    }
}
