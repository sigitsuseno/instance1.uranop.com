<?php

namespace App\Modules\Reports\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Employee\Models\Employee;
use App\Modules\Employee\Models\EmployeeBpjs;
use App\Modules\Employee\Models\EmployeeContract;
use App\Modules\Employee\Models\EmployeeSalaryComponent;
use App\Modules\Attendance\Models\EmployeeOvertime;
use App\Modules\Payroll\Models\PayPeriod;
use App\Modules\Payroll\Models\PayRecord;
use App\Modules\Schedule\Models\EmployeeShiftRoster;
use App\Modules\Settings\Models\EmployeeGroupMaster;
use App\Models\ExtraEmployee;
use App\Modules\Reports\Exports\RekapPphKompensasiPphExport;
use App\Modules\Reports\Exports\RekapPphKompensasiKompensasiExport;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;
use Carbon\Carbon;

class RekapPphKompensasiController extends Controller
{
    /**
     * GET /api/v1/reports/rekap-pph-kompensasi
     *
     * Section A: PPH (No, NAMA, NIK, NIK TKU, L/P, STATUS, TOTAL GAJI, BPJS TK, BPJS KESEHATAN, PPH)
     * Section B: Kompensasi (No, NAMA, NIK, NIK TKU, STATUS, TOTAL KOMPENSASI)
     */
    public function index(Request $request)
    {
        $result = $this->buildData($request);
        if ($result instanceof \Illuminate\Http\JsonResponse) {
            return $result;
        }

        return response()->json($result);
    }

    /**
     * GET /api/v1/reports/rekap-pph-kompensasi/groups
     */
    public function groups()
    {
        $groups = EmployeeGroupMaster::where('group_label', 'Imported Shift/Group')
            ->where('is_active', true)
            ->orderBy('code')
            ->get()
            ->map(fn($g) => [
                'code' => $g->code,
                'name' => $g->name,
            ]);

        return response()->json(['data' => $groups]);
    }

    /**
     * GET /api/v1/reports/rekap-pph-kompensasi/export-pph
     *
     * Export PPH ke Excel.
     */
    public function exportPph(Request $request)
    {
        $result = $this->buildData($request);
        if ($result instanceof \Illuminate\Http\JsonResponse) {
            return $result;
        }

        $rows       = $result['pph'] instanceof \Illuminate\Support\Collection
            ? $result['pph']->toArray()
            : (array) $result['pph'];
        $periodName = $result['period_name'] ?? 'PPH';
        $dateStart  = $result['date_start'] ?? '';
        $dateEnd    = $result['date_end'] ?? '';

        $safe     = str_replace(' ', '_', trim(preg_replace('/[^a-zA-Z0-9\s]/', '', $periodName)));
        $filename = "Rekap_PPH_{$safe}.xlsx";

        return Excel::download(
            new RekapPphKompensasiPphExport($rows, $periodName, $dateStart, $dateEnd),
            $filename
        );
    }

    /**
     * GET /api/v1/reports/rekap-pph-kompensasi/export-kompensasi
     *
     * Export Kompensasi ke Excel.
     */
    public function exportKompensasi(Request $request)
    {
        $result = $this->buildData($request);
        if ($result instanceof \Illuminate\Http\JsonResponse) {
            return $result;
        }

        $rows       = $result['kompensasi'] instanceof \Illuminate\Support\Collection
            ? $result['kompensasi']->toArray()
            : (array) $result['kompensasi'];

        // Filter hanya tanggal bayar yang dicentang di UI (opsional)
        $paidDates = $request->input('paid_dates', '');
        if ($paidDates !== '') {
            $dates = array_filter(array_map('trim', explode(',', $paidDates)));
            if (!empty($dates)) {
                $rows = array_values(array_filter($rows, function ($r) use ($dates) {
                    return in_array($r['paid_at'] ?? '', $dates);
                }));
            }
        }

        $periodName = $result['period_name'] ?? 'Kompensasi';
        $dateStart  = $result['date_start'] ?? '';
        $dateEnd    = $result['date_end'] ?? '';

        $safe     = str_replace(' ', '_', trim(preg_replace('/[^a-zA-Z0-9\s]/', '', $periodName)));
        $filename = "Rekap_Kompensasi_{$safe}.xlsx";

        return Excel::download(
            new RekapPphKompensasiKompensasiExport($rows, $periodName, $dateStart, $dateEnd),
            $filename
        );
    }

    // ─── Private helpers ──────────────────────────────────────────

