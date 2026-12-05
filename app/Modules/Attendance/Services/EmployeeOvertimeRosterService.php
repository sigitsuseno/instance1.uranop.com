<?php

namespace App\Modules\Attendance\Services;

use App\Modules\Attendance\Exports\AttendanceRosterExport;
use App\Modules\Attendance\Models\EmployeeOvertime;
use App\Modules\Payroll\Models\PayPeriod;
use Carbon\Carbon;

class EmployeeOvertimeRosterService
{
    /**
     * Bangun grid roster absensi & lembur dari employee_overtime untuk satu periode.
     *
     * @return array{rows: array<int, array<int, string|float>>, dates: string[], period_label: string, filename: string}
     */
    public function build(int $periodId): array
    {
        $period = PayPeriod::findOrFail($periodId);

        $start = $period->start_date->copy()->startOfDay();
        $end = $period->end_date->copy()->startOfDay();

        $dates = [];
        $cursor = $start->copy();
        while ($cursor->lte($end)) {
            $dates[] = $cursor->format('Y-m-d');
            $cursor->addDay();
        }

        $records = EmployeeOvertime::query()
            ->where('pay_periode_id', $period->id)
            ->whereBetween('date', [$start->toDateString(), $end->toDateString()])
            ->with('employee:id,nip,name,resign_date')
            ->get();

        $recordsByEmployee = $records
            ->filter(fn (EmployeeOvertime $record) => $record->employee !== null)
            ->filter(function (EmployeeOvertime $record) use ($start) {
                $resignDate = $record->employee->resign_date;

                return $resignDate === null || Carbon::parse($resignDate)->gte($start);
            })
            ->groupBy('employee_id');

        $employees = $recordsByEmployee
            ->map(fn ($rows) => $rows->first()->employee)
            ->sortBy(fn ($employee) => $employee->name)
            ->values();

        $rows = [];
        foreach ($employees as $employee) {
            $byDate = $recordsByEmployee->get($employee->id)
                ->keyBy(fn (EmployeeOvertime $record) => $record->date->format('Y-m-d'));

            $row = [$employee->name, (string) ($employee->nip ?? '')];

            foreach ($dates as $date) {
                $record = $byDate->get($date);

                if (! $record) {
                    $row[] = 'A';
                    $row[] = 0.0;

                    continue;
                }

                $status = $record->komponen['status'] ?? 'absent';
                $hours = (float) $record->lembur;
                $isSunday = Carbon::parse($date)->isSunday();

                $row[] = ($isSunday && $hours > 0)
                    ? 'LEM'
                    : AttendanceRosterExport::shortStatus($status);
                $row[] = round($hours, 1);
            }

            $rows[] = $row;
        }

        return [
            'rows' => $rows,
            'dates' => $dates,
            'period_label' => $period->start_date->format('d M Y').' - '.$period->end_date->format('d M Y'),
            'filename' => 'Roster_Lembur_EmployeeOvertime_'
                .$period->start_date->format('Ymd').'_'
                .$period->end_date->format('Ymd').'.xlsx',
        ];
    }
}
