<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\GateTransaction;
use App\Models\Npn;
use App\Models\OpnameExpiredWave;
use App\Models\Receiving;
use App\Models\ReceivingItem;
use App\Models\RencanaKirim;
use App\Models\SjValidation;
use App\Models\SjValidationExtraItem;
use App\Models\StandarisasiTumpukan;
use App\Models\StandarUmurProduk;
use App\Models\User;
use App\Models\UserActivityLog;
use App\Support\LikePattern;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function activity(Request $request): JsonResponse
    {
        $days = min(max($request->integer('days', 30), 7), 90);
        $since = now()->subDays($days - 1)->startOfDay();
        $depotInput = trim((string) $request->input('kode_depo', ''));
        $depot = $request->user()->isDepotScoped()
            ? null
            : ($depotInput === '' ? null : $depotInput);
        // Satu definisi scope dipakai ulang oleh agregasi harian, modul, dan
        // total agar filter depo tidak bisa berbeda antar potongan respons.
        $activityQuery = function () use ($request, $since, $depot) {
            return UserActivityLog::query()
                ->where('occurred_at', '>=', $since)
                ->whereHas('user', fn ($query) => $query->forUserDepot($request->user())
                    ->when($depot, fn ($q) => $q->where('users.kode_depo', $depot)));
        };

        $logs = $activityQuery()
            ->selectRaw(
                'DATE(occurred_at) as date, COUNT(*) as requests, '
                .'COUNT(DISTINCT user_id) as active_users, '
                ."SUM(CASE WHEN method = 'LOGIN' THEN 1 ELSE 0 END) as logins"
            )
            ->groupBy('date')
            ->orderBy('date')
            ->get()
            ->keyBy('date');

        $daily = collect(range(0, $days - 1))->map(function (int $offset) use ($since, $logs): array {
            $date = $since->copy()->addDays($offset)->toDateString();
            $row = $logs->get($date);

            return [
                'date' => $date,
                'requests' => (int) ($row->requests ?? 0),
                'active_users' => (int) ($row->active_users ?? 0),
                'logins' => (int) ($row->logins ?? 0),
            ];
        })->values();

        // Klasifikasi modul dilakukan di SQL agar tetap ringan untuk 90 hari.
        // Satu definisi dipakai ulang oleh agregasi modul & riwayat aktivitas.
        $moduleCase = $this->activityModuleCaseSql();

        $topModules = $activityQuery()
            ->selectRaw("{$moduleCase} as module, COUNT(*) as total")
            ->groupByRaw('module')
            ->orderByDesc('total')
            ->limit(8)
            ->get()
            ->map(fn ($row): array => [
                'module' => (string) $row->module,
                'requests' => (int) $row->total,
            ])
            ->values();

        $topUsers = User::query()
            ->forUserDepot($request->user())
            ->when($depot, fn ($query) => $query->where('users.kode_depo', $depot))
            // Akun admin_master disembunyikan dari daftar user paling aktif.
            // Metrik total tetap menghitung seluruh aktivitas sistem.
            ->where('level', '!=', 'admin_master')
            ->where('status', 'active')
            ->whereHas('activityLogs', fn ($query) => $query->where('occurred_at', '>=', $since))
            ->withCount(['activityLogs as usage_count' => fn ($query) => $query->where('occurred_at', '>=', $since)])
            ->orderByDesc('usage_count')
            ->limit(5)
            ->get(['id', 'full_name', 'email', 'level'])
            ->map(fn (User $user): array => [
                'id' => $user->id,
                'name' => $user->full_name ?: $user->email,
                'level' => $user->level,
                'requests' => (int) $user->usage_count,
            ])
            ->values();

        return response()->json([
            'data' => [
                'from' => $since->toDateString(),
                'to' => now()->toDateString(),
                'days' => $days,
                'daily' => $daily,
                'top_users' => $topUsers,
                'top_modules' => $topModules,
                'totals' => [
                    'activities' => (int) $daily->sum('requests'),
                    'logins' => (int) $daily->sum('logins'),
                    'active_users' => (int) $activityQuery()->distinct()->count('user_id'),
                    'peak_active_users' => (int) $daily->max('active_users'),
                ],
            ],
        ]);
    }

    /**
     * Feed aktivitas terbaru untuk panel real-time (dipolling klien).
     *
     * `after_id` membuat polling hanya mengambil baris baru. Akun admin_master
     * selalu disembunyikan dari daftar, sesuai kebutuhan operasional.
     */
    public function liveActivity(Request $request): JsonResponse
    {
        $limit = min(max($request->integer('limit', 30), 1), 50);
        $afterId = max($request->integer('after_id', 0), 0);
        $depotInput = trim((string) $request->input('kode_depo', ''));
        $depot = $request->user()->isDepotScoped()
            ? null
            : ($depotInput === '' ? null : $depotInput);

        $events = UserActivityLog::query()
            ->with(['user:id,full_name,email,level,kode_depo,nama_depo'])
            ->whereHas('user', fn ($query) => $query->forUserDepot($request->user())
                ->where('level', '!=', 'admin_master')
                ->when($depot, fn ($q) => $q->where('users.kode_depo', $depot)))
            ->when($afterId > 0, fn ($query) => $query->where('id', '>', $afterId))
            ->orderByDesc('id')
            ->limit($limit)
            ->get(['id', 'user_id', 'method', 'route', 'occurred_at', 'ip_address', 'user_agent', 'device_name'])
            ->map(function (UserActivityLog $log): array {
                $user = $log->user;

                return [
                    'id' => $log->id,
                    'user_id' => $log->user_id,
                    'user_name' => $user->full_name ?: $user->email,
                    'level' => $user->level,
                    'kode_depo' => $user->kode_depo,
                    'nama_depo' => $user->nama_depo,
                    'method' => $log->method,
                    'route' => $log->route,
                    'module' => $this->activityModule($log->route),
                    'action' => $this->activityAction($log->method, $log->route),
                    'ip_address' => $log->ip_address,
                    'user_agent' => $log->user_agent,
                    'device_name' => $log->device_name,
                    'occurred_at' => $log->occurred_at->toIso8601String(),
                ];
            })
            ->values();

        return response()->json([
            'data' => [
                'events' => $events,
                'server_time' => now()->toIso8601String(),
            ],
        ]);
    }

    /**
     * Riwayat aktivitas lengkap (berhalaman) untuk halaman "Riwayat Aktivitas".
     *
     * Mencakup aksi web & mobile, termasuk LOGIN/LOGOUT. Scope depo mengikuti
     * user yang login: user depo hanya melihat aktivitas deponya, user global
     * (depot.view_all) boleh memfilter satu depo lewat `kode_depo`.
     */
    public function history(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'module' => 'nullable|string|max:50',
            'search' => 'nullable|string|max:100',
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date',
            'kode_depo' => 'nullable|string|max:20',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $user = $request->user();
        $depotInput = trim((string) ($validated['kode_depo'] ?? ''));
        $depot = $user->isDepotScoped() ? null : ($depotInput === '' ? null : $depotInput);
        $moduleCase = $this->activityModuleCaseSql();

        $query = UserActivityLog::query()
            ->with(['user:id,full_name,email,level,kode_depo,nama_depo'])
            ->whereHas('user', fn ($query) => $query->forUserDepot($user)
                ->when($depot, fn ($q) => $q->where('users.kode_depo', $depot)))
            ->when(! empty($validated['module']), fn ($query) => $query->whereRaw(
                "({$moduleCase}) = ?",
                [$validated['module']]
            ))
            ->when(! empty($validated['date_from']), fn ($query) => $query->where(
                'occurred_at',
                '>=',
                $request->date('date_from')->startOfDay()
            ))
            ->when(! empty($validated['date_to']), fn ($query) => $query->where(
                'occurred_at',
                '<=',
                $request->date('date_to')->endOfDay()
            ));

        if (! empty($validated['search'])) {
            $like = LikePattern::contains($validated['search']);
            $query->where(function ($query) use ($like): void {
                $query->whereRaw('LOWER(route) LIKE ? ESCAPE ?', [$like, '\\'])
                    ->orWhereHas('user', function ($userQuery) use ($like): void {
                        $userQuery->whereRaw('LOWER(full_name) LIKE ? ESCAPE ?', [$like, '\\'])
                            ->orWhereRaw('LOWER(email) LIKE ? ESCAPE ?', [$like, '\\']);
                    });
            });
        }

        $perPage = min(max((int) ($validated['per_page'] ?? 25), 1), 100);
        $logs = $query->orderByDesc('id')->paginate($perPage);

        $logs->getCollection()->transform(function (UserActivityLog $log): array {
            $actor = $log->user;

            return [
                'id' => $log->id,
                'user_id' => $log->user_id,
                'user_name' => $actor?->full_name ?: ($actor?->email ?? 'Sistem'),
                'level' => $actor?->level,
                'kode_depo' => $actor?->kode_depo,
                'nama_depo' => $actor?->nama_depo,
                'method' => $log->method,
                'route' => $log->route,
                'module' => $this->activityModule($log->route),
                'action' => $this->activityAction($log->method, $log->route),
                'ip_address' => $log->ip_address,
                'user_agent' => $log->user_agent,
                'device_name' => $log->device_name,
                'occurred_at' => $log->occurred_at?->toIso8601String(),
            ];
        });

        return response()->json($logs);
    }

    /**
     * Ringkasan dashboard dalam satu request: total + tren per modul,
     * alert kedaluwarsa & approval, flag kualitas data, SLA, dan aktivitas terbaru.
     *
     * Filter `kode_depo` opsional hanya berlaku untuk user global
     * (user depo otomatis ter-scope ke deponya sendiri).
     */
    public function summary(Request $request): JsonResponse
    {
        $user = $request->user();
        $depot = $this->depotCode($request);
        $can = fn (string $perm): bool => $user->hasPermission($perm);
        $week = now()->subDays(7);

        $totals = [];
        $new7d = [];
        $modules = [
            'rencana_kirim' => 'rencana_kirim.view',
            'gate' => 'gate.view',
            'penerimaan' => 'penerimaan.view',
            'receiving' => 'receiving.view',
            'sj_validation' => 'sj_validation.view',
            'npn' => 'npn.view',
            'standar_umur' => 'standar_umur.view',
            'standarisasi' => 'standarisasi.view',
        ];
        // Rencana tiba (ETA) yang ditentukan planner — dipakai BLC/user lain
        // untuk mengetahui kedatangan tanpa menunggu gate check-in.
        $incoming = ['today' => 0, 'tomorrow' => 0, 'overdue' => 0];
        if ($can('rencana_kirim.view')) {
            try {
                $incomingQuery = RencanaKirim::query()
                    ->whereNotIn('status', ['COMPLETED', 'CANCELLED'])
                    ->when($depot, fn ($q) => $q->where('kode_depo', $depot))
                    ->when(! $depot && $user->isDepotScoped(), fn ($q) => $user->applyDepotFilter($q, 'kode_depo'));

                $incoming['today'] = (clone $incomingQuery)
                    ->whereDate('eta_date', now()->toDateString())->count();
                $incoming['tomorrow'] = (clone $incomingQuery)
                    ->whereDate('eta_date', now()->addDay()->toDateString())->count();
                $incoming['overdue'] = (clone $incomingQuery)
                    ->whereDate('eta_date', '<', now()->toDateString())
                    ->whereNull('checked_in_at')
                    ->count();
            } catch (\Exception $e) {
                \Log::warning('Dashboard incoming ETA aggregate failed', [
                    'error' => $e->getMessage(), 'user' => $user->id ?? null, 'depot' => $depot,
                ]);
            }
        }

        foreach ($modules as $key => $perm) {
            if (! $can($perm)) {
                continue;
            }
            try {
                // Satu query agregat untuk total + tren 7 hari, bukan dua count
                // terpisah (memangkas jumlah query dashboard per request).
                $aggregate = (clone $this->moduleQuery($key, $depot, $user))
                    ->selectRaw('COUNT(*) as total, SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END) as new_7d', [$week])
                    ->toBase()
                    ->first();
                $totals[$key] = (int) ($aggregate ? $aggregate->total : 0);
                $new7d[$key] = (int) ($aggregate ? $aggregate->new_7d : 0);
            } catch (\Exception $e) {
                $totals[$key] = 0;
                $new7d[$key] = 0;
                \Log::warning('Dashboard aggregate failed for '.$key, [
                    'error' => $e->getMessage(),
                    'user' => $user->id ?? null,
                    'depot' => $depot,
                ]);
            }
        }

        $alerts = [
            'expired_kritis' => 0,
            'expired_total' => 0,
            'standarisasi_pending' => 0,
            'extra_item_pending' => 0,
        ];
        if ($can('standarisasi.view')) {
            $alerts['standarisasi_pending'] = $this->moduleQuery('standarisasi', $depot, $user)
                ->where('standarisasi_tumpukan.status', 'pending')->count();
        }

        // Barang luar rencana menunggu keputusan planner — kartu dashboard.
        // Angka = jumlah BARANG (baris), bukan jumlah sesi; depot mengikuti
        // depo rencana kirim dari sesi validasinya.
        if ($can('sj_validation.approve')) {
            $extraPending = SjValidationExtraItem::query()
                ->where('status', 'PENDING')
                ->whereHas('validation.rencanaKirim', function ($q) use ($user, $depot) {
                    if ($user->isDepotScoped()) {
                        $q->forUserDepot($user);
                    } else {
                        $q->when($depot, fn ($s) => $s->where('kode_depo', $depot));
                    }
                });
            $alerts['extra_item_pending'] = $extraPending->count();
        }
        $opnameAtRisk = null;
        if ($can('opname.view')) {
            $waveQuery = OpnameExpiredWave::query();
            if ($user->isDepotScoped()) {
                $user->applyDepotFilter($waveQuery, 'kode_depo');
            } elseif ($depot) {
                $waveQuery->where('kode_depo', $depot);
            }
            $latestWeek = (clone $waveQuery)->orderByDesc('week_start')->value('week_start');
            if ($latestWeek) {
                $weekQuery = (clone $waveQuery)->where('week_start', $latestWeek);
                $alerts['expired_kritis'] = (clone $weekQuery)->where('status_ini', 'KRITIS')->count();
                $alerts['expired_total'] = (clone $weekQuery)->whereIn('status_ini', ['KRITIS', 'EXPIRED'])->count();

                // Kuantitas berisiko (PCS/CRT), bukan sekadar jumlah baris —
                // sinyal utama operator opname. Satu agregat, bukan per-status.
                $risk = (clone $weekQuery)
                    ->toBase()
                    ->selectRaw(
                        "COALESCE(SUM(CASE WHEN status_ini = 'KRITIS' THEN 1 ELSE 0 END), 0) as kritis_rows, "
                        ."COALESCE(SUM(CASE WHEN status_ini = 'EXPIRED' THEN 1 ELSE 0 END), 0) as expired_rows, "
                        .'COALESCE(SUM(COALESCE(qty_ini_pcs, 0) + COALESCE(qty_koreksi_pcs, 0)), 0) as pcs, '
                        .'COALESCE(SUM(COALESCE(qty_ini_crt, 0) + COALESCE(qty_koreksi_crt, 0)), 0) as crt'
                    )
                    ->first();
                $opnameAtRisk = [
                    'week_start' => (string) $latestWeek,
                    'kritis_rows' => (int) $risk->kritis_rows,
                    'expired_rows' => (int) $risk->expired_rows,
                    'pcs' => (float) $risk->pcs,
                    'crt' => (float) $risk->crt,
                ];
            }
        }

        $quality = ['npn_no_volume' => 0, 'npn_no_umur' => 0];
        if ($can('npn.view')) {
            $noVolume = Npn::where('szStatus', 'EXISTING')
                ->where(fn ($q) => $q->whereNull('decVolume')->orWhere('decVolume', 0)
                    ->orWhereNull('SAPdecUom')->orWhere('SAPdecUom', 0));
            $noUmur = Npn::where('npn.szStatus', 'EXISTING')
                ->leftJoin('standar_umur_produk as s', 's.material', '=', 'npn.SAPszProductId')
                ->whereNull('s.id');
            $quality['npn_no_volume'] = $noVolume->count();
            $quality['npn_no_umur'] = $noUmur->count();
        }

        $sla = [
            'avg_gate_to_receiving_hours' => null,
            'avg_unload_hours' => null,
            'sj_open_count' => 0,
            'sj_oldest_days' => null,
            'rk_checked_in_count' => 0,
            'rk_checked_in_oldest_days' => null,
        ];
        if ($can('receiving.view')) {
            $pairs = Receiving::query()
                ->where('receivings.created_at', '>=', now()->subDays(30))
                ->when($depot, fn ($q) => $q->whereHas('rencanaKirim', fn ($rk) => $rk->where('kode_depo', $depot)))
                ->with('rencanaKirim')
                ->limit(500)
                ->get(['id', 'rencana_kirim_id', 'actual_start_time', 'actual_end_time', 'created_at']);
            // Acuan benar: check-in (checked_in_at / scan_time gate) → selesai bongkar
            // (actual_end_time). Bukan gate_transaction_id yang sering kosong.
            $minutes = $pairs
                ->map(fn (Receiving $r) => $r->actual_end_time && $r->rencanaKirim?->checked_in_at
                    ? abs((int) $r->actual_end_time->diffInMinutes($r->rencanaKirim->checked_in_at))
                    : null)
                ->filter(fn ($m) => $m !== null);
            $unload = $pairs
                ->map(fn (Receiving $r) => $r->actual_end_time && $r->actual_start_time
                    ? abs((int) $r->actual_end_time->diffInMinutes($r->actual_start_time))
                    : null)
                ->filter(fn ($m) => $m !== null);
            $sla['avg_gate_to_receiving_hours'] = $minutes->isNotEmpty() ? round($minutes->avg() / 60, 1) : null;
            $sla['avg_unload_hours'] = $unload->isNotEmpty() ? round($unload->avg() / 60, 1) : null;
        }
        if ($can('sj_validation.view')) {
            $openSj = SjValidation::query()
                ->where('status', 'IN_PROGRESS')
                ->when($depot, fn ($q) => $q->whereHas('rencanaKirim', fn ($rk) => $rk->where('kode_depo', $depot)));
            $sla['sj_open_count'] = (clone $openSj)->count();
            $oldest = (clone $openSj)->min('created_at');
            $sla['sj_oldest_days'] = $oldest ? (int) now()->diffInDays($oldest) : null;
        }

        // WIP terbuka: RK yang sudah masuk gate tapi belum diverifikasi.
        // Umur dihitung dari checked_in_at (fallback created_at) agar gate
        // lama tidak tersembunyi hanya karena status masih CHECKED_IN.
        if ($can('rencana_kirim.view')) {
            $rkCheckedIn = RencanaKirim::query()
                ->where('status', 'CHECKED_IN')
                ->when($depot, fn ($q) => $q->where('kode_depo', $depot));
            $rkAgg = $rkCheckedIn->toBase()
                ->selectRaw('COUNT(*) as c, MIN(COALESCE(checked_in_at, created_at)) as oldest')
                ->first();
            $sla['rk_checked_in_count'] = (int) $rkAgg->c;
            $sla['rk_checked_in_oldest_days'] = $rkAgg->oldest
                ? max(0, (int) floor((now()->getTimestamp() - strtotime((string) $rkAgg->oldest)) / 86400))
                : null;
        }

        // Selisih qty inbound (ledger receiving_items): sinyal kualitas
        // penerimaan, bukan hanya jumlah dokumen.
        $inboundSelisih = ['items' => 0, 'kurang' => 0, 'lebih' => 0];
        if ($can('receiving.view')) {
            $selisihQuery = ReceivingItem::query()
                ->whereNotNull('selisih_qty')
                ->where('selisih_qty', '!=', 0);
            if ($user->isDepotScoped()) {
                $selisihQuery->whereHas('receiving.rencanaKirim', fn ($q) => $q->forUserDepot($user));
            } elseif ($depot) {
                $selisihQuery->whereHas('receiving.rencanaKirim', fn ($q) => $q->where('kode_depo', $depot));
            }
            $selisih = $selisihQuery->toBase()->selectRaw(
                'COUNT(*) as c,'
                .' SUM(CASE WHEN selisih_qty < 0 THEN 1 ELSE 0 END) as kurang,'
                .' SUM(CASE WHEN selisih_qty > 0 THEN 1 ELSE 0 END) as lebih'
            )->first();
            $inboundSelisih = [
                'items' => (int) $selisih->c,
                'kurang' => (int) $selisih->kurang,
                'lebih' => (int) $selisih->lebih,
            ];
        }

        $recent = [];
        if ($can('rencana_kirim.view') || $can('sj_validation.view') || $can('standarisasi.view') || $can('receiving.view')) {
            $recent = $this->recentActivity($user, $depot, $can);
        }

        // Dua window tren dalam satu query: 0-7 hari vs 7-14 hari lalu.
        $activity = UserActivityLog::query()
            ->where('occurred_at', '>=', $week->copy()->subDays(7))
            ->whereHas('user', fn ($query) => $query->forUserDepot($user))
            ->selectRaw(
                'SUM(CASE WHEN occurred_at >= ? THEN 1 ELSE 0 END) as current_7d, '
                .'SUM(CASE WHEN occurred_at < ? THEN 1 ELSE 0 END) as prev_7d',
                [$week, $week]
            )
            ->toBase()
            ->first();
        $activityNow = (int) ($activity->current_7d ?? 0);
        $activityPrev = (int) ($activity->prev_7d ?? 0);

        return response()->json([
            'data' => [
                'depot' => $depot,
                'totals' => $totals,
                'new_7d' => $new7d,
                'incoming' => $incoming,
                'alerts' => $alerts,
                'opname_at_risk' => $opnameAtRisk,
                'quality' => $quality,
                'sla' => $sla,
                'inbound_selisih' => $inboundSelisih,
                'recent' => $recent,
                'activity_trend' => ['current_7d' => $activityNow, 'prev_7d' => $activityPrev],
            ],
        ]);
    }

    /**
     * Kode depo untuk filter: user depo terkunci ke deponya,
     * user global boleh kirim kode_depo atau null (= semua depo).
     */
    private function depotCode(Request $request): ?string
    {
        $user = $request->user();
        if ($user->isDepotScoped()) {
            // Scoped user sudah difilter lewat forUserDepot/applyDepotFilter
            // (bisa satu depot, banyak depot, atau seluruh depot region).
            return null;
        }
        $value = trim((string) $request->input('kode_depo', ''));

        return $value === '' ? null : $value;
    }

    /**
     * Query dasar per modul untuk total & tren, sudah ter-scope depo.
     *
     * @return Builder
     */
    private function moduleQuery(string $key, ?string $depot, User $user)
    {
        $scoped = $user->isDepotScoped();
        $rkScope = function ($q) use ($user, $depot, $scoped) {
            if ($scoped) {
                $q->whereHas('rencanaKirim', fn ($rk) => $rk->forUserDepot($user));
            }
            if ($depot) {
                $q->whereHas('rencanaKirim', fn ($rk) => $rk->where('kode_depo', $depot));
            }

            return $q;
        };

        return match ($key) {
            'rencana_kirim' => RencanaKirim::query()
                ->when($scoped, fn ($q) => $q->forUserDepot($user))
                ->when($depot, fn ($q) => $q->where('kode_depo', $depot)),
            'gate' => $rkScope(GateTransaction::query()),
            'penerimaan' => ReceivingItem::where('source', ReceivingItem::SOURCE_VALIDASI)
                ->when($scoped, fn ($q) => $q->where(fn ($qq) => $qq
                    ->whereIn('receiving_items.kode_depo', $user->depot_codes)
                    ->orWhereHas('receiving.rencanaKirim', fn ($r) => $r->forUserDepot($user))))
                ->when($depot, fn ($q) => $q->where('receiving_items.kode_depo', $depot)),
            'receiving' => $rkScope(Receiving::query()),
            'sj_validation' => $rkScope(SjValidation::query()),
            'npn' => Npn::query(),
            'standar_umur' => StandarUmurProduk::query(),
            'standarisasi' => StandarisasiTumpukan::query()
                ->when($scoped, fn ($q) => $q->forUserDepot($user))
                ->when($depot, fn ($q) => $q->where('standarisasi_tumpukan.kode_depo', $depot)),
        };
    }

    /**
     * Aktivitas bisnis terbaru lintas modul (bukan hit API mentah).
     *
     * @return list<array{type: string, title: string, subtitle: string, href: string, at: string}>
     */
    private function recentActivity(User $user, ?string $depot, callable $can): array
    {
        $items = [];

        if ($can('rencana_kirim.view')) {
            $rows = RencanaKirim::query()
                ->when($user->isDepotScoped(), fn ($q) => $q->forUserDepot($user))
                ->when($depot, fn ($q) => $q->where('kode_depo', $depot))
                ->orderByDesc('updated_at')->limit(3)
                ->get(['id', 'po_transporter', 'status', 'nama_depo', 'updated_at']);
            foreach ($rows as $row) {
                $items[] = [
                    'type' => 'Rencana Kirim',
                    'title' => $row->po_transporter ?: "#{$row->id}",
                    'subtitle' => trim(($row->status ?? '').' • '.($row->nama_depo ?? ''), ' •'),
                    'href' => '/rencana-kirim',
                    'at' => $row->updated_at?->toIso8601String(),
                ];
            }
        }

        if ($can('sj_validation.view')) {
            $rows = SjValidation::query()
                ->when($depot, fn ($q) => $q->whereHas('rencanaKirim', fn ($rk) => $rk->where('kode_depo', $depot)))
                ->with(['rencanaKirim:id,po_transporter'])
                ->orderByDesc('updated_at')->limit(3)
                ->get(['id', 'rencana_kirim_id', 'status', 'updated_at']);
            foreach ($rows as $row) {
                $items[] = [
                    'type' => 'Validasi SJ',
                    'title' => $row->rencanaKirim?->po_transporter ?: "Validasi #{$row->id}",
                    'subtitle' => (string) ($row->status ?? ''),
                    'href' => '/validasi-sj',
                    'at' => $row->updated_at?->toIso8601String(),
                ];
            }
        }

        if ($can('standarisasi.view')) {
            $rows = StandarisasiTumpukan::query()->forUserDepot($user)
                ->when($depot, fn ($q) => $q->where('standarisasi_tumpukan.kode_depo', $depot))
                ->with(['npn:id,szShortDescription,szNickName'])
                ->orderByDesc('standarisasi_tumpukan.updated_at')->limit(3)
                ->get(['id', 'npn_id', 'status', 'updated_at']);
            foreach ($rows as $row) {
                $items[] = [
                    'type' => 'Standarisasi',
                    'title' => $row->npn?->szShortDescription ?: $row->npn?->szNickName ?: "Item #{$row->id}",
                    'subtitle' => (string) ($row->status ?? ''),
                    'href' => '/standarisasi',
                    'at' => $row->updated_at?->toIso8601String(),
                ];
            }
        }

        if ($can('receiving.view')) {
            $rows = Receiving::query()
                ->when($depot, fn ($q) => $q->whereHas('rencanaKirim', fn ($rk) => $rk->where('kode_depo', $depot)))
                ->with(['rencanaKirim:id,po_transporter'])
                ->orderByDesc('updated_at')->limit(3)
                ->get(['id', 'rencana_kirim_id', 'status', 'updated_at']);
            foreach ($rows as $row) {
                $items[] = [
                    'type' => 'Receiving',
                    'title' => $row->rencanaKirim?->po_transporter ?: "Receiving #{$row->id}",
                    'subtitle' => (string) ($row->status ?? ''),
                    'href' => '/receiving',
                    'at' => $row->updated_at?->toIso8601String(),
                ];
            }
        }

        usort($items, fn ($a, $b) => strcmp($b['at'] ?? '', $a['at'] ?? ''));

        return array_slice($items, 0, 8);
    }

    /**
     * Ekspresi SQL klasifikasi modul. Satu definisi dipakai agregasi dashboard
     * dan filter riwayat aktivitas agar labelnya tidak pernah berbeda.
     *
     * Normalisasi hyphen route path (mis. `standar-umur`, `sj-validation`)
     * agar pola modul sama untuk route name (underscore) dan path (hyphen).
     * Urutan CASE penting: modul spesifik lebih dulu, auth paling akhir supaya
     * route login/logout tidak jatuh ke "Lainnya".
     */
    private function activityModuleCaseSql(): string
    {
        $routeKey = "REPLACE(LOWER(COALESCE(route, '')), '-', '_')";

        return "CASE
            WHEN {$routeKey} LIKE '%report%' THEN 'Laporan'
            WHEN {$routeKey} LIKE '%rencana%' THEN 'Rencana Kirim'
            WHEN {$routeKey} LIKE '%gate%' THEN 'Gate Check'
            WHEN {$routeKey} LIKE '%penerimaan%' THEN 'Penerimaan'
            WHEN {$routeKey} LIKE '%receiving%' THEN 'Receiving'
            WHEN {$routeKey} LIKE '%validasi%' OR {$routeKey} LIKE '%sj_validation%' THEN 'Validasi SJ'
            WHEN {$routeKey} LIKE '%npn%' THEN 'NPN'
            WHEN {$routeKey} LIKE '%standar_umur%' THEN 'Standar Umur'
            WHEN {$routeKey} LIKE '%standarisasi%' THEN 'Standarisasi'
            WHEN {$routeKey} LIKE '%opname%' THEN 'Opname Expired'
            WHEN {$routeKey} LIKE '%biaya%' THEN 'Biaya'
            WHEN {$routeKey} LIKE '%role%' THEN 'Role & Permission'
            WHEN {$routeKey} LIKE '%user%' THEN 'Pengguna'
            WHEN {$routeKey} LIKE '%dashboard%' THEN 'Dashboard'
            WHEN method IN ('LOGIN', 'LOGOUT') OR {$routeKey} LIKE '%login%' OR {$routeKey} LIKE '%logout%' THEN 'Login & Logout'
            ELSE 'Lainnya'
        END";
    }

    /**
     * Label modul untuk feed real-time. Urutannya harus sama dengan
     * activityModuleCaseSql() agar angka agregat dan feed memakai istilah yang
     * konsisten.
     */
    private function activityModule(?string $route): string
    {
        $key = str_replace('-', '_', strtolower((string) $route));

        return match (true) {
            str_contains($key, 'report') => 'Laporan',
            str_contains($key, 'rencana') => 'Rencana Kirim',
            str_contains($key, 'gate') => 'Gate Check',
            str_contains($key, 'penerimaan') => 'Penerimaan',
            str_contains($key, 'receiving') => 'Receiving',
            str_contains($key, 'validasi') || str_contains($key, 'sj_validation') => 'Validasi SJ',
            str_contains($key, 'npn') => 'NPN',
            str_contains($key, 'standar_umur') => 'Standar Umur',
            str_contains($key, 'standarisasi') => 'Standarisasi',
            str_contains($key, 'opname') => 'Opname Expired',
            str_contains($key, 'biaya') => 'Biaya',
            str_contains($key, 'role') => 'Role & Permission',
            str_contains($key, 'user') => 'Pengguna',
            str_contains($key, 'dashboard') => 'Dashboard',
            str_contains($key, 'login') || str_contains($key, 'logout') => 'Login & Logout',
            default => 'Lainnya',
        };
    }

    /**
     * Ubah method + route menjadi kalimat yang bisa dibaca pengguna, mis.
     * "Menyetujui Biaya" atau "Check-in Rencana Kirim".
     */
    private function activityAction(string $method, ?string $route): string
    {
        $method = strtoupper($method);
        $key = str_replace('-', '_', strtolower((string) $route));

        if ($method === 'LOGIN' || str_contains($key, 'login')) {
            return 'Login ke sistem';
        }

        if ($method === 'LOGOUT' || str_contains($key, 'logout')) {
            return 'Logout dari sistem';
        }

        $module = $this->activityModule($route);

        return match (true) {
            str_contains($key, 'checkin') => 'Check-in '.$module,
            str_contains($key, 'approve') => 'Menyetujui '.$module,
            str_contains($key, 'reject') => 'Menolak '.$module,
            str_contains($key, 'submit') => 'Mengirim '.$module,
            str_contains($key, 'scan') => 'Scan '.$module,
            str_contains($key, 'generate') => 'Generate '.$module,
            str_contains($key, 'import') => 'Mengimpor '.$module,
            str_contains($key, 'export') => 'Mengekspor '.$module,
            str_contains($key, 'template') => 'Mengunduh template '.$module,
            str_contains($key, 'print') || str_contains($key, 'label') => 'Mencetak '.$module,
            $method === 'GET' => 'Melihat '.$module,
            in_array($method, ['PUT', 'PATCH'], true) => 'Mengubah '.$module,
            $method === 'DELETE' => 'Menghapus '.$module,
            default => 'Memproses '.$module,
        };
    }
}