    /**
     * Bulatkan ke atas ke kelipatan 100 (kolom UM).
     * Sumbernya (rate / 7, gaji / 173) menghasilkan pecahan, sama seperti
     * RekapGajiController / LaporanLemburController.
     */
    private function roundUpTo100(float $value): float
    {
        $rounded = ceil($value / 100) * 100;

        // ceil() nilai negatif kecil menghasilkan -0; normalisasi agar tampil 0.
        return $rounded == 0 ? 0.0 : (float) $rounded;
    }

    /**
     * Rentang periode kontrak untuk kolom PERIODE, memakai format yang sama
     * dengan judul "PERIODE: ..." di baris 3 sheet (Y-m-d - Y-m-d).
     */
    private function formatPeriode(?Carbon $start, ?Carbon $end): string
    {
        if (! $start && ! $end) {
            return '-';
        }

        return ($start ? $start->format('Y-m-d') : '-') . ' - ' . ($end ? $end->format('Y-m-d') : '-');
    }

    private function buildData(Request $request)
    {
        $periodId = $request->input('period_id');
        $groupCodes = $request->input('groups', '');

        if (!$periodId) {
            return response()->json(['pph' => [], 'kompensasi' => [], 'message' => 'Period ID required'], 422);
        }

        $period = PayPeriod::find($periodId);
        if (!$period) {
            return response()->json(['pph' => [], 'kompensasi' => [], 'message' => 'Period not found'], 404);
        }

        $startDate = $period->start_date->format('Y-m-d');
        $endDate   = $period->end_date->format('Y-m-d');

        $selectedGroups = [];
        if ($groupCodes) {
            $selectedGroups = array_filter(array_map('trim', explode(',', $groupCodes)));
        }

        // ─── Section B: Kompensasi ───
        // Berdasarkan kontrak (employee_contracts) yang compensation_paid_at-nya terisi
        // di range [start_date, end_date + sisa hari sampai akhir bulan].
        // Contoh: periode berakhir 24 Agustus → sisa hari = 31 - 24 = 7 → window sampai 31.
        $daysInMonth = $period->end_date->daysInMonth;
        $sisaHari    = $daysInMonth - (int) $period->end_date->day;
        $windowEnd   = $period->end_date->copy()->addDays($sisaHari);

        $contractsQuery = EmployeeContract::with(['employee'])
            ->whereNotNull('compensation_paid_at')
            ->whereDate('compensation_paid_at', '>=', $startDate)
            ->whereDate('compensation_paid_at', '<=', $windowEnd->format('Y-m-d'));

        if (!empty($selectedGroups)) {
            $contractsQuery->whereHas('employee.groups', function ($q) use ($selectedGroups) {
                $q->whereIn('reference_code', $selectedGroups);
            });
        }

        $periodStr = sprintf('%d-%02d', $period->period_year, $period->period_month);

        $nominalByGroup = [];
        foreach ($contractsQuery->get() as $contract) {
            $emp = $contract->employee;
            if (!$emp) {
                continue;
            }

            $paidDate = $contract->compensation_paid_at ? $contract->compensation_paid_at->format('Y-m-d') : null;
            if (!$paidDate) {
                continue;
            }

            // Nominal per kontrak, sama seperti halaman /admin/employees/kompensasi:
            // (gaji pokok + tj. masa kerja) / 12 × masa kerja efektif, dibulatkan ke atas.
            // Gaji pokok mengikuti tanggal akhir kontrak (effective_date <= end_date).
            $gajiPokok      = $emp->baseSalaryUntil($contract->end_date);
            $tjMasaKerja    = $emp->tjMasaKerja($periodStr);
            $durationMonths = $contract->compensationMonths();
            $monthlyRate    = $gajiPokok > 0 ? ($gajiPokok + $tjMasaKerja) / 12 : 0;
            $nominal        = (float) (ceil($durationMonths * $monthlyRate / 100) * 100);

            // Per karyawan per tanggal pembayaran
            $key = $emp->id . '|' . $paidDate;
            if (!isset($nominalByGroup[$key])) {
                $nominalByGroup[$key] = [
                    'employee'   => $emp,
                    'paid_at'    => $paidDate,
                    'total'      => 0,
                    'gaji_pokok' => $gajiPokok,
                    'mk'         => 0,
                    'start_date' => null,
                    'end_date'   => null,
                ];
            }
            $nominalByGroup[$key]['total'] += $nominal;

            // Kolom pendukung export: MK = akumulasi masa kerja (bulan) kontrak yang
            // dibayar di tanggal ini; PERIODE = rentang terlebar dari kontrak tsb.
            $nominalByGroup[$key]['mk'] += $durationMonths;

            if ($contract->start_date && (! $nominalByGroup[$key]['start_date'] || $contract->start_date->lt($nominalByGroup[$key]['start_date']))) {
                $nominalByGroup[$key]['start_date'] = $contract->start_date;
            }
            if ($contract->end_date && (! $nominalByGroup[$key]['end_date'] || $contract->end_date->gt($nominalByGroup[$key]['end_date']))) {
                $nominalByGroup[$key]['end_date'] = $contract->end_date;
            }
        }

        $kompensasiData = collect($nominalByGroup)
            ->map(function ($item) {
                $emp = $item['employee'];
                $nik = $emp->nik ?? '-';

                return [
                    'id'               => $emp->id . '-' . $item['paid_at'],
                    'name'             => $emp->name,
                    'nik'              => $nik,
                    'nik_tku'          => $nik !== '-' ? $nik . '000000' : '-',
                    'gender'           => $emp->gender === 'L' ? 'L' : ($emp->gender === 'P' ? 'P' : '-'),
                    'gaji_pokok'       => (float) $item['gaji_pokok'],
                    'mk'               => (int) $item['mk'],
                    'periode'          => $this->formatPeriode($item['start_date'], $item['end_date']),
                    'status_label'     => $emp->ptkp ?? '-',
                    'paid_at'          => $item['paid_at'],
                    'total_kompensasi' => (float) $item['total'],
                ];
            })
            ->values()
            ->sortBy([
                ['paid_at', 'asc'],
                ['name', 'asc'],
            ])
            ->values();

        // Karyawan yang punya roster di range tanggal periode (untuk Section A: PPH)
        $rosteredEmployeeIds = EmployeeShiftRoster::whereBetween('date', [$startDate, $endDate])
            ->distinct('employee_id')
            ->pluck('employee_id');

        if ($rosteredEmployeeIds->isEmpty()) {
            return response()->json([
                'pph'          => [],
                'kompensasi'   => $kompensasiData,
                'period_name'  => $period->name,
                'date_start'   => $startDate,
                'date_end'     => $endDate,
                'message'      => 'No roster data for this period',
            ]);
        }

        // Keikutsertaan ditentukan dari kontrak, bukan flag is_active: rekap ini
        // untuk periode lampau, sedangkan is_active mencerminkan status hari ini —
        // karyawan yang resign di akhir periode jadi ikut terbuang.
        $query = Employee::whereIn('id', $rosteredEmployeeIds)
            ->where(function ($q) use ($startDate, $endDate) {
                // Karyawan permanent tidak punya baris kontrak → selalu ikut.
                $q->whereDoesntHave('contracts')
                  // Kontrak: ikut selama kontraknya masih berjalan di periode ini.
                  // Kontrak tanpa end_date (PKWTT/open-ended) dianggap tidak berakhir.
                  ->orWhereHas('contracts', function ($c) use ($startDate, $endDate) {
                      $c->where(function ($q) use ($startDate) {
                            $q->whereNull('end_date')
                              ->orWhere('end_date', '>=', $startDate);
                        })
                        ->where('start_date', '<=', $endDate);
                  });
            })
            ->with(['position', 'groups', 'families']);

        if (!empty($selectedGroups)) {
            $query->whereHas('groups', function ($q) use ($selectedGroups) {
                $q->whereIn('reference_code', $selectedGroups);
            });
        }

        $employees = $query->orderBy('name')->get();

        // Preload BPJS — cari per period dulu, fallback ke yg terbaru
        $bpjsByPeriod = EmployeeBpjs::whereIn('employee_id', $employees->pluck('id'))
            ->where('pay_period_id', $periodId)
            ->get()
            ->keyBy('employee_id');

        // Cari BPJS terbaru buat karyawan yg belum punya data period ini
        $employeeIdsWithoutBpjs = $employees->pluck('id')->diff($bpjsByPeriod->keys());
        $bpjsFallback = collect();
        if ($employeeIdsWithoutBpjs->isNotEmpty()) {
            $bpjsFallback = EmployeeBpjs::whereIn('employee_id', $employeeIdsWithoutBpjs)
                ->orderBy('pay_period_id', 'desc')
                ->orderBy('id', 'desc')
                ->get()
                ->groupBy('employee_id')
                ->map->first();
        }

        // Preload salary components
        $salaryComponents = EmployeeSalaryComponent::whereIn('employee_id', $employees->pluck('id'))
            ->where('is_active', true)
            ->get()
            ->keyBy('employee_id');

        // Preload PayRecord per period
        $payRecords = PayRecord::whereIn('employee_id', $employees->pluck('id'))
            ->where('pay_period_id', $periodId)
            ->get()
            ->keyBy('employee_id');

        // Preload EmployeeOvertime sum nominal & insentif per employee in period
        $overtimeSums = EmployeeOvertime::whereIn('employee_id', $employees->pluck('id'))
            ->where('pay_periode_id', $periodId)
            ->groupBy('employee_id')
            ->selectRaw('employee_id, SUM(nominal) as total_nominal, SUM(insentif) as total_insentif')
            ->get()
            ->keyBy('employee_id');

        // ─── Section A: PPH ───
        $pphData = $employees->map(function ($emp) use ($payRecords, $overtimeSums, $bpjsByPeriod, $bpjsFallback, $salaryComponents) {
            $payRecord = $payRecords->get($emp->id);
            $bpjs      = $bpjsByPeriod->get($emp->id) ?? $bpjsFallback->get($emp->id);
            $sc        = $salaryComponents->get($emp->id);

            $nik = $emp->nik ?? '-';
            $nikTku = $nik !== '-' ? $nik . '000000' : '-';

            $bpjsTk = 0;
            $bpjsKs = 0;
            if ($bpjs) {
                $bpjsTk = (float)($bpjs->employer_jkk ?? 0) + (float)($bpjs->employer_jkm ?? 0);
                $bpjsKs = (float)($bpjs->employer_kesehatan ?? 0);
            }

            $gajiKotor = $payRecord ? (float) $payRecord->gaji_kotor : 0;

            $groupCodes = $emp->groups->pluck('reference_code')->toArray();
            $ot = $overtimeSums->get($emp->id);

            if (in_array('GRP-PS1', $groupCodes) || in_array('GRP-SS', $groupCodes) || in_array('GRP-JKT', $groupCodes)) {
                $um = 0;
            } elseif (in_array('GRP-SPR', $groupCodes)) {
                $um = $this->roundUpTo100((float) ($ot->total_insentif ?? 0));
            } else {
                $um = $this->roundUpTo100((float) ($ot->total_nominal ?? 0));
            }

            $pph = $sc ? (float)($sc->pph ?? 0) : 0;

            return [
                'id'           => $emp->id,
                'name'         => $emp->name,
                'nik'          => $nik,
                'nik_tku'      => $nikTku,
                'gender'       => $emp->gender,
                'status_label' => $emp->ptkp ?? '-',
                'total_gaji'   => $gajiKotor,
                'um'           => $um,
                'bpjs_tk'      => $bpjsTk,
                'bpjs_ks'      => $bpjsKs,
                'pph'          => $pph,
            ];
        });

        // ─── Extra Employees (karyawan titipan) untuk Section A ───
        $extraEmployees = collect();
        if ($request->exists('extra_ids')) {
            $extraIds = $request->input('extra_ids', '');
            if ($extraIds !== '') {
                $extraIdArray = array_filter(array_map('trim', explode(',', $extraIds)));
                if (!empty($extraIdArray)) {
                    $extraEmployees = ExtraEmployee::whereIn('id', $extraIdArray)->orderBy('nama')->get();
                }
            }
            // Kalau extra_ids ada tapi kosong → tetap empty (tidak ada yang dipilih)
        } else {
            // Backward compat: key extra_ids tidak ada → tampilkan semua
            $extraEmployees = ExtraEmployee::orderBy('nama')->get();
        }

        $extraPphData = $extraEmployees->map(function ($extra) {
            $komponen = $extra->komponen_gaji ?? [];
            $nik     = $extra->nik ?? '-';
            $nikTku  = $extra->nik_tku ?? ($nik !== '-' ? $nik . '000000' : '-');
            $gender  = $extra->gender ?: '-';
            $statusLabel = $extra->status_ptkp ?: '-';

            return [
                'id'           => 'extra_' . $extra->id,
                'name'         => $extra->nama,
                'nik'          => $nik,
                'nik_tku'      => $nikTku,
                'gender'       => in_array($gender, ['L', 'P']) ? $gender : '-',
                'status_label' => $statusLabel,
                'total_gaji'   => (float) ($komponen['total_gaji'] ?? 0),
                'um'           => 0,
                'bpjs_tk'      => (float) ($komponen['ttl_bpjs'] ?? 0),
                'bpjs_ks'      => 0,
                'pph'          => (float) ($komponen['ttl_pph'] ?? 0),
                'source'       => 'extra',
            ];
        });

        return [
            'pph'         => $pphData->merge($extraPphData)->values(),
            'kompensasi'  => $kompensasiData->values(),
            'period_name' => $period->name,
            'date_start'  => $startDate,
            'date_end'    => $endDate,
        ];
    }
}
