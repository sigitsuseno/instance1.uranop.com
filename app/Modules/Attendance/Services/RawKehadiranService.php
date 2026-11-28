<?php

namespace App\Modules\Attendance\Services;

use App\Modules\Attendance\Models\RawLog;
use App\Modules\Employee\Models\Employee;
use App\Modules\Payroll\Models\PayPeriod;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class RawKehadiranService
{
    public function paginate(PayPeriod $period, ?string $search, int $perPage, int $page): array
    {
        $query = $this->groupedQuery($period, $search);
        [$start, $end] = $this->range($period);

        $total = (int) DB::table(DB::raw('('.$query->toSql().') as grouped'))
            ->setBindings($query->getBindings())
            ->count();

        $pairs = (clone $query)
            ->orderByRaw('LENGTH(att_raw_logs.pin)')
            ->orderBy('att_raw_logs.pin')
            ->orderBy('scan_date')
            ->forPage($page, $perPage)
            ->get();

        return [
            'data' => $this->buildRows($pairs, $start, $end),
            'current_page' => $page,
            'last_page' => max(1, (int) ceil($total / $perPage)),
            'total' => $total,
        ];
    }

    public function rows(PayPeriod $period, ?string $search): array
    {
        $query = $this->groupedQuery($period, $search);
        [$start, $end] = $this->range($period);

        $pairs = $query
            ->orderByRaw('LENGTH(att_raw_logs.pin)')
            ->orderBy('att_raw_logs.pin')
            ->orderBy('scan_date')
            ->get();

        return $this->buildRows($pairs, $start, $end);
    }

    private function range(PayPeriod $period): array
    {
        return [
            Carbon::parse($period->start_date)->startOfDay(),
            Carbon::parse($period->end_date)->endOfDay(),
        ];
    }

    private function groupedQuery(PayPeriod $period, ?string $search): Builder
    {
        [$start, $end] = $this->range($period);

        $query = RawLog::query()
            ->leftJoin('employees', 'employees.nip', '=', 'att_raw_logs.pin')
            ->whereBetween('att_raw_logs.scan_datetime', [$start->toDateTimeString(), $end->toDateTimeString()])
            ->selectRaw('att_raw_logs.pin as pin')
            ->selectRaw('MAX(att_raw_logs.employee_name) as raw_name')
            ->selectRaw('MAX(employees.name) as master_name')
            ->selectRaw('DATE(att_raw_logs.scan_datetime) as scan_date')
            ->groupBy('att_raw_logs.pin', DB::raw('DATE(att_raw_logs.scan_datetime)'));

        if ($search !== null && $search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('att_raw_logs.pin', 'like', "%{$search}%")
                    ->orWhere('att_raw_logs.employee_name', 'like', "%{$search}%")
                    ->orWhere('employees.name', 'like', "%{$search}%");
            });
        }

        return $query;
    }

    private function buildRows($pairs, Carbon $start, Carbon $end): array
    {
        if ($pairs->isEmpty()) {
            return [];
        }

        $pins = $pairs->pluck('pin')->unique()->values()->all();

        $employees = Employee::with(['position:id,name', 'department:id,name'])
            ->whereIn('nip', $pins)
            ->get()
            ->keyBy('nip');

        $scans = RawLog::query()
            ->whereIn('pin', $pins)
            ->whereBetween('scan_datetime', [$start->toDateTimeString(), $end->toDateTimeString()])
            ->orderBy('pin')
            ->orderBy('scan_datetime')
            ->get(['pin', 'scan_datetime'])
            ->groupBy(fn ($log) => $log->pin.'|'.Carbon::parse($log->scan_datetime)->format('Y-m-d'));

        $rows = [];

        foreach ($pairs as $pair) {
            $date = Carbon::parse($pair->scan_date)->format('Y-m-d');
            $employee = $employees->get($pair->pin);

            $rows[] = [
                'pin' => (string) $pair->pin,
                'nip' => (string) ($employee?->nip ?: $pair->pin),
                'name' => (string) ($employee?->name ?: ($pair->master_name ?: $pair->raw_name ?: '')),
                'position' => (string) ($employee?->position?->name ?? ''),
                'department' => (string) ($employee?->department?->name ?? ''),
                'date' => $date,
                'scans' => ($scans->get($pair->pin.'|'.$date) ?? collect())
                    ->take(4)
                    ->map(fn ($log) => Carbon::parse($log->scan_datetime)->format('H:i:s'))
                    ->values()
                    ->all(),
            ];
        }

        return $rows;
    }
}
