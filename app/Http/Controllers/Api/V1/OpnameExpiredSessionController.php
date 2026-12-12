<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Mail\OpnameExpiredNotification;
use App\Models\ApprovalHistory;
use App\Models\Batch;
use App\Models\OpnameExpiredAdjustment;
use App\Models\OpnameExpiredSession;
use App\Models\OpnameExpiredSessionItem;
use App\Models\OpnameExpiredWave;
use App\Models\ReceivingItem;
use App\Models\User;
use App\Services\EmailNotificationService;
use App\Services\OpnameExpiredService;
use App\Services\OpnameSessionLifecycleService;
use App\Support\EvidenceStorage;
use App\Support\LikePattern;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Sesi opname lapangan (aturan A2): supervisor membuat sesi per minggu +
 * depo dan menugaskan petugas; petugas menghitung fisik per batch dengan
 * disposisi tindak lanjut; sesi dikirim untuk persetujuan; approver
 * independen menyetujui — koreksi wave baru berlaku saat itu.
 */
class OpnameExpiredSessionController extends Controller
{
    /**
     * Batas wave per request. Modal "Buat Sesi" mengumpulkan semua wave
     * minggu+depo (bisa >500), jadi batas lama 500 membuat sesi normal
     * ditolak 422. Nilai ini juga dipakai endpoint tambah wave.
     */
    private const MAX_WAVES_PER_REQUEST = 2000;

    public function __construct(private EmailNotificationService $emailService) {}

    public function index(Request $request): JsonResponse
    {
        // Daftar hanya butuh identitas sesi + progres hitung (done/total).
        // Memuat items.wave/items.batch di sini mengirim ribuan baris per
        // halaman — web & mobile membuang semuanya kecuali dua angka. Agregat
        // di SQL supaya payload turun dari MB ke KB.
        $query = OpnameExpiredSession::with(['assignee', 'creator'])
            ->withCount([
                'items as items_count',
                'items as verified_count' => fn (Builder $q) => $q->whereNotNull('verified_at'),
            ])
            ->orderByDesc('week_start')
            ->orderByDesc('id');

        if ($request->user()->isDepotScoped()) {
            $request->user()->applyDepotFilter($query, 'kode_depo');
        }

        if ($request->week_start) {
            $query->where('week_start', $request->week_start);
        }

        if ($request->kode_depo && ! $request->user()->isDepotScoped()) {
            $query->where('kode_depo', $request->kode_depo);
        }

        if ($request->status) {
            $query->where('status', strtoupper(trim($request->status)));
        } else {
            // Riwayat mobile menampilkan beberapa status final sekaligus.
            $statuses = $request->validate([
                'statuses' => 'sometimes|array|max:10',
                'statuses.*' => 'string|max:32',
            ])['statuses'] ?? [];
            if ($statuses !== []) {
                $query->whereIn(
                    'status',
                    collect($statuses)
                        ->map(fn ($status): string => strtoupper(trim((string) $status)))
                        ->filter()
                        ->values()
                        ->all(),
                );
            }
        }

        if ($request->boolean('mine')) {
            $query->where('assigned_to', $request->user()->id);
        }

        if ($request->boolean('active_only')) {
            // Daftar pada layar Tugas Lapangan tidak tumpuk: sesi yang
            // sudah APPROVED/COMPLETED atau dibatalkan (CANCELLED) dari
            // web ikut hilang, sehingga petugas baru kita segera ke sesi
            // baru tanpa harus scroll dicolokkan status final.
            $query->whereNotIn('status', [
                OpnameExpiredSession::STATUS_APPROVED,
                OpnameExpiredSession::STATUS_COMPLETED,
                OpnameExpiredSession::STATUS_CANCELLED,
            ]);
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $like = LikePattern::contains($search);
            $isNumericId = ctype_digit($search);

            $query->where(function ($q) use ($search, $like, $isNumericId): void {
                $q->whereRaw('kode_depo LIKE ? ESCAPE ?', [$like, '\\'])
                    ->orWhereRaw('nama_depo LIKE ? ESCAPE ?', [$like, '\\'])
                    ->orWhereRaw('notes LIKE ? ESCAPE ?', [$like, '\\'])
                    ->orWhereHas('assignee', fn ($u) => $u->whereRaw('full_name LIKE ? ESCAPE ?', [$like, '\\']))
                    ->orWhereHas('creator', fn ($u) => $u->whereRaw('full_name LIKE ? ESCAPE ?', [$like, '\\']));

                if ($isNumericId) {
                    $q->orWhere('id', (int) $search);
                }
            });
        }

        $sessions = $query->paginate($this->perPage($request));

        return response()->json(['data' => $sessions]);
    }

