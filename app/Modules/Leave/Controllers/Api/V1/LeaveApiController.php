<?php

namespace App\Modules\Leave\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\Leave\Models\LeavePeriod;
use App\Modules\Leave\Models\LeaveType;
use App\Modules\Leave\Models\EmployeeLeave;
use App\Modules\Leave\Models\LeavePolicy;
use App\Modules\Leave\Models\LeaveChangeRequest;
use App\Modules\Employee\Models\Employee;
use App\Modules\Leave\Services\LeaveRequestService;
use App\Modules\Leave\Services\LeaveRecapService;
use App\Modules\Leave\Exports\LeaveRequestsExport;
use App\Modules\Leave\Exports\LeaveBalancesExport;
use App\Modules\Leave\Exports\LeaveRecapExport;
use App\Modules\Organization\Models\Company;
use App\Modules\Payroll\Models\PayPeriod;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;

class LeaveApiController extends Controller
{
    protected $leaveService;

    public function __construct(LeaveRequestService $leaveService)
    {
        $this->leaveService = $leaveService;
    }

    /**
     * Get list of leave requests
     */
    public function index(Request $request)
    {
        $query = LeaveRequest::with(['employee.department', 'leaveType', 'leavePeriod', 'documents'])->orderBy('created_at', 'desc');

        $user = Auth::user();
        $roles = $user->roles->pluck('name')->toArray();
        $isHr = !empty(array_intersect($roles, ['superadmin', 'hrmanager', 'hr_manager', 'hr', 'hrbranch']));

        if (!$isHr) {
            // Jika punya employee profile terkait, filter hanya data miliknya.
            if (isset($user->employee_id)) {
                $query->where('employee_id', $user->employee_id);
            } else {
                $query->whereHas('employee', function($q) use ($user) {
                    $q->where('user_id', $user->id);
                });
            }
        }

        if ($request->filled('leave_period_id')) {
            $period = LeavePeriod::find($request->leave_period_id);
            if ($period) {
                $query->where(function ($q) use ($period) {
                    $q->whereBetween('start_date', [$period->start_date, $period->end_date])
                      ->orWhereBetween('end_date', [$period->start_date, $period->end_date])
                      ->orWhere(function ($sq) use ($period) {
                          $sq->where('start_date', '<=', $period->start_date)
                             ->where('end_date', '>=', $period->end_date);
                      });
                });
            }
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->whereHas('employee', function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('nip', 'like', "%{$search}%");
            });
        }

        // Calculate stats
        $statsQuery = LeaveRequest::query();
        if (!$isHr) {
            if (isset($user->employee_id)) {
                $statsQuery->where('employee_id', $user->employee_id);
            } else {
                $statsQuery->whereHas('employee', function($q) use ($user) {
                    $q->where('user_id', $user->id);
                });
            }
        }
        if ($request->filled('leave_period_id')) {
            $period = LeavePeriod::find($request->leave_period_id);
            if ($period) {
                $statsQuery->where(function ($q) use ($period) {
                    $q->whereBetween('start_date', [$period->start_date, $period->end_date])
                      ->orWhereBetween('end_date', [$period->start_date, $period->end_date])
                      ->orWhere(function ($sq) use ($period) {
                          $sq->where('start_date', '<=', $period->start_date)
                             ->where('end_date', '>=', $period->end_date);
                      });
                });
            }
        }

        $stats = [
            'total' => (clone $statsQuery)->count(),
            'pending' => (clone $statsQuery)->where('status', 'pending')->count(),
            'approved' => (clone $statsQuery)->where('status', 'approved')->count(),
            'rejected' => (clone $statsQuery)->where('status', 'rejected')->count(),
            'cancelled' => (clone $statsQuery)->where('status', 'cancelled')->count(),
        ];

        $paginated = $query->paginate(15);

