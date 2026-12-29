<?php

namespace App\Modules\Payroll\Support;

use App\Modules\Employee\Models\Employee;

class PayslipLeaveOverride
{
    /**
     * Karyawan yang sisa cutinya di slip gaji selalu ditampilkan 0.
     */
    public const ZERO_BALANCE_EMPLOYEE_CODES = ['50829', '50917', '50918', '50919'];

    /**
     * Paksa sisa cuti = 0 untuk karyawan tertentu di data slip.
     */
    public static function apply(array $leaveBalances, array $employeeIds): array
    {
        if (empty($employeeIds)) {
            return $leaveBalances;
        }

        $forceZeroIds = Employee::whereIn('employee_code', self::ZERO_BALANCE_EMPLOYEE_CODES)
            ->whereIn('id', $employeeIds)
            ->pluck('id')
            ->all();

        foreach ($forceZeroIds as $id) {
            $leaveBalances[$id] = 0;
        }

        return $leaveBalances;
    }
}
