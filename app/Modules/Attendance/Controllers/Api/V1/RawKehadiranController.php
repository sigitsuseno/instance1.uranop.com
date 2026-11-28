<?php

namespace App\Modules\Attendance\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Attendance\Services\RawKehadiranService;
use App\Modules\Payroll\Models\PayPeriod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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
}
