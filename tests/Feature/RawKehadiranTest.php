<?php

namespace Tests\Feature;

use App\Modules\Attendance\Models\RawLog;
use App\Modules\Auth\Models\User;
use App\Modules\Employee\Models\Employee;
use App\Modules\Payroll\Models\PayPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class RawKehadiranTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        $user = User::create([
            'name' => 'Test HR',
            'email' => Str::lower(Str::random(8)).'@example.test',
            'password' => Hash::make('password'),
        ]);

        $user->assignRole(\Spatie\Permission\Models\Role::findOrCreate('hrmanager', 'web'));

        return $user;
    }

    private function employee(string $name, string $nip): Employee
    {
        return Employee::create([
            'uuid' => (string) Str::uuid(),
            'employee_code' => 'EMP-'.Str::upper(Str::random(6)),
            'nip' => $nip,
            'name' => $name,
            'gender' => 'L',
            'employment_status' => 'permanent',
            'join_date' => '2025-01-01',
            'is_active' => true,
        ]);
    }

    private function period(): PayPeriod
    {
        return PayPeriod::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Mei 2026',
            'period_year' => 2026,
            'period_month' => 5,
            'start_date' => '2026-04-25',
            'end_date' => '2026-05-24',
        ]);
    }

    private function log(string $pin, string $datetime, string $name = 'TANPA MASTER'): RawLog
    {
        return RawLog::create([
            'pin' => $pin,
            'employee_code' => $pin,
            'employee_name' => $name,
            'scan_datetime' => $datetime,
        ]);
    }

    public function test_list_mengelompokkan_scan_per_karyawan_per_hari(): void
    {
        $this->employee('SATYAHADI MURDITOMO', '1');
        $this->log('1', '2026-04-25 07:43:27', 'SATYAHADI MURDITOMO');
        $this->log('1', '2026-04-25 17:05:50', 'SATYAHADI MURDITOMO');
        $this->log('1', '2026-04-27 07:10:38', 'SATYAHADI MURDITOMO');

        $response = $this->actingAs($this->user(), 'sanctum')
            ->getJson('/api/v1/attendance/raw?period_id='.$this->period()->id);

        $response->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('data.0.pin', '1')
            ->assertJsonPath('data.0.nip', '1')
            ->assertJsonPath('data.0.name', 'SATYAHADI MURDITOMO')
            ->assertJsonPath('data.0.date', '2026-04-25')
            ->assertJsonPath('data.0.scans', ['07:43:27', '17:05:50'])
            ->assertJsonPath('data.1.date', '2026-04-27')
            ->assertJsonPath('data.1.scans', ['07:10:38']);
    }

    public function test_scan_lewat_tengah_malam_tetap_pada_tanggal_kalendernya(): void
    {
        $this->employee('SHIFT MALAM', '7');
        $this->log('7', '2026-05-02 23:59:00', 'SHIFT MALAM');
        $this->log('7', '2026-05-03 00:01:00', 'SHIFT MALAM');

        $response = $this->actingAs($this->user(), 'sanctum')
            ->getJson('/api/v1/attendance/raw?period_id='.$this->period()->id);

        $response->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('data.0.date', '2026-05-02')
            ->assertJsonPath('data.0.scans', ['23:59:00'])
            ->assertJsonPath('data.1.date', '2026-05-03')
            ->assertJsonPath('data.1.scans', ['00:01:00']);
    }

    public function test_list_membatasi_scan_menjadi_empat_dan_mengurutkan_pin_numerik(): void
    {
        $this->employee('DUA', '2');
        $this->employee('SEPULUH', '10');
        foreach (['06:00:00', '07:00:00', '08:00:00', '09:00:00', '10:00:00'] as $time) {
            $this->log('10', "2026-05-02 {$time}", 'SEPULUH');
        }
        $this->log('2', '2026-05-02 07:00:00', 'DUA');

        $response = $this->actingAs($this->user(), 'sanctum')
            ->getJson('/api/v1/attendance/raw?period_id='.$this->period()->id);

        $response->assertOk()
            ->assertJsonPath('data.0.pin', '2')
            ->assertJsonPath('data.1.pin', '10')
            ->assertJsonCount(4, 'data.1.scans')
            ->assertJsonPath('data.1.scans.3', '09:00:00');
    }

    public function test_export_menghasilkan_berkas_sesuai_sample(): void
    {
        $this->employee('DUA', '2');
        $this->employee('SEPULUH', '10');
        $this->log('10', '2026-05-02 06:00:00', 'SEPULUH');
        $this->log('10', '2026-05-02 07:00:00', 'SEPULUH');
        $this->log('2', '2026-04-25 07:43:27', 'DUA');
        $this->log('2', '2026-04-25 17:05:50', 'DUA');

        $response = $this->actingAs($this->user(), 'sanctum')
            ->get('/api/v1/attendance/raw/export?period_id='.$this->period()->id);

        $response->assertOk();
        $response->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->assertStringContainsString(
            'Raw Kehadiran Mei 2026.xlsx',
            (string) $response->headers->get('content-disposition')
        );

        $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($response->getFile()->getPathname())->getActiveSheet();

        $this->assertSame("25 APRIL-24 MEI'26", $sheet->getTitle());
        $this->assertSame('Pegawai', $sheet->getCell('A1')->getValue());
        $this->assertSame('Data scanlog', $sheet->getCell('G1')->getValue());
        $this->assertSame(
            ['PIN', 'NIP', 'Nama', 'Jabatan', 'Departemen', 'Kantor', 'Tanggal', 'Scan 1', 'Scan 2', 'Scan 3', 'Scan 4'],
            $sheet->rangeToArray('A2:K2')[0]
        );

        $this->assertSame('2', $sheet->getCell('A3')->getValue());
        $this->assertSame('2', $sheet->getCell('B3')->getValue());
        $this->assertSame('DUA', $sheet->getCell('C3')->getValue());
        $this->assertSame('25-04-2026', $sheet->getCell('G3')->getValue());
        $this->assertSame('07:43:27', $sheet->getCell('H3')->getValue());
        $this->assertSame('17:05:50', $sheet->getCell('I3')->getValue());
        $this->assertSame('', (string) $sheet->getCell('J3')->getValue());

        // PIN 10 setelah PIN 2 (numerik)
        $this->assertSame('10', $sheet->getCell('A4')->getValue());

        // Tata letak mengikuti sample: kolom A–G lebar 14, H–K lebar 7,
        // kedua baris header center, hanya baris 1 yang bold.
        $this->assertSame(14.0, $sheet->getColumnDimension('A')->getWidth());
        $this->assertSame(14.0, $sheet->getColumnDimension('G')->getWidth());
        $this->assertSame(7.0, $sheet->getColumnDimension('H')->getWidth());
        $this->assertSame(7.0, $sheet->getColumnDimension('K')->getWidth());
        $this->assertSame('center', $sheet->getStyle('A1')->getAlignment()->getHorizontal());
        $this->assertSame('center', $sheet->getStyle('A2')->getAlignment()->getHorizontal());
        $this->assertTrue($sheet->getStyle('A1')->getFont()->getBold());
        $this->assertFalse($sheet->getStyle('A2')->getFont()->getBold());
    }

    public function test_export_karyawan_tanpa_master_dan_periode_kosong(): void
    {
        $this->log('251', '2026-05-02 07:00:00', 'ORANG LAMA');

        $response = $this->actingAs($this->user(), 'sanctum')
            ->get('/api/v1/attendance/raw/export?period_id='.$this->period()->id);

        $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($response->getFile()->getPathname())->getActiveSheet();
        $this->assertSame('251', $sheet->getCell('A3')->getValue());
        $this->assertSame('251', $sheet->getCell('B3')->getValue());
        $this->assertSame('ORANG LAMA', $sheet->getCell('C3')->getValue());
        $this->assertSame('', (string) $sheet->getCell('D3')->getValue());

        $emptyPeriod = PayPeriod::create([
            'uuid' => (string) Str::uuid(), 'name' => 'Kosong', 'period_year' => 2026,
            'period_month' => 6, 'start_date' => '2026-05-25', 'end_date' => '2026-06-24',
        ]);

        $empty = $this->actingAs($this->user(), 'sanctum')
            ->get('/api/v1/attendance/raw/export?period_id='.$emptyPeriod->id);

        $empty->assertOk();
        $emptySheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($empty->getFile()->getPathname())->getActiveSheet();
        $this->assertSame(2, $emptySheet->getHighestRow());
    }

    public function test_list_menampilkan_pin_tanpa_master(): void
    {
        $this->log('251', '2026-05-02 07:00:00', 'ORANG LAMA');

        $response = $this->actingAs($this->user(), 'sanctum')
            ->getJson('/api/v1/attendance/raw?period_id='.$this->period()->id);

        $response->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.nip', '251')
            ->assertJsonPath('data.0.name', 'ORANG LAMA')
            ->assertJsonPath('data.0.position', '')
            ->assertJsonPath('data.0.department', '');
    }

    public function test_list_hanya_menampilkan_scan_dalam_periode(): void
    {
        $this->log('1', '2026-04-24 23:59:59', 'BATAS');
        $this->log('1', '2026-04-25 00:00:00', 'BATAS');
        $this->log('1', '2026-05-24 23:59:59', 'BATAS');
        $this->log('1', '2026-05-25 00:00:00', 'BATAS');

        $response = $this->actingAs($this->user(), 'sanctum')
            ->getJson('/api/v1/attendance/raw?period_id='.$this->period()->id);

        $response->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('data.0.date', '2026-04-25')
            ->assertJsonPath('data.0.scans', ['00:00:00'])
            ->assertJsonPath('data.1.date', '2026-05-24')
            ->assertJsonPath('data.1.scans', ['23:59:59']);
    }

    public function test_raw_menolak_user_tanpa_role_kehadiran(): void
    {
        $user = User::create([
            'name' => 'Tanpa Role',
            'email' => Str::lower(Str::random(8)).'@example.test',
            'password' => Hash::make('password'),
        ]);

        $period = $this->period();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/attendance/raw?period_id='.$period->id)
            ->assertForbidden();

        $this->actingAs($user, 'sanctum')
            ->get('/api/v1/attendance/raw/export?period_id='.$period->id)
            ->assertForbidden();
    }

    public function test_export_menolak_pemanggil_tanpa_login(): void
    {
        $this->getJson('/api/v1/attendance/raw/export?period_id=1')->assertUnauthorized();
    }
}