        return response()->json([
            'paginated' => $paginated,
            'stats' => $stats
        ]);
    }

    /**
     * Submit new leave request
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'employee_id' => 'required|exists:employees,id',
            'leave_type_id' => 'required|exists:leave_types,id',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
            'days_requested' => 'required|integer|min:1',
            'reason' => 'nullable|string',
            'note' => 'nullable|array',
        ]);

        try {
            $leaveRequest = $this->leaveService->submitRequest($validated);
            return response()->json(['message' => 'Pengajuan cuti berhasil disubmit', 'data' => $leaveRequest], 201);
        } catch (\Exception $e) {
            return response()->json(['message' => $e->getMessage()], 400);
        }
    }

    /**
     * Approve & Print: langsung simpan approved + potong saldo + return data untuk cetak
     * Hanya HR/Admin. Tidak ada flow pending.
     */
    public function approveAndPrint(Request $request)
    {
        $validated = $request->validate([
            'employee_id'    => 'required|exists:employees,id',
            'leave_type_id'  => 'required|exists:leave_types,id',
            'start_date'     => 'required|date',
            'end_date'       => 'required|date|after_or_equal:start_date',
            'days_requested' => 'required|integer|min:1',
            'reason'         => 'nullable|string',
            'note'           => 'nullable|array',
        ]);

        try {
            $leaveRequest = $this->leaveService->approveAndPrintRequest($validated, Auth::user());
            $leaveRequest->load(['employee.department', 'employee.position', 'leaveType', 'leavePeriod']);

            return response()->json([
                'message' => 'Pengajuan cuti disetujui & siap cetak.',
                'data'    => $leaveRequest,
            ]);
        } catch (\Exception $e) {
            return response()->json(['message' => $e->getMessage()], 400);
        }
    }

    /**
     * Print form cuti — return HTML siap window.print()
     */
    public function printForm($id)
    {
        $leaveRequest = LeaveRequest::with([
            'employee.department', 'employee.position', 'leaveType', 'leavePeriod'
        ])->findOrFail($id);

        // Sisa cuti diambil langsung dari leave_request->sisa_cuti
        $sisaCuti = $leaveRequest->sisa_cuti;

        $company  = Company::first();
        $logoUrl  = null;
        if ($company && $company->logo_path) {
            $logoUrl = asset('storage/' . $company->logo_path);
        }

        $html = view('leave.print-form', [
            'request'   => $leaveRequest,
            'sisaCuti'  => $sisaCuti,
            'tglEfektif'=> now()->format('d/m/Y'),
            'noDokumen' => $this->generateNoDokumen($leaveRequest),
            'company'   => $company,
            'logoUrl'   => $logoUrl,
        ])->render();

        return response($html);
    }

    /**
     * Generate nomor dokumen format: nomor_surat / SPc / KUS / bulan_romawi / tahun
     * nomor_surat = count leave_requests di periode aktif + 1
     */
    private function generateNoDokumen($leaveRequest)
    {
        // Hitung total leave_requests di periode aktif
        $activePeriod = LeavePeriod::where('status', 'active')->orderBy('start_date', 'desc')->first();
        $nomorSurat = 1;
        if ($activePeriod) {
            $nomorSurat = LeaveRequest::where('leave_period_id', $activePeriod->id)->count() + 1;
        }

        $romawi = ['', 'I','II','III','IV','V','VI','VII','VIII','IX','X','XI','XII'];
        $bulan  = $romawi[(int) now()->format('m')];
        $tahun  = now()->format('Y');

        return "{$nomorSurat} / SPc / KUS / {$bulan} / {$tahun}";
    }

    /**
     * Update leave request (only pending ones)
     */
    public function update(Request $request, $id)
    {
        $validated = $request->validate([
            'employee_id' => 'required|exists:employees,id',
            'leave_type_id' => 'required|exists:leave_types,id',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
            'days_requested' => 'required|integer|min:1',
            'reason' => 'nullable|string',
        ]);

        $leaveRequest = LeaveRequest::findOrFail($id);

        try {
            $result = $this->leaveService->updateRequest($leaveRequest, $validated);
            return response()->json(['message' => 'Pengajuan cuti berhasil diupdate', 'data' => $result]);
        } catch (\Exception $e) {
            return response()->json(['message' => $e->getMessage()], 400);
        }
    }

    /**
     * Approve leave request
     */
    public function approve(Request $request, $id)
    {
        $leaveRequest = LeaveRequest::findOrFail($id);

        try {
            $result = $this->leaveService->approveRequest($leaveRequest, Auth::user());
            return response()->json(['message' => 'Pengajuan cuti disetujui', 'data' => $result]);
        } catch (\Exception $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }
    }

    /**
     * Reject leave request
     */
    public function reject(Request $request, $id)
    {
        $validated = $request->validate([
            'rejection_reason' => 'required|string'
        ]);

        $leaveRequest = LeaveRequest::findOrFail($id);

        try {
            $result = $this->leaveService->rejectRequest($leaveRequest, Auth::user(), $validated['rejection_reason']);
            return response()->json(['message' => 'Pengajuan cuti ditolak', 'data' => $result]);
        } catch (\Exception $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }
    }

    /**
     * Cancel leave request
     */
    public function cancel(Request $request, $id)
    {
        $leaveRequest = LeaveRequest::findOrFail($id);

        try {
            $result = $this->leaveService->cancelRequest($leaveRequest, Auth::user());
            return response()->json(['message' => 'Pengajuan cuti dibatalkan dan kuota dikembalikan', 'data' => $result]);
        } catch (\Exception $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }
    }

    /**
     * Bulk approve leave requests
     */
    public function bulkApprove(Request $request)
    {
        $validated = $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'required|integer|exists:leave_requests,id',
        ]);

        $user = Auth::user();
        $success = 0;
        $failed = [];

        foreach ($validated['ids'] as $id) {
            try {
                $leaveRequest = LeaveRequest::findOrFail($id);
                $this->leaveService->approveRequest($leaveRequest, $user);
                $success++;
            } catch (\Exception $e) {
                $failed[] = ['id' => $id, 'error' => $e->getMessage()];
            }
        }

        return response()->json([
            'message' => "{$success} pengajuan disetujui" . (count($failed) > 0 ? ', ' . count($failed) . ' gagal' : ''),
            'success_count' => $success,
            'failed' => $failed,
        ]);
    }

    /**
     * Bulk reject leave requests
     */
    public function bulkReject(Request $request)
    {
        $validated = $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'required|integer|exists:leave_requests,id',
            'rejection_reason' => 'required|string',
        ]);

        $user = Auth::user();
        $success = 0;
        $failed = [];

        foreach ($validated['ids'] as $id) {
            try {
                $leaveRequest = LeaveRequest::findOrFail($id);
                $this->leaveService->rejectRequest($leaveRequest, $user, $validated['rejection_reason']);
                $success++;
            } catch (\Exception $e) {
                $failed[] = ['id' => $id, 'error' => $e->getMessage()];
            }
        }

        return response()->json([
            'message' => "{$success} pengajuan ditolak" . (count($failed) > 0 ? ', ' . count($failed) . ' gagal' : ''),
            'success_count' => $success,
            'failed' => $failed,
        ]);
    }

    /**
     * Bulk cancel leave requests
     */
    public function bulkCancel(Request $request)
    {
        $validated = $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'required|integer|exists:leave_requests,id',
        ]);

        $user = Auth::user();
        $success = 0;
        $failed = [];

        foreach ($validated['ids'] as $id) {
            try {
                $leaveRequest = LeaveRequest::findOrFail($id);
                $this->leaveService->cancelRequest($leaveRequest, $user);
                $success++;
            } catch (\Exception $e) {
                $failed[] = ['id' => $id, 'error' => $e->getMessage()];
            }
        }

        return response()->json([
            'message' => "{$success} pengajuan dibatalkan" . (count($failed) > 0 ? ', ' . count($failed) . ' gagal' : ''),
            'success_count' => $success,
            'failed' => $failed,
        ]);
    }

    /**
     * Get list of leave change requests
     */
    public function indexChangeRequests(Request $request)
    {
        $query = LeaveChangeRequest::with(['leaveRequest.employee.department', 'leaveRequest.leaveType'])->orderBy('created_at', 'desc');

        $user = Auth::user();
        $roles = $user->roles->pluck('name')->toArray();
        $isHr = !empty(array_intersect($roles, ['superadmin', 'hrmanager', 'hr_manager', 'hr', 'hrbranch']));

        if (!$isHr) {
            if (isset($user->employee_id)) {
                $query->whereHas('leaveRequest', function($q) use ($user) {
                    $q->where('employee_id', $user->employee_id);
                });
            } else {
                $query->whereHas('leaveRequest.employee', function($q) use ($user) {
                    $q->where('user_id', $user->id);
                });
            }
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $paginated = $query->paginate(15);
        return response()->json(['paginated' => $paginated]);
    }

    /**
     * Store a new change request
     */
    public function storeChangeRequest(Request $request, $id)
    {
        $validated = $request->validate([
            'new_start_date' => 'required|date',
            'new_end_date' => 'required|date|after_or_equal:new_start_date',
            'new_days_requested' => 'required|integer|min:1',
            'reason' => 'required|string',
        ]);

        $originalRequest = LeaveRequest::findOrFail($id);

        try {
            $changeRequest = $this->leaveService->submitChangeRequest($originalRequest, $validated, Auth::user());
            return response()->json(['message' => 'Pengajuan perubahan cuti berhasil disubmit', 'data' => $changeRequest], 201);
        } catch (\Exception $e) {
            return response()->json(['message' => $e->getMessage()], 400);
        }
    }

    /**
     * Approve change request
     */
    public function approveChangeRequest(Request $request, $id)
    {
        $changeRequest = LeaveChangeRequest::findOrFail($id);

        try {
            $result = $this->leaveService->approveChangeRequest($changeRequest, Auth::user());
            return response()->json(['message' => 'Perubahan cuti disetujui', 'data' => $result]);
        } catch (\Exception $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }
    }

    /**
     * Reject change request
     */
    public function rejectChangeRequest(Request $request, $id)
    {
        $validated = $request->validate([
            'rejection_reason' => 'required|string'
        ]);

        $changeRequest = LeaveChangeRequest::findOrFail($id);

        try {
            $result = $this->leaveService->rejectChangeRequest($changeRequest, Auth::user(), $validated['rejection_reason']);
            return response()->json(['message' => 'Perubahan cuti ditolak', 'data' => $result]);
        } catch (\Exception $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }
    }

    /**
     * Get employee leave balances for a period
     */
    public function balances(Request $request)
    {
        $periodId = $request->input('leave_period_id');
        if (!$periodId) {
            $activePeriod = LeavePeriod::where('status', 'active')->first();
            $periodId = $activePeriod ? $activePeriod->id : null;
        }

        if (!$periodId) {
            return response()->json(['data' => []]);
        }

        $records = EmployeeLeave::with(['employee.department', 'leaveType.policy'])
            ->where('leave_period_id', $periodId)
            ->where('transaction_type', 'increment')
            ->orderBy(EmployeeLeave::select('name')
                ->whereColumn('employee_id', 'employee_leaves.employee_id')
                ->from('employees')
                ->limit(1)
            )
            ->get();

        // Kumpulkan total Terpakai per employee + leave_type
        // diambil dari leave_requests berstatus approved untuk tipe CT (Cuti Tahunan)
        $usedMap = LeaveRequest::where('leave_period_id', $periodId)
            ->where('status', 'approved')
            ->whereHas('leaveType', function ($q) {
                $q->where('code', 'CT');
            })
            ->groupBy('employee_id', 'leave_type_id')
            ->selectRaw('employee_id, leave_type_id, SUM(days_requested) as total')
            ->get()
            ->keyBy(fn ($item) => $item->employee_id . '_' . $item->leave_type_id);

        $balances = $records->map(function ($record) use ($usedMap) {
            $key = $record->employee_id . '_' . $record->leave_type_id;
            $used = (float) ($usedMap->get($key)?->total ?? 0);
            $entitlement = (float) ($record->leaveType?->policy?->entitlement_days ?? 0);

            return [
                'employee_id'     => $record->employee_id,
                'employee_name'   => $record->employee->name ?? '-',
                'nip'             => $record->employee->nip ?? '-',
                'department_name' => $record->employee->department?->name ?? '-',
                'leave_type_id'   => $record->leave_type_id,
                'leave_type_name' => $record->leaveType->name ?? '-',
                'entitlement'     => $entitlement,
                'used'            => $used,
                'balance'         => max(0, (float) $record->amount),
            ];
        })->values();

        return response()->json(['data' => $balances]);
    }

    /**
     * Get single employee leave balance — ringan, langsung query spesifik.
     * GET /api/v1/leave/employee-balance?employee_id=X&leave_type_id=Y
     */
    public function employeeBalance(Request $request)
    {
        $validated = $request->validate([
            'employee_id'  => 'required|exists:employees,id',
            'leave_type_id' => 'required|exists:leave_types,id',
        ]);

        $periodId = $request->input('leave_period_id');
        if (!$periodId) {
            $activePeriod = LeavePeriod::where('status', 'active')->orderBy('start_date', 'desc')->first();
            $periodId = $activePeriod ? $activePeriod->id : null;
        }

        if (!$periodId) {
            return response()->json(['data' => ['balance' => 0]]);
        }

        $balance = $this->leaveService->getAvailableBalance(
            $validated['employee_id'],
            $validated['leave_type_id'],
            $periodId
        );

        return response()->json([
            'data' => [
                'employee_id'   => (int) $validated['employee_id'],
                'leave_type_id' => (int) $validated['leave_type_id'],
                'period_id'     => (int) $periodId,
                'balance'       => (float) $balance,
            ]
        ]);
    }

    /**
     * Bulk generate leave quota for a period
     */
    public function generateQuota(Request $request)
    {
        // Pengecekan role HR/Admin
        $user = Auth::user();
        $roles = $user->roles->pluck('name')->toArray();
        $isHr = !empty(array_intersect($roles, ['superadmin', 'hrmanager', 'hr_manager', 'hr', 'hrbranch']));
        if (!$isHr) {
            return response()->json(['message' => 'Anda tidak memiliki akses untuk generate kuota cuti.'], 403);
        }

        $validated = $request->validate([
            'leave_period_id' => 'required|exists:leave_periods,id',
            'leave_policy_id' => 'required|exists:leave_policies,id'
        ]);

        $period = LeavePeriod::findOrFail($validated['leave_period_id']);
        $employees = Employee::orderBy('id', 'asc')->get();
        $policy = LeavePolicy::findOrFail($validated['leave_policy_id']);

        $generatedCount = 0;

        DB::beginTransaction();
        try {
            foreach ($employees as $employee) {
                // Hitung masa kerja
                $yearsOfService = 0;
                if ($employee->join_date) {
                    $yearsOfService = \Carbon\Carbon::parse($employee->join_date)->diffInYears(now());
                }

                // Check if employee meets requirements (e.g. 1 year or more)
                if ($policy->requires_one_year_service && $yearsOfService < 1) {
                    continue;
                }

                // Gunakan firstOrCreate agar atomic (didukung unique constraint di DB)
                try {
                    $employeeLeave = EmployeeLeave::firstOrCreate(
                        [
                            'employee_id' => $employee->id,
                            'leave_type_id' => $policy->leave_type_id,
                            'leave_period_id' => $period->id,
                            'transaction_type' => 'increment',
                            'reference_id' => 0,
                        ],
                        [
                            'amount' => $policy->entitlement_days,
                            'description' => 'Generate Kuota ' . $policy->name,
                            'created_by' => Auth::id(),
                            'updated_by' => Auth::id(),
                        ]
                    );

                    if ($employeeLeave->wasRecentlyCreated) {
                        $generatedCount++;
                    }
                } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
                    // Duplicate entry — skip, already exists (race condition handling)
                    continue;
                }
            }

            // Update status
            $period->update(['is_generated' => true]);

            DB::commit();
            return response()->json([
                'message' => "Kuota cuti berhasil digenerate untuk {$generatedCount} entri."
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['message' => 'Gagal generate kuota: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Daftar karyawan yang sudah genap ≥ 1 tahun masa kerja tetapi BELUM menerima
     * kuota pada periode + kebijakan yang dipilih. Dipakai modal "Tambahkan" di
     * halaman Generate Cuti Tahunan.
     * GET /api/v1/leave/generate-candidates
     */
    public function generateCandidates(Request $request)
    {
        if (!$this->isHrUser()) {
            return response()->json(['message' => 'Anda tidak memiliki akses untuk melihat calon penerima kuota cuti.'], 403);
        }

        $validated = $request->validate([
            'leave_period_id' => 'required|exists:leave_periods,id',
            'leave_policy_id' => 'required|exists:leave_policies,id',
        ]);

        $policy = LeavePolicy::findOrFail($validated['leave_policy_id']);
        $period = LeavePeriod::findOrFail($validated['leave_period_id']);

        // Karyawan yang sudah punya baris kuota (increment) untuk tipe cuti ini
        $received = EmployeeLeave::where('leave_period_id', $period->id)
            ->where('leave_type_id', $policy->leave_type_id)
            ->where('transaction_type', 'increment')
            ->pluck('employee_id')
            ->flip();

        $data = Employee::query()
            ->where('is_active', true)
            ->whereNotNull('join_date')
            ->when($policy->requires_one_year_service, function ($query) {
                $query->whereDate('join_date', '<=', now()->subYear()->toDateString());
            })
            ->orderBy('join_date')
            ->orderBy('name')
            ->get()
            ->reject(fn ($employee) => $received->has($employee->id))
            ->map(function ($employee) {
                $join = \Carbon\Carbon::parse($employee->join_date);
                $months = (int) $join->diffInMonths(now());

                return [
                    'employee_id'       => $employee->id,
                    'name'              => $employee->name,
                    'join_date'         => $join->format('Y-m-d'),
                    'join_date_label'   => $this->formatDateId($join),
                    'months_of_service' => $months,
                    'masa_kerja'        => $this->formatYearsOfService($months),
                ];
            })
            ->values();

        return response()->json([
            'data' => $data,
            'meta' => [
                'total'                => $data->count(),
                'period'               => ['id' => $period->id, 'name' => $period->name],
                'policy'               => [
                    'id'               => $policy->id,
                    'name'             => $policy->name,
                    'leave_type_id'    => (int) $policy->leave_type_id,
                    'entitlement_days' => (int) $policy->entitlement_days,
                ],
            ],
        ]);
    }

    /**
     * Tambahkan SATU karyawan ke daftar penerima kuota cuti pada periode tertentu.
     * POST /api/v1/leave/generate-quota-employee
     */
    public function generateQuotaEmployee(Request $request)
    {
        if (!$this->isHrUser()) {
            return response()->json(['message' => 'Anda tidak memiliki akses untuk menambahkan penerima kuota cuti.'], 403);
        }

        $validated = $request->validate([
            'employee_id'     => 'required|exists:employees,id',
            'leave_period_id' => 'required|exists:leave_periods,id',
            'leave_policy_id' => 'required|exists:leave_policies,id',
        ]);

        $policy = LeavePolicy::findOrFail($validated['leave_policy_id']);
        $period = LeavePeriod::findOrFail($validated['leave_period_id']);
        $employee = Employee::findOrFail($validated['employee_id']);

        if (!$employee->is_active) {
            return response()->json(['message' => "{$employee->name} sudah tidak aktif, kuota tidak bisa ditambahkan."], 422);
        }

        if ($policy->requires_one_year_service) {
            $years = $employee->join_date
                ? \Carbon\Carbon::parse($employee->join_date)->diffInYears(now())
                : 0;
            if ($years < 1) {
                return response()->json(['message' => "Masa kerja {$employee->name} belum mencapai 1 tahun."], 422);
            }
        }

        if ((int) $policy->entitlement_days <= 0) {
            return response()->json(['message' => "Kebijakan '{$policy->name}' tidak memiliki jatah cuti (0 hari)."], 422);
        }

        $alreadyReceived = EmployeeLeave::where('employee_id', $employee->id)
            ->where('leave_type_id', $policy->leave_type_id)
            ->where('leave_period_id', $period->id)
            ->where('transaction_type', 'increment')
            ->exists();

        if ($alreadyReceived) {
            return response()->json(['message' => "{$employee->name} sudah menerima kuota pada periode ini."], 422);
        }

        try {
            $record = EmployeeLeave::create([
                'employee_id'      => $employee->id,
                'leave_type_id'    => $policy->leave_type_id,
                'leave_period_id'  => $period->id,
                'reference_id'     => 0,
                'transaction_type' => 'increment',
                'amount'           => $policy->entitlement_days,
                'description'      => 'Generate Kuota ' . $policy->name,
                'created_by'       => Auth::id(),
                'updated_by'       => Auth::id(),
            ]);
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            return response()->json(['message' => "{$employee->name} sudah menerima kuota pada periode ini."], 422);
        }

        return response()->json([
            'message' => "Kuota {$policy->entitlement_days} hari berhasil ditambahkan untuk {$employee->name}.",
            'data'    => [
                'employee_id'     => $employee->id,
                'employee_name'   => $employee->name,
                'amount'          => (float) $record->amount,
                'leave_period_id' => $period->id,
                'leave_type_id'   => (int) $policy->leave_type_id,
            ],
        ], 201);
    }

    /**
     * Cek apakah user yang login berhak mengelola kuota cuti (HR/Admin).
     */
    private function isHrUser(): bool
    {
        $user = Auth::user();
        if (!$user) {
            return false;
        }

        $roles = $user->roles->pluck('name')->toArray();

        return !empty(array_intersect($roles, ['superadmin', 'hrmanager', 'hr_manager', 'hr', 'hrbranch']));
    }

    /**
     * Format masa kerja dari jumlah bulan menjadi "X tahun Y bulan".
     */
    private function formatYearsOfService(int $months): string
    {
        $years = intdiv($months, 12);
        $rest  = $months % 12;
        $parts = [];

        if ($years > 0) {
            $parts[] = $years . ' tahun';
        }
        if ($rest > 0) {
            $parts[] = $rest . ' bulan';
        }

        return $parts ? implode(' ', $parts) : '< 1 bulan';
    }

    /**
     * Format tanggal ke gaya Indonesia tanpa bergantung locale aplikasi (en).
     */
    private function formatDateId(\Carbon\Carbon $date): string
    {
        $months = [
            1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'Mei', 6 => 'Jun',
            7 => 'Jul', 8 => 'Agu', 9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des',
        ];

        return $date->format('d') . ' ' . $months[(int) $date->format('n')] . ' ' . $date->format('Y');
    }

    /**
     * Recapitulate and close period
     */
    public function recapPeriod(Request $request)
    {
        $user = Auth::user();
        $roles = $user->roles->pluck('name')->toArray();
        $isHr = !empty(array_intersect($roles, ['superadmin', 'hrmanager', 'hr_manager', 'hr', 'hrbranch']));
        if (!$isHr) {
            return response()->json(['message' => 'Anda tidak memiliki akses untuk mengakhiri periode cuti.'], 403);
        }

        $validated = $request->validate([
            'leave_period_id' => 'required|exists:leave_periods,id'
        ]);

        $period = LeavePeriod::findOrFail($validated['leave_period_id']);

        DB::beginTransaction();
        try {
            // Update status to closed
            $period->update(['status' => 'closed']);

            // Jika is_carry_forward is false, hanguskan sisa cuti (bikin sisa jadi 0)
            if (!$period->is_carry_forward) {
                $employees = Employee::where('is_active', 1)->get();
                $leaveTypes = LeaveType::all();

                foreach ($employees as $employee) {
                    foreach ($leaveTypes as $type) {
                        $additions = EmployeeLeave::where('employee_id', $employee->id)
                            ->where('leave_type_id', $type->id)
                            ->where('leave_period_id', $period->id)
                            ->where('transaction_type', 'increment')
                            ->sum('amount');

                        $deductions = EmployeeLeave::where('employee_id', $employee->id)
                            ->where('leave_type_id', $type->id)
                            ->where('leave_period_id', $period->id)
                            ->where('transaction_type', 'decrement')
                            ->sum('amount');

                        $remaining = $additions - $deductions;

                        if ($remaining > 0) {
                            // Insert deduction to zero it out
                            EmployeeLeave::create([
                                'employee_id' => $employee->id,
                                'leave_type_id' => $type->id,
                                'leave_period_id' => $period->id,
                                'transaction_type' => 'decrement',
                                'amount' => $remaining,
                                'description' => 'Penghangusan Akhir Periode (Carry Forward False)',
                                'created_by' => Auth::id(),
                                'updated_by' => Auth::id(),
                            ]);
                        }
                    }
                }
            }

            DB::commit();
            return response()->json([
                'message' => "Periode '{$period->name}' berhasil diakhiri." . (!$period->is_carry_forward ? " Sisa cuti telah dihanguskan." : "")
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['message' => 'Gagal mengakhiri periode: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Export leave requests to Excel (filter: periode cuti ATAU pay period)
     */
    public function exportRequests(Request $request)
    {
        [$data, $periodName] = $this->buildExportData($request);

        $filename = 'Pengajuan_Cuti' . ($periodName ? '_' . str_replace(' ', '_', $periodName) : '') . '.xlsx';
        return Excel::download(new LeaveRequestsExport($data, $periodName), $filename);
    }

    /**
     * Export leave requests to PDF (filter: periode cuti ATAU pay period)
     */
    public function exportRequestsPdf(Request $request)
    {
        set_time_limit(300);
        ini_set('memory_limit', '512M');

        [$data, $periodName] = $this->buildExportData($request);

        $company = Company::first();

        $pdf = Pdf::loadView('leave.export-requests-pdf', [
            'company'    => $company,
            'requests'   => $data,
            'periodName' => $periodName,
        ]);
        $pdf->setPaper('A4', 'landscape');

        $filename = 'Pengajuan_Cuti' . ($periodName ? '_' . str_replace(' ', '_', $periodName) : '') . '.pdf';
        return $pdf->download($filename);
    }

    /**
     * Bangun data leave request + nama periode, filter by leave period ATAU pay period.
     *
     * @return array{0: array, 1: string} [data, periodName]
     */
    private function buildExportData(Request $request): array
    {
        $status = $request->input('status', '');

        $query = LeaveRequest::with(['employee.department', 'leaveType'])
            ->orderBy('created_at', 'desc');

        $leavePeriodId = $request->input('leave_period_id');
        if ($leavePeriodId) {
            $period = LeavePeriod::find($leavePeriodId);
            if ($period) {
                $query->where(function ($q) use ($period) {
                    $q->whereBetween('start_date', [$period->start_date, $period->end_date])
                      ->orWhereBetween('end_date', [$period->start_date, $period->end_date])
                      ->orWhere(function ($sq) use ($period) {
                          $sq->where('start_date', '<=', $period->start_date)
                             ->where('end_date', '>=', $period->end_date);
                      });
                });
            }
        }

        $payPeriodId = $request->input('pay_period_id');
        if ($payPeriodId) {
            $period = PayPeriod::find($payPeriodId);
            if ($period) {
                $query->where(function ($q) use ($period) {
                    $q->whereBetween('start_date', [$period->start_date, $period->end_date])
                      ->orWhereBetween('end_date', [$period->start_date, $period->end_date])
                      ->orWhere(function ($sq) use ($period) {
                          $sq->where('start_date', '<=', $period->start_date)
                             ->where('end_date', '>=', $period->end_date);
                      });
                });
            }
        }

        if ($status) {
            $query->where('status', $status);
        }

        $data = $query->get()->toArray();

        // Deduplikasi: tiap kombinasi employee+leave_type+start_date+end_date cuma 1 record
        $seen = [];
        $data = array_values(array_filter($data, function ($row) use (&$seen) {
            $key = ($row['employee_id'] ?? '') . ':' . ($row['leave_type_id'] ?? '') . ':' . ($row['start_date'] ?? '') . ':' . ($row['end_date'] ?? '');
            if (isset($seen[$key])) {
                return false;
            }
            $seen[$key] = true;
            return true;
        }));

        $periodName = '';
        if ($leavePeriodId) {
            $period = LeavePeriod::find($leavePeriodId);
            $periodName = $period ? $period->name : '';
        } elseif ($payPeriodId) {
            $period = PayPeriod::find($payPeriodId);
            $periodName = $period ? $period->name : '';
        }

        return [$data, $periodName];
    }

    /**
     * Export leave balances to Excel
     */
    public function exportBalances(Request $request)
    {
        $periodId = $request->input('leave_period_id');
        if (!$periodId) {
            $activePeriod = LeavePeriod::where('status', 'active')->first();
            $periodId = $activePeriod ? $activePeriod->id : null;
        }

        if (!$periodId) {
            return response()->json(['message' => 'Tidak ada periode cuti.'], 400);
        }

        $employees = Employee::with(['department'])
            ->where('is_active', 1)
            ->orderBy('name')
            ->get();

        $leaveTypes = LeaveType::all();
        $policies   = LeavePolicy::all()->keyBy('leave_type_id');
        $balances = [];

        foreach ($employees as $employee) {
            foreach ($leaveTypes as $type) {
                $policy = $policies->get($type->id);

                if ($policy) {
                    $entitlement = (float) $policy->entitlement_days;
                } else {
                    $entitlement = (float) EmployeeLeave::where('employee_id', $employee->id)
                        ->where('leave_type_id', $type->id)
                        ->where('leave_period_id', $periodId)
                        ->where('transaction_type', 'increment')
                        ->sum('amount');
                }

                // Terpakai diambil dari leave_requests berstatus approved untuk tipe CT
                $deductions = (float) LeaveRequest::where('employee_id', $employee->id)
                    ->where('leave_type_id', $type->id)
                    ->where('leave_period_id', $periodId)
                    ->where('status', 'approved')
                    ->whereHas('leaveType', function ($q) {
                        $q->where('code', 'CT');
                    })
                    ->sum('days_requested');

                $remaining = $entitlement - $deductions;

                if ($entitlement > 0 || $deductions > 0) {
                    $balances[] = [
                        'employee_id' => $employee->id,
                        'employee_name' => $employee->name,
                        'nip' => $employee->nip,
                        'department_name' => $employee->department?->name ?? '-',
                        'leave_type_id' => $type->id,
                        'leave_type_name' => $type->name,
                        'entitlement' => $entitlement,
                        'used' => $deductions,
                        'balance' => max(0, $remaining),
                    ];
                }
            }
        }

        $period = LeavePeriod::find($periodId);
        $periodName = $period ? $period->name : '';

        $filename = 'Saldo_Cuti' . ($periodName ? '_' . str_replace(' ', '_', $periodName) : '') . '.xlsx';
        return Excel::download(new LeaveBalancesExport($balances, $periodName), $filename);
    }

    /**
     * Export rekap cuti bulanan untuk satu periode cuti.
     * GET /api/v1/leave/export/recap?leave_period_id=…
     */
    public function exportRecap(Request $request, LeaveRecapService $recapService)
    {
        $validated = $request->validate([
            'leave_period_id' => 'required|exists:leave_periods,id',
        ]);

        $period = LeavePeriod::findOrFail($validated['leave_period_id']);
        $data = $recapService->build($period, Carbon::today());

        $filename = 'Rekap_Cuti_'.str_replace([' ', '/'], '_', $period->name).'.xlsx';

        return Excel::download(new LeaveRecapExport($data), $filename);
    }

    /**
     * Update tanggal_masuk di note JSON — untuk inline edit di tabel
     */
    public function updateTanggalMasuk(Request $request, $id)
    {
        $validated = $request->validate([
            'tanggal_masuk' => 'nullable|date',
        ]);

        $leaveRequest = LeaveRequest::findOrFail($id);

        $note = $leaveRequest->note ?? [];
        $note['tanggal_masuk'] = $validated['tanggal_masuk'] ?? null;
        $leaveRequest->update(['note' => $note]);

        return response()->json([
            'message' => 'Tanggal masuk berhasil diupdate.',
            'data' => $leaveRequest->fresh(),
        ]);
    }

    /**
     * Kalibrasi / reconcile saldo cuti untuk leave_type dengan balance_type = 'decrement'.
     * Hitung ulang sisa_cuti di leave_requests & amount di employee_leaves.
     */
    public function calibrate(Request $request)
    {
        $user = Auth::user();
        $roles = $user->roles->pluck('name')->toArray();
        $isHr = !empty(array_intersect($roles, ['superadmin', 'hrmanager', 'hr_manager', 'hr', 'hrbranch']));
        if (!$isHr) {
            return response()->json(['message' => 'Anda tidak memiliki akses untuk kalibrasi cuti.'], 403);
        }

        $validated = $request->validate([
            'leave_period_id' => 'nullable|exists:leave_periods,id',
        ]);

        try {
            $result = $this->leaveService->calibrateBalances($validated['leave_period_id'] ?? null);
            return response()->json([
                'message' => "Kalibrasi cuti berhasil untuk {$result['updated_employees']} karyawan "
                           . "pada periode '{$result['leave_period_name']}'.",
                'data' => $result,
            ]);
        } catch (\Exception $e) {
            return response()->json(['message' => 'Gagal kalibrasi cuti: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Normalisasi period — update leave_period_id di leave_requests
     * berdasarkan range tanggal periode yang dipilih.
     */
    public function normalizePeriod(Request $request)
    {
        $user = Auth::user();
        $roles = $user->roles->pluck('name')->toArray();
        $isHr = !empty(array_intersect($roles, ['superadmin', 'hrmanager', 'hr_manager', 'hr', 'hrbranch']));
        if (!$isHr) {
            return response()->json(['message' => 'Anda tidak memiliki akses.'], 403);
        }

        $validated = $request->validate([
            'leave_period_id' => 'required|exists:leave_periods,id',
        ]);

        try {
            $result = $this->leaveService->normalizePeriods($validated['leave_period_id']);
            return response()->json([
                'message' => "Normalisasi periode berhasil untuk {$result['updated_requests']} pengajuan "
                           . "pada periode '{$result['leave_period_name']}'.",
                'data' => $result,
            ]);
        } catch (\Exception $e) {
            return response()->json(['message' => 'Gagal normalisasi periode: ' . $e->getMessage()], 500);
        }
    }
}
