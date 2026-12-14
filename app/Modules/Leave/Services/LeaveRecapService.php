<?php

namespace App\Modules\Leave\Services;

use App\Modules\Employee\Models\Employee;
use App\Modules\Leave\Models\EmployeeLeave;
use App\Modules\Leave\Models\LeavePeriod;
use App\Modules\Leave\Models\LeavePolicy;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\Leave\Models\LeaveType;
use App\Modules\Organization\Models\Company;
use Carbon\Carbon;

/**
 * Menyiapkan data rekap cuti bulanan untuk export Excel
 * (layout mengikuti sample_data/REKAP CUTI 2026-2027 .xlsx, sheet REKAP CUTI).
 */
class LeaveRecapService
{
    public const SECTIONS = [
        'A. JAKARTA' => ['GRP-JKT'],
        'B. ALL IN' => ['GRP-ALLIN', 'GRP-GD', 'GRP-SPR', 'GRP-SPC'],
        'C. PRINTING' => ['GRP-PS1', 'GRP-SS'],
    ];

    private const PP_TYPES = [
        'CM' => 'menikah',
        'CKM' => 'meninggal_kandung',
        'CH' => 'hajatan',
        'CTM' => 'istri_melahirkan',
    ];

    private const PP_COLUMNS = [
        ['key' => 'menikah', 'label' => 'Menikah', 'days' => 3],
        ['key' => 'meninggal_kandung', 'label' => 'Meninggal (kandung)', 'days' => 2],
        ['key' => 'meninggal_serumah', 'label' => 'Meninggal (serumah)', 'days' => 1],
        ['key' => 'hajatan', 'label' => 'Hajatan', 'days' => 2],
        ['key' => 'istri_melahirkan', 'label' => 'Istri Melahirkan', 'days' => 2],
    ];

    private const MONTH_LABELS = [
        1 => 'JANUARI',
        2 => 'FEBRUARI',
        3 => 'MARET',
        4 => 'APRIL',
        5 => 'MEI',
        6 => 'JUNI',
        7 => 'JULI',
        8 => 'AGUSTUS',
        9 => 'SEPTEMBER',
        10 => 'OKTOBER',
        11 => 'NOVEMBER',
        12 => 'DESEMBER',
    ];