    /**
     * Kandidat petugas untuk modal "Buat Sesi" — dipanggil per depo agar
     * supervisor tidak mengetik ID manual. Dibatasi ke akun aktif di depo
     * yang diminta dan dicek akses deponya; endpoint terpisah dari /users
     * (yang butuh users.view) supaya pemegang opname.create bisa menugaskan
     * tanpa diberi akses kelola user.
     */
    public function officers(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'kode_depo' => 'required|string|max:20',
        ]);

        abort_unless(
            $request->user()->canAccessDepotRow($validated['kode_depo']),
            403,
            'Anda tidak memiliki akses ke depo ini.'
        );

        $officers = User::query()
            ->where('kode_depo', $validated['kode_depo'])
            ->where('status', 'active')
            ->orderBy('full_name')
            ->get(['id', 'full_name', 'email', 'level']);

        return response()->json(['data' => $officers]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'week_start' => 'nullable|date',
            'kode_depo' => 'required|string|max:20',
            'nama_depo' => 'nullable|string|max:100',
            'assigned_to' => 'required|exists:users,id',
            'wave_ids' => 'required|array|min:1|max:'.self::MAX_WAVES_PER_REQUEST.'|distinct',
            'wave_ids.*' => 'integer|exists:opname_expired_waves,id',
            'notes' => 'nullable|string',
        ]);

        $weekStart = isset($validated['week_start'])
            ? Carbon::parse($validated['week_start'])->startOfWeek(Carbon::MONDAY)
            : Carbon::today()->startOfWeek(Carbon::MONDAY);

        $user = $request->user();
        if ($user->isDepotScoped() && ! in_array($validated['kode_depo'], $user->depot_codes, true)) {
            abort(403, 'Anda hanya bisa membuat sesi untuk depo dalam cakupan Anda.');
        }

        // Assignee wajib satu depo dengan sesi: sesi lintas-depo membuat
        // baris tak terlihat siapa pun (?mine= lolos, open 403).
        $assignee = User::findOrFail($validated['assigned_to']);
        abort_unless(
            $assignee->kode_depo === $validated['kode_depo'],
            422,
            'Petugas yang ditugaskan harus dari depo yang sama dengan sesi.'
        );
        abort_unless($assignee->status === 'active', 422, 'Petugas yang ditugaskan harus akun aktif.');

        // Satu minggu+depo hanya boleh punya satu sesi berjalan. Alur
        // "Tambah Baris Monitoring" dan progress per depo mengasumsikan satu
        // sesi; tanpa guard ini sesi kedua bisa dibuat untuk wave yang belum
        // terkunci (mis. sisa wave setelah batas batch 2000).
        $this->assertNoOpenSessionForWeekDepot($weekStart, $validated['kode_depo']);

        $waves = OpnameExpiredWave::whereIn('id', $validated['wave_ids'])->get();
        if ($waves->isEmpty()) {
            abort(422, 'Wave tidak ditemukan.');
        }

        foreach ($waves as $wave) {
            abort_unless(
                Carbon::parse($wave->week_start)->toDateString() === $weekStart->toDateString()
                    && $wave->kode_depo === $validated['kode_depo']
                    && $user->canAccessDepotRow($wave->kode_depo, $wave->nama_depo),
                422,
                'Semua wave harus satu minggu dan satu depo dengan sesi.'
            );
        }

        // Kunci wave: yang sudah masuk sesi berjalan tidak boleh ditugaskan
        // lagi — verifikasi ganda = koreksi ganda. Di luar transaksi ini hanya
        // fail-fast; pengecekan final diulang di dalam transaksi setelah lock.
        $this->assertWavesUnlocked($waves);

        // Pembuatan sesi + ekspansi item atomik: double-submit tidak boleh
        // menggandakan sesi atas wave yang sama.
        [$session, $itemCount] = DB::transaction(function () use ($validated, $weekStart, $user, $waves): array {
            // Cek ulang sesi berjalan di dalam transaksi (dengan lock) agar
            // dua request bersamaan untuk minggu+depo yang sama tidak lolos
            // sebagai dua sesi paralel.
            $this->assertNoOpenSessionForWeekDepot($weekStart, $validated['kode_depo'], lock: true);

            // Kunci baris wave lalu cek ulang di dalam transaksi: cek di luar
            // transaksi bisa dilewati dua request bersamaan sebelum salah satu
            // menulis item sesi.
            OpnameExpiredWave::whereIn('id', $waves->pluck('id'))->lockForUpdate()->get();
            $this->assertWavesUnlocked($waves);

            $session = OpnameExpiredSession::create([
                'week_start' => $weekStart->toDateString(),
                'week_end' => $weekStart->copy()->endOfWeek(Carbon::SUNDAY)->toDateString(),
                'kode_depo' => $validated['kode_depo'],
                'nama_depo' => $validated['nama_depo'] ?? null,
                'assigned_to' => $validated['assigned_to'],
                'status' => OpnameExpiredSession::STATUS_OPEN,
                'notes' => $validated['notes'] ?? null,
                'created_by' => $user->id,
            ]);

            // Aturan: item sesi berbutir per batch (satu wave berisi N batch =
            // N verifikasi). Baris warisan tanpa label tetap dibuat dengan
            // batch null — labelnya terbit susulan saat verifikasi pertama.
            // Hitung sumber sekali untuk semua wave (bukan per wave) supaya
            // sesi ratusan baris tidak memicu query berat berulang.
            $service = app(OpnameExpiredService::class);
            $sourcesByWave = $service->waveSourceItemsFor($waves);
            $itemCount = 0;
            foreach ($waves as $wave) {
                $sources = $sourcesByWave[$wave->id] ?? collect();

                if ($sources->isEmpty()) {
                    OpnameExpiredSessionItem::firstOrCreate([
                        'session_id' => $session->id,
                        'wave_id' => $wave->id,
                        'batch_id' => null,
                    ]);
                    $itemCount++;

                    continue;
                }

                foreach ($sources as $source) {
                    $batch = $source->batch ?? $source->verifiedBatch;
                    OpnameExpiredSessionItem::firstOrCreate([
                        'session_id' => $session->id,
                        'wave_id' => $wave->id,
                        'batch_id' => $batch?->id,
                    ]);
                    $itemCount++;
                }
            }

            return [$session, $itemCount];
        });

        return response()->json([
            'message' => "Sesi opname dibuat ({$itemCount} verifikasi).",
            'data' => $session->load(['assignee', 'items.wave', 'items.batch']),
        ], 201);
    }

    public function show(Request $request, OpnameExpiredSession $session): JsonResponse
    {
        $this->authorizeSession($request, $session);

        // `items.verifier` sengaja tidak dimuat: kedua klien hanya membaca
        // kolom verified_by/verified_via pada baris, bukan objek verifier.
        $session->load(['assignee', 'creator', 'submitter', 'decider', 'items.wave', 'items.batch']);

        // Qty acuan per batch (sistem) agar petugas tahu angka pembanding
        // tiap label: satu query per sumber, bukan N+1. `receiving` ikut
        // eager-loaded karena accessor tanggal_penerimaan jatuh ke sana untuk
        // baris tanpa tanggal terima manual — tanpa itu tiap baris memicu
        // query tersendiri (LazyLoadingViolationException di dev/test).
        // Satu helper payload dipakai show() DAN verifyItem(): klien mobile
        // men-patch baris dari response verify, jadi bentuknya harus identik
        // dengan baris di detail (label batch, acuan, konteks terima, dll).
        $batches = $session->items->map->batch->filter()->unique('id')->values();
        [$byReceiving, $bySj, $adjustments] = $this->itemLookups($batches);
        $byBatchNumber = $this->batchesByNumber($session->items);
        $items = $session->items
            ->map(fn (OpnameExpiredSessionItem $item): array => $this->itemPayload($item, $session, $byReceiving, $bySj, $adjustments, $byBatchNumber))
            ->all();

        // Bangun envelope dari atribut saja: toArray() akan menyusun ulang
        // seluruh relasi item (mentah) yang lalu ditimpa $items di bawah —
        // kerja ganda yang sia-sia untuk sesi beribu-ribu baris.
        $data = $session->attributesToArray();
        foreach (['assignee', 'creator', 'submitter', 'decider'] as $relation) {
            $data[$relation] = $session->$relation?->toArray();
        }
        $data['items'] = $items;
        // Momen penghitungan selesai (verifikasi baris terakhir) — dipakai
        // UI untuk menampilkan durasi mulai→selesai opname.
        $data['finished_at'] = $session->items
            ->pluck('verified_at')
            ->filter()
            ->max()
            ?->toISOString();

        return response()->json(['data' => $data]);
    }

    public function start(Request $request, OpnameExpiredSession $session): JsonResponse
    {
        $this->authorizeSession($request, $session);
        $this->authorizeSessionWorker($session, $request->user(), ['Mulai sesi']);

        $session = DB::transaction(function () use ($session) {
            $locked = OpnameExpiredSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->status === OpnameExpiredSession::STATUS_OPEN, 422, 'Sesi sudah dimulai.');

            $locked->update([
                'status' => OpnameExpiredSession::STATUS_IN_PROGRESS,
                'started_at' => now(),
            ]);

            // Bekukan qty sistem tepat saat sesi mulai: Receiving yang masuk
            // setelah titik ini tidak boleh mengubah pembanding opname.
            app(OpnameExpiredService::class)->freezeSessionSnapshots($locked);

            return $locked;
        });

        return response()->json([
            'message' => 'Sesi dimulai.',
            'data' => $this->sessionSummary($session->fresh()),
        ]);
    }

    public function verifyItem(Request $request, OpnameExpiredSession $session, OpnameExpiredSessionItem $item, OpnameExpiredService $service): JsonResponse
    {
        $this->authorizeSession($request, $session);
        $this->authorizeSessionWorker($session, $request->user(), ['Menghitung fisik']);

        abort_unless($item->session_id === $session->id, 404);
        // Alur baku: sesi harus dimulai dulu (Mulai Sesi) sebelum input
        // lapangan. OPEN = belum dikerjakan; penghitungan saat OPEN membikin
        // langkah "Mulai Sesi" jadi kosmetik dan status sesi tak akurat.
        abort_unless($session->acceptsCounting(), 422, 'Penghitungan hanya bisa saat sesi berjalan atau revisi — klik "Mulai Sesi" dulu.');

        $validated = $request->validate([
            'qty_fisik_crt' => 'required|numeric|min:0',
            'qty_fisik_pcs' => 'nullable|numeric|min:0',
            'condition' => ['nullable', 'string', 'max:32', Rule::in(ReceivingItem::CONDITIONS)],
            // Proses disposisi (LANJUT/RETUR/DISPOSAL) tidak lagi menjadi
            // bagian alur hitung — field tetap diterima bila client lampau
            // mengirimnya, namun tidak diminta dari petugas. Koreksi
            // pengurangan tetap menunggu validasi BLC di /approve.
            'disposition' => ['nullable', 'string', Rule::in(OpnameExpiredSessionItem::DISPOSITIONS())],
            'notes' => 'nullable|string',
            'photo' => 'nullable|image|max:10240',
            // Base praktik: scan dulu, input qty kemudian. Identifikasi
            // manual hanya fallback label rusak — wajib tercatat.
            'identified_via' => 'required|string|in:scan,manual',
        ]);

        $qtyCrt = (float) $validated['qty_fisik_crt'];
        $qtyPcs = isset($validated['qty_fisik_pcs']) ? (float) $validated['qty_fisik_pcs'] : 0.0;
        $isMarkedEmpty = $qtyCrt === 0.0 && $qtyPcs === 0.0;

        if ($isMarkedEmpty) {
            if (filled($validated['disposition'] ?? null)) {
                throw ValidationException::withMessages([
                    'disposition' => ['Disposisi tidak berlaku saat fisik 0 (tandai habis) — tidak ada barang untuk ditindaklanjuti.'],
                ]);
            }
            $validated['disposition'] = null;
        }

        if (in_array($validated['condition'] ?? null, ReceivingItem::CONDITIONS_REQUIRING_PHOTO, true) && empty($item->photo) && ! $request->hasFile('photo')) {
            throw ValidationException::withMessages([
                'photo' => ['Foto wajib disertakan untuk kondisi barang ini.'],
            ]);
        }

        $data = $validated;
        if ($request->hasFile('photo')) {
            if ($item->photo) {
                EvidenceStorage::delete($item->photo);
            }
            $data['photo'] = EvidenceStorage::putFile($request->file('photo'), 'validation-photos');
        }

        // Sesi yang sedang REVISI kembali berjalan saat item pertama
        // diperbaiki: petugas berputar kembali melalui siklus yang sama.
        if ($session->status === OpnameExpiredSession::STATUS_REVISI) {
            $this->reopenAfterRevision($session, $request->user());
        }

        $result = $service->verifySessionItem($item, $data, $request->user());

        // Setiap perubahan hitungan membatalkan penanda "input selesai" —
        // penanda harus selalu menggambarkan kondisi baris terkini.
        if ($session->input_completed_at !== null) {
            $session->update(['input_completed_at' => null]);
        }

        // Kembalikan bentuk item yang SAMA dengan show() plus ringkasan sesi
        // terbaru: mobile memakai keduanya untuk patch state tanpa mengunduh
        // ulang detail (label batch & acuan tidak boleh hilang, status REVISI
        // harus berubah jadi IN_PROGRESS setelah baris pertama diperbaiki).
        $session->refresh();
        $item->refresh()->load(['wave', 'batch']);
        $batches = collect([$item->batch])->filter()->values();
        [$byReceiving, $bySj, $adjustments] = $this->itemLookups($batches);
        $byBatchNumber = $this->batchesByNumber(collect([$item]));

        return response()->json([
            'message' => "Baris terhitung ({$result['batches_issued']} label diterbitkan).",
            'data' => array_merge($result, [
                'item' => $this->itemPayload($item, $session, $byReceiving, $bySj, $adjustments, $byBatchNumber),
                'session' => $this->sessionSummary($session),
            ]),
        ]);
    }

    /**
     * Penanda ringan dari petugas: semua baris sudah dihitung. Tidak mengubah
     * status dan tidak menjalankan koreksi — web yang memvalidasi.
     */
    public function markInputComplete(Request $request, OpnameExpiredSession $session): JsonResponse
    {
        $this->authorizeSession($request, $session);
        $this->authorizeSessionWorker($session, $request->user(), ['Menandai input selesai']);

        app(OpnameSessionLifecycleService::class)->markInputComplete($session, $request->user());

        return response()->json([
            'message' => 'Input ditandai selesai — menunggu validasi dari web.',
            'data' => $this->sessionSummary($session->fresh()),
        ]);
    }

    public function approve(Request $request, OpnameExpiredSession $session): JsonResponse
    {
        $this->authorizeSession($request, $session);

        app(OpnameSessionLifecycleService::class)->approve($session, $request->user());

        return response()->json([
            'message' => 'Sesi disetujui — koreksi wave berlaku.',
            'data' => $this->sessionSummary($session->fresh()),
        ]);
    }

    public function revise(Request $request, OpnameExpiredSession $session): JsonResponse
    {
        $this->authorizeSession($request, $session);

        $validated = $request->validate([
            'reason' => 'required|string|min:5',
        ]);

        app(OpnameSessionLifecycleService::class)->revise($session, $request->user(), $validated['reason']);

        return response()->json([
            'message' => 'Sesi dikembalikan ke petugas untuk revisi.',
            'data' => $this->sessionSummary($session->fresh()),
        ]);
    }

    /**
     * Setelah revisi: item pertama yang diperbaiki mengembalikan sesi ke
     * run (IN_PROGRESS). Kolom keputusan revisi dicatat di decision_note —
     * riwayat lengkap ada di ApprovalHistory.
     */
    private function reopenAfterRevision(OpnameExpiredSession $session, User $actor): void
    {
        DB::transaction(function () use ($session, $actor): void {
            $locked = OpnameExpiredSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->status === OpnameExpiredSession::STATUS_REVISI, 422, 'Sesi tidak sedang dalam tahap revisi.');
            abort_unless($locked->assigned_to === $actor->id, 403, 'Hanya petugas yang ditugaskan yang dapat merevisi.');

            $locked->update(['status' => OpnameExpiredSession::STATUS_IN_PROGRESS]);
        });
    }

    /**
     * Ganti petugas sesi (oleh pembuat sesi, saat sesi belum tuntas) — sesi
     * terjebak di petugas yang keluar/mutasi tidak lagi menggantung wave.
     */
    public function assign(Request $request, OpnameExpiredSession $session): JsonResponse
    {
        $this->authorizeSession($request, $session);

        $validated = $request->validate([
            'assigned_to' => 'required|exists:users,id',
        ]);

        abort_unless($session->created_by === $request->user()->id, 403, 'Hanya pembuat sesi yang dapat mengganti petugas.');
        abort_unless($session->isOpen(), 422, 'Sesi sudah selesai atau dibatalkan.');

        $newOfficer = User::findOrFail($validated['assigned_to']);
        abort_unless($newOfficer->kode_depo === $session->kode_depo, 422, 'Petugas pengganti harus dari depo yang sama dengan sesi.');
        abort_unless($newOfficer->status === 'active', 422, 'Petugas pengganti harus akun aktif.');

        DB::transaction(function () use ($session, $newOfficer): void {
            OpnameExpiredSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
            $session->update(['assigned_to' => $newOfficer->id]);
        });

        return response()->json([
            'message' => 'Petugas sesi diperbarui.',
            'data' => $session->fresh()->load('assignee'),
        ]);
    }

    public function cancel(Request $request, OpnameExpiredSession $session): JsonResponse
    {
        $this->authorizeSession($request, $session);
        $this->authorizeSessionWorker($session, $request->user(), ['Membatalkan sesi'], allowCreated: true);

        $validated = $request->validate(['notes' => 'nullable|string']);

        $session = DB::transaction(function () use ($session, $validated) {
            $locked = OpnameExpiredSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->isOpen(), 422, 'Sesi sudah selesai atau dibatalkan.');

            $locked->update([
                'status' => OpnameExpiredSession::STATUS_CANCELLED,
                'notes' => $validated['notes'] ?? $locked->notes,
                'completed_at' => now(),
            ]);

            $this->emailService->send(
                'opname_expired',
                'cancelled',
                $locked,
                new OpnameExpiredNotification('cancelled', substr((string) $locked->week_start, 0, 10), [[
                    'kode_depo' => $locked->kode_depo,
                    'nama_depo' => $locked->nama_depo,
                    'total' => 0,
                    'validated' => 0,
                    'submitted' => false,
                ]]),
                $locked->kode_depo
            );

            return $locked;
        });

        return response()->json([
            'message' => 'Sesi dibatalkan.',
            'data' => $session->fresh(),
        ]);
    }

    /**
     * Tambah wave susulan ke sesi berjalan (wave minggu+depo sama yang
     * belum masuk sesi berjalan mana pun). Diekspansi ke batch seperti store.
     */
    public function addWaves(Request $request, OpnameExpiredSession $session, OpnameExpiredService $service): JsonResponse
    {
        $this->authorizeSession($request, $session);
        $this->authorizeSessionWorker($session, $request->user(), ['Menambah wave'], allowCreated: true);

        $validated = $request->validate([
            'wave_ids' => 'required|array|min:1|max:'.self::MAX_WAVES_PER_REQUEST.'|distinct',
            'wave_ids.*' => 'integer|exists:opname_expired_waves,id',
        ]);

        $user = $request->user();
        $waves = OpnameExpiredWave::whereIn('id', $validated['wave_ids'])->get();
        abort_if($waves->isEmpty(), 422, 'Wave tidak ditemukan.');
        $added = 0;

        DB::transaction(function () use ($user, $session, $waves, $service, &$added): void {
            // Kunci sesi + cek ulang status di dalam transaksi: approval/
            // cancel bersamaan tidak boleh menyisipkan item ke sesi yang
            // sudah tutup.
            $lockedSession = OpnameExpiredSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
            abort_unless($lockedSession->isOpen(), 422, 'Sesi sudah selesai atau dibatalkan.');

            // Kunci baris wave lalu cek ulang: dua penambahan bersamaan atas
            // wave yang sama terserialisasi sehingga cek "sedang berjalan"
            // tidak bisa dilewati.
            OpnameExpiredWave::whereIn('id', $waves->pluck('id'))->lockForUpdate()->get();

            // Validasi minggu/depo/akses sebelum cek kunci dan sebelum
            // menghitung sumber: wave campuran harus gagal dengan alasan yang
            // tepat, bukan "sedang berjalan di sesi lain".
            foreach ($waves as $wave) {
                abort_unless(
                    Carbon::parse($wave->week_start)->toDateString() === Carbon::parse($session->week_start)->toDateString()
                        && $wave->kode_depo === $session->kode_depo
                        && $user->canAccessDepotRow($wave->kode_depo, $wave->nama_depo),
                    422,
                    "Wave {$wave->kode_barang} tidak satu minggu/depo dengan sesi."
                );
            }

            $this->assertWavesUnlocked($waves);
            $sourcesByWave = $service->waveSourceItemsFor($waves);

            foreach ($waves as $wave) {
                $sources = $sourcesByWave[$wave->id] ?? collect();

                if ($sources->isEmpty()) {
                    OpnameExpiredSessionItem::firstOrCreate([
                        'session_id' => $session->id,
                        'wave_id' => $wave->id,
                        'batch_id' => null,
                    ]);
                    $added++;

                    continue;
                }

                foreach ($sources as $source) {
                    $batch = $source->batch ?? $source->verifiedBatch;
                    OpnameExpiredSessionItem::firstOrCreate([
                        'session_id' => $session->id,
                        'wave_id' => $wave->id,
                        'batch_id' => $batch?->id,
                    ]);
                    $added++;
                }
            }

            // Wave yang ditambahkan setelah sesi berjalan juga harus dibekukan
            // saat ditambahkan — bukan mengikuti qty live di tengah hitung.
            // Sesi OPEN akan dibekukan serentak saat /start.
            if ($lockedSession->status !== OpnameExpiredSession::STATUS_OPEN) {
                $service->freezeSessionSnapshots($lockedSession, true);
            }
        });

        return response()->json([
            'message' => "Ditambahkan {$added} verifikasi ke sesi.",
            'data' => $this->sessionSummary($session->fresh()),
        ]);
    }

    /**
     * Satu sesi berjalan per minggu+depo. Dipanggil di luar transaksi untuk
     * fail-fast dan di dalam transaksi dengan lock untuk menutup race dua
     * request bersamaan yang memilih wave berbeda.
     */
    private function assertNoOpenSessionForWeekDepot(Carbon $weekStart, string $kodeDepo, bool $lock = false): void
    {
        $query = OpnameExpiredSession::query()
            ->where('week_start', $weekStart->toDateString())
            ->where('kode_depo', $kodeDepo)
            ->whereIn('status', OpnameExpiredSession::OPEN_STATUSES)
            ->select('id');

        if ($lock) {
            $query->lockForUpdate();
        }

        abort_if(
            $query->first() !== null,
            422,
            'Sesi opname untuk minggu dan depo ini masih berjalan. Tambahkan baris ke sesi tersebut atau selesaikan dulu.'
        );
    }

    /**
     * Pastikan tidak ada wave yang sedang berjalan di sesi lain (belum
     * tutup definitif). Dipanggil dua kali: di luar transaksi sebagai
     * fail-fast dan di dalam transaksi setelah baris wave dikunci, supaya
     * dua request bersamaan tidak sama-sama lolos (TOCTOU) dan menugaskan
     * wave yang sama dua kali — verifikasi ganda = koreksi ganda.
     *
     * @param  Collection<int, OpnameExpiredWave>  $waves
     */
    private function assertWavesUnlocked(Collection $waves): void
    {
        if ($waves->isEmpty()) {
            return;
        }

        // Satu query untuk semua wave; loop exists() per wave membuat sesi
        // ratusan baris melakukan ratusan query hanya untuk cek kunci.
        $locked = OpnameExpiredSessionItem::query()
            ->with('wave:id,kode_barang')
            ->whereIn('wave_id', $waves->pluck('id'))
            ->whereHas('session', fn ($q) => $q->whereIn('status', OpnameExpiredSession::OPEN_STATUSES))
            ->first();

        abort_if(
            $locked,
            422,
            'Wave '.($locked?->wave?->kode_barang ?? $locked?->wave_id).' sedang berjalan di sesi lain.'
        );
    }

    /**
     * Riwayat transisi sesi (append-only) untuk audit trail UI. Memakai
     * ApprovalHistory yang sama dengan modul biaya.
     */
    public function history(Request $request, OpnameExpiredSession $session): JsonResponse
    {
        $this->authorizeSession($request, $session);

        $histories = ApprovalHistory::with('actor')
            ->where('subject_type', $session::class)
            ->where('subject_id', $session->id)
            ->orderBy('id')
            ->get();

        return response()->json(['data' => $histories]);
    }

    /**
     * Peta batch_number → Batch untuk baris carried yang tidak punya relasi
     * `batch_id`. Satu query untuk semua sesi, bukan N+1 per baris export.
     *
     * @param  Collection<int, OpnameExpiredSessionItem>  $items
     * @return Collection<string, Batch>
     */
    private function batchesByNumber(Collection $items): Collection
    {
        $numbers = $items
            ->flatMap(fn (OpnameExpiredSessionItem $item): array => $item->wave?->batch_numbers ?? [])
            ->filter()
            ->unique()
            ->values();

        return $numbers->isEmpty()
            ? collect()
            : Batch::query()->whereIn('batch_number', $numbers->all())->get()->keyBy('batch_number');
    }

    /**
     * Muat sumber qty acuan untuk sekumpulan batch dalam tiga query, bukan
     * satu query per baris. `receiving` ikut eager-loaded karena accessor
     * tanggal_penerimaan jatuh ke sana untuk baris validasi SJ tanpa tanggal
     * terima manual.
     *
     * @param  Collection<int, Batch>  $batches
     * @return array{0: Collection, 1: Collection, 2: Collection}
     */
    private function itemLookups(Collection $batches): array
    {
        $byReceiving = ReceivingItem::with('receiving')
            ->whereIn('id', $batches->pluck('receiving_item_id')->filter()->all())
            ->get()->keyBy('id');
        $bySj = ReceivingItem::with('receiving')
            ->whereIn('sj_validation_item_id', $batches->pluck('sj_validation_item_id')->filter()->all())
            ->get()->keyBy('sj_validation_item_id');
        $adjustments = OpnameExpiredAdjustment::query()
            ->whereIn('batch_id', $batches->pluck('id')->all())
            ->whereNotNull('approved_at')
            ->selectRaw('batch_id, COALESCE(SUM(qty_crt), 0) as crt, COALESCE(SUM(qty_pcs), 0) as pcs')
            ->groupBy('batch_id')
            ->get()
            ->keyBy('batch_id');

        return [$byReceiving, $bySj, $adjustments];
    }

    /**
     * Payload satu baris verifikasi — sumber kebenaran tunggal untuk show()
     * dan verifyItem(). Field turunan (acuan, umur simpan, konteks terima)
     * harus sama di kedua endpoint supaya patch state lokal tidak menghilang-
     * kan label batch atau angka pembanding di layar petugas.
     *
     * @param  Collection<int, ReceivingItem>  $byReceiving
     * @param  Collection<int, ReceivingItem>  $bySj
     * @param  Collection<int, object>  $adjustments
     * @param  Collection<string, Batch>  $byBatchNumber
     * @return array<string, mixed>
     */
    private function itemPayload(
        OpnameExpiredSessionItem $item,
        OpnameExpiredSession $session,
        Collection $byReceiving,
        Collection $bySj,
        Collection $adjustments,
        Collection $byBatchNumber,
    ): array {
        $source = $item->batch
            ? ($item->batch->receiving_item_id
                ? ($byReceiving[$item->batch->receiving_item_id] ?? null)
                : ($bySj[$item->batch->sj_validation_item_id] ?? null))
            : null;

        // Aksesor tanggal_penerimaan berupa string (fallback scan-time untuk
        // baris validasi SJ) — ambil 10 digit pertama.
        $tanggalTerima = $source?->tanggal_penerimaan;
        $tanggalTerima = is_string($tanggalTerima)
            ? substr($tanggalTerima, 0, 10)
            : $tanggalTerima?->toDateString();

        // Baris carried (stok bawaan minggu lalu tanpa ledger batch baru)
        // tidak punya sumber; tanggal terima tetap bisa diambil dari wave agar
        // export sesi tidak menampilkan kolom kosong tanpa alasan.
        $tanggalTerima ??= $item->wave?->tanggal_penerimaan?->toDateString();

        // Identitas batch untuk export sesi: batch fisik bila ada, selain itu
        // nomor batch yang tercatat di wave (carried stock). Barcode ikut
        // dicari lewat nomor batch agar kolom export tidak kosong.
        $batchNumbers = $item->wave?->batch_numbers ?? [];
        $batchNumber = $item->batch?->batch_number
            ?? ($batchNumbers !== [] ? implode(', ', $batchNumbers) : null);

        $barcodeLabel = $item->batch?->barcode_label;
        if ($barcodeLabel === null && $batchNumbers !== []) {
            $barcodeLabel = collect($batchNumbers)
                ->map(fn (string $number): ?string => $byBatchNumber[$number]?->barcode_label)
                ->filter()
                ->implode(', ') ?: null;
        }

        $diterimaMingguIni = false;
        if ($tanggalTerima !== null && $session->week_start && $session->week_end) {
            $diterimaMingguIni = Carbon::parse($tanggalTerima)->startOfDay()
                ->between(
                    Carbon::parse($session->week_start)->startOfDay(),
                    Carbon::parse($session->week_end)->startOfDay(),
                );
        }

        // Umur simpan dirancang saat terima (expired − terima); sisa hari
        // hidup dihitung terhadap hari ini, bukan angka statis saat generate.
        $umurSimpan = null;
        $sisaHariItem = null;
        $expiredBatch = $source?->expired_date?->toDateString();
        if ($expiredBatch !== null) {
            $expiredDay = Carbon::parse($expiredBatch)->startOfDay();
            if ($tanggalTerima !== null) {
                $terimaDay = Carbon::parse($tanggalTerima)->startOfDay();
                $umurSimpan = $expiredDay < $terimaDay
                    ? -(int) $terimaDay->diffInDays($expiredDay)
                    : (int) $terimaDay->diffInDays($expiredDay);
            }
            $today = Carbon::today();
            $sisaHariItem = $expiredDay < $today
                ? -(int) $today->diffInDays($expiredDay)
                : (int) $today->diffInDays($expiredDay);
        }

        $adjustment = $item->batch_id ? ($adjustments[$item->batch_id] ?? null) : null;
        $adjustmentCrt = (float) ($adjustment->crt ?? 0);
        $adjustmentPcs = (float) ($adjustment->pcs ?? 0);

        $opnameService = app(OpnameExpiredService::class);
        $factor = $opnameService->conversionFactorFor($item->batch, $item->wave);
        $expectedCrt = $item->qty_sistem_crt !== null
            ? (float) $item->qty_sistem_crt
            : ($source ? (float) $source->actual_qty + $adjustmentCrt : null);
        // `expected_pcs` = keping LEPAS di luar karton, bukan total keping.
        $expectedPcs = $item->qty_sistem_pcs !== null
            ? (float) $item->qty_sistem_pcs
            : ($source
                ? $opnameService->loosePcs(
                    (float) $source->actual_qty + $adjustmentCrt,
                    $source->qty_pcs !== null ? (float) $source->qty_pcs + $adjustmentPcs : $adjustmentPcs,
                    $factor,
                )
                : null);
        $expectedTotalPcs = $expectedPcs !== null && $factor !== null && $factor > 0
            ? round((float) ($expectedCrt ?? 0) * $factor + $expectedPcs, 2)
            : $expectedPcs;

        return array_merge($item->toArray(), [
            'expected_crt' => $expectedCrt,
            'expected_pcs' => $expectedPcs,
            'expected_total_pcs' => $expectedTotalPcs,
            'snapshot_frozen' => $item->qty_sistem_crt !== null,
            'tanggal_penerimaan' => $tanggalTerima,
            // Kolom eksplisit untuk export: jangan biarkan user menebak
            // apakah batch/barcode/tanggal memang tidak ada atau rusak.
            'batch_number' => $batchNumber,
            'barcode_label' => $barcodeLabel,
            'condition_terima' => $source?->condition,
            'selisih_terima' => $source
                ? (float) $source->actual_qty - (float) $source->expected_qty
                : null,
            'umur_simpan_hari' => $umurSimpan,
            'sisa_hari' => $sisaHariItem,
            'diterima_minggu_ini' => $diterimaMingguIni,
            'composite_unit' => app(OpnameExpiredService::class)->compositeUnit(
                (string) $item->kode_barang,
            ),
        ]);
    }

    /**
     * Ringkasan sesi untuk response aksi: seluruh atribut sesi (status,
     * penanda waktu, catatan keputusan) tanpa items + wave + batch. Klien
     * memakainya untuk menyinkronkan state lokal; detail lengkap tetap
     * di GET /{session} yang dipanggil sekali saat membuka sesi.
     */
    private function sessionSummary(OpnameExpiredSession $session): array
    {
        return $session->attributesToArray();
    }

    private function authorizeSession(Request $request, OpnameExpiredSession $session): void
    {
        abort_unless(
            $request->user()->canAccessDepotRow($session->kode_depo, $session->nama_depo),
            403,
            'Anda tidak memiliki akses ke data ini.'
        );
    }

    /**
     * Pemisahan tugas: aksi mengerjakan sesi (mulai, hitung, kirim,
     * batalkan, tambah wave) hanya boleh oleh petugas yang ditugaskan —
     * kecuali pembuat sesi untuk aksi administratif, bila diizinkan.
     *
     * @param  array<int, string>  $actions
     */
    private function authorizeSessionWorker(OpnameExpiredSession $session, User $user, array $actions, bool $allowCreated = false): void
    {
        if ($session->assigned_to === $user->id) {
            return;
        }

        if ($allowCreated && $session->created_by === $user->id) {
            return;
        }

        abort(403, implode('/', $actions).' hanya oleh petugas yang ditugaskan'.($allowCreated ? ' atau pembuat sesi.' : '.'));
    }
}
