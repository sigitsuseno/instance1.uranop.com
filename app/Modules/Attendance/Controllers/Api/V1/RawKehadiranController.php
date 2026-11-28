<?php

namespace App\Modules\Attendance\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Attendance\Exports\RawKehadiranExport;
use App\Modules\Attendance\Services\RawKehadiranService;
use App\Modules\Payroll\Models\PayPeriod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;

class RawKehadiranController extends Controller
{
    public function __construct(private RawKehadiranService $service)
    {
    }

    /**
     * GET /api/v1/attendance/raw
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'period_id' => ['required', 'exists:pay_periods,id'],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:500'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $period = PayPeriod::findOrFail($validated['period_id']);

        return response()->json($this->service->paginate(
            $period,
            $validated['search'] ?? null,
            (int) ($validated['per_page'] ?? 100),
            (int) ($validated['page'] ?? 1),
        ));
    }

    /**
     * GET /api/v1/attendance/raw/export
     */
    public function export(Request $request)
    {
        $validated = $request->validate([
            'period_id' => ['required', 'exists:pay_periods,id'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $period = PayPeriod::findOrFail($validated['period_id']);
        $label = $this->periodLabel($period);
        $rows = $this->service->rows($period, $validated['search'] ?? null);

        return Excel::download(
            new RawKehadiranExport($rows, $label),
            "Raw Kehadiran {$period->name}.xlsx"
        );
    }

    /**
     * Label periode gaya sample: "25 APRIL-24 MEI'26".
     */
    private function periodLabel(PayPeriod $period): string
    {
        if (! $period->start_date || ! $period->end_date) {
            return $period->name;
        }

        $months = [
            1 => 'JANUARI', 2 => 'FEBRUARI', 3 => 'MARET', 4 => 'APRIL',
            5 => 'MEI', 6 => 'JUNI', 7 => 'JULI', 8 => 'AGUSTUS',
            9 => 'SEPTEMBER', 10 => 'OKTOBER', 11 => 'NOVEMBER', 12 => 'DESEMBER',
        ];

        $start = $period->start_date;
        $end = $period->end_date;

        return $start->format('d').' '.$months[(int) $start->format('n')]
            .'-'.$end->format('d').' '.$months[(int) $end->format('n')]
            ."'".$end->format('y');
    }
}