    public function build(LeavePeriod $period, Carbon $printDate): array
    {
        $types = LeaveType::whereIn('code', array_merge(['CT'], array_keys(self::PP_TYPES)))
            ->pluck('id', 'code');

        $ctTypeId = $types['CT'] ?? null;

        $employees = Employee::with(['groups', 'position', 'department'])
            ->where('is_active', true)
            ->get();

        // `amount` pada record CT adalah SISA saldo berjalan (approval memotong
        // record ini — LeaveRequestService::decrementBalance), bukan kuota.
        $balances = $ctTypeId
            ? EmployeeLeave::where('leave_period_id', $period->id)
                ->where('leave_type_id', $ctTypeId)
                ->groupBy('employee_id')
                ->selectRaw("employee_id, SUM(CASE WHEN transaction_type = 'increment' THEN amount ELSE -amount END) as total")
                ->pluck('total', 'employee_id')
            : collect();

        $requests = LeaveRequest::where('leave_period_id', $period->id)
            ->where('status', 'approved')
            ->whereIn('leave_type_id', $types->values())
            ->get(['employee_id', 'leave_type_id', 'start_date', 'end_date', 'days_requested']);

        $months = $this->months($period);
        $monthKeys = array_column($months, 'key');

        $usedByEmployee = [];
        $monthlyByEmployee = [];
        $ppByEmployee = [];

        foreach ($requests as $request) {
            $code = $types->search($request->leave_type_id);
            $employeeId = $request->employee_id;

            if ($code === 'CT') {
                $usedByEmployee[$employeeId] = ($usedByEmployee[$employeeId] ?? 0)
                    + (int) $request->days_requested;
                $this->attributeMonthlyDays($request, $period, $monthlyByEmployee);
            } elseif (isset(self::PP_TYPES[$code])) {
                $key = self::PP_TYPES[$code];
                $ppByEmployee[$employeeId][$key] = ($ppByEmployee[$employeeId][$key] ?? 0)
                    + (int) $request->days_requested;
            }
        }

        $sectionRows = array_fill_keys(array_keys(self::SECTIONS), []);

        foreach ($employees as $employee) {
            $label = $this->sectionFor($employee->groups->pluck('reference_code')->all());
            $balance = max(0, (float) ($balances[$employee->id] ?? 0));
            $used = (float) ($usedByEmployee[$employee->id] ?? 0);
            $quota = $balance + $used;

            $monthly = [];
            foreach ($monthKeys as $key) {
                $monthly[$key] = (int) ($monthlyByEmployee[$employee->id][$key] ?? 0);
            }

            $pp = [];
            foreach (self::PP_COLUMNS as $column) {
                $pp[$column['key']] = (int) ($ppByEmployee[$employee->id][$column['key']] ?? 0);
            }

            $joinDate = $employee->join_date;

            $sectionRows[$label][] = [
                'nip' => (string) $employee->nip,
                'name' => $employee->name,
                'position' => $employee->position?->name ?? $employee->department?->name ?? '',
                'join_date' => $joinDate?->format('Y-m-d'),
                'months_of_service' => $joinDate
                    ? (int) floor($joinDate->diffInMonths($printDate))
                    : null,
                'quota' => $quota,
                'balance' => $balance,
                'monthly' => $monthly,
                'pp' => $pp,
                '_sort_join' => $joinDate?->timestamp,
                '_sort_name' => $employee->name,
            ];
        }

        $sections = [];
        $number = 0;

        foreach ($sectionRows as $label => $rows) {
            usort($rows, function (array $a, array $b) {
                if ($a['_sort_join'] === null && $b['_sort_join'] !== null) {
                    return 1;
                }
                if ($a['_sort_join'] !== null && $b['_sort_join'] === null) {
                    return -1;
                }
                if ($a['_sort_join'] !== $b['_sort_join']) {
                    return $a['_sort_join'] <=> $b['_sort_join'];
                }

                return strcmp($a['_sort_name'], $b['_sort_name']);
            });

            if (empty($rows)) {
                continue;
            }

            $cleanRows = [];
            foreach ($rows as $row) {
                unset($row['_sort_join'], $row['_sort_name']);
                $row['no'] = ++$number;
                $cleanRows[] = $row;
            }

            $sections[] = ['label' => $label, 'rows' => $cleanRows];
        }

        $defaultQuota = $ctTypeId
            ? LeavePolicy::where('leave_type_id', $ctTypeId)->value('entitlement_days')
            : null;

        return [
            'company' => Company::first()?->name,
            'title' => 'REKAPAN CUTI '.$period->start_date->year
                .' BERLAKU SAMPAI LEBARAN '.$period->end_date->year,
            'print_date' => $printDate,
            'months' => $months,
            'pp_columns' => self::PP_COLUMNS,
            'default_quota' => $defaultQuota !== null ? (int) $defaultQuota : null,
            'sections' => $sections,
        ];
    }

    private function sectionFor(array $groupCodes): string
    {
        foreach (self::SECTIONS as $label => $codes) {
            if (array_intersect($groupCodes, $codes)) {
                return $label;
            }
        }

        return 'C. PRINTING';
    }

    /**
     * Bagikan hari cuti tahunan ke bulan kalender masing-masing.
     * Tanggal di luar rentang periode tidak dihitung.
     */
    private function attributeMonthlyDays(LeaveRequest $request, LeavePeriod $period, array &$monthly): void
    {
        $start = Carbon::parse($request->start_date);
        $days = (int) $request->days_requested;

        for ($i = 0; $i < $days; $i++) {
            $day = $start->copy()->addDays($i);

            if ($day->lt($period->start_date) || $day->gt($period->end_date)) {
                continue;
            }

            $key = $day->format('Y-m');
            $monthly[$request->employee_id][$key] = ($monthly[$request->employee_id][$key] ?? 0) + 1;
        }
    }

    private function months(LeavePeriod $period): array
    {
        $months = [];
        $cursor = $period->start_date->copy()->startOfMonth();
        $last = $period->end_date->copy()->startOfMonth();

        while ($cursor->lessThanOrEqualTo($last)) {
            $months[] = [
                'key' => $cursor->format('Y-m'),
                'label' => self::MONTH_LABELS[(int) $cursor->format('n')],
            ];
            $cursor->addMonthNoOverflow();
        }

        return $months;
    }
}
