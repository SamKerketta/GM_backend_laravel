<?php

namespace App\Services;

use App\Models\Biotime\EmployeeArea;
use App\Models\Biotime\EmployeeEmployment;
use App\Models\Biotime\PersonnelEmployee;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Exception;
use Illuminate\Support\Facades\Log;

class Biotime
{
    private const EMP_TYPE = 2;
    private const AREA_ID = 2; // Authorize

    private $biometricEnabled;
    private $currentTime;
    public function __construct()
    {

        $this->biometricEnabled = config('constants.BIOMETRIC_ENABLED', false);
        $this->currentTime = Carbon::now();
    }

    /**
     * | Permanently delete the member's employee and employment records from Biotime
     */
    public function deleteMember($member)
    {
        if (!$this->biometricEnabled) {
            return;
        }

        $employee = PersonnelEmployee::where('emp_code', $member->id)->first();
        if (!$employee) {
            Log::channel('biotime')->warning("Biotime: employee not found for member id $member->id");
            return;
        }

        try {
            DB::connection('pgsql')->transaction(function () use ($employee) {
                // Biotime checks foreign keys only at commit by default, check them on delete instead
                DB::connection('pgsql')->statement('SET CONSTRAINTS ALL IMMEDIATE');
                EmployeeArea::where('employee_id', $employee->id)->delete();
                EmployeeEmployment::where('employee_id', $employee->id)->delete();
                $employee->delete();
            });
        } catch (QueryException $e) {
            // 23503 = foreign key violation
            if ($e->getCode() === '23503') {
                Log::channel('biotime')->error("Biotime: delete blocked for member id $member->id. " . $e->getMessage());
                throw new Exception("Member cannot be deleted because Biotime still has linked records (attendance, fingerprint etc.) for member id $member->id");
            }
            throw $e;
        }
    }

    // 
    public function adjustMembers($member, $isAdmission)
    {
        if (!$this->biometricEnabled) {
            return;
        }

        $mPersonalEmployee = new PersonnelEmployee();
        $splitName = splitFullName($member->name);
        if ($isAdmission) {
            // Save all three records or none
            DB::connection('pgsql')->transaction(function () use ($mPersonalEmployee, $member, $splitName) {
                $employee = $mPersonalEmployee->create([
                    'create_time' => $this->currentTime,
                    'change_time' => $this->currentTime,
                    'status' => 0,
                    'emp_code' => $member->id,
                    'first_name' => $splitName['first_name'],
                    'last_name' => $splitName['last_name'],
                    'update_time' => $this->currentTime,
                    'hire_date' => Carbon::createFromFormat('d-m-Y', $member->membership_start)->format('Y-m-d'),
                    'verify_mode' => -1,
                    'emp_type' => self::EMP_TYPE,
                    'enable_payroll' => true,
                    'app_status' => 1,
                    'app_role' => 1,
                    'is_active' => true,
                    'department_id' => 1,
                    'position_id' => 1,
                    'company_id' => 1,
                ]);

                $data = EmployeeEmployment::create([
                    'employment_type' => self::EMP_TYPE,
                    'start_date'      => Carbon::createFromFormat('d-m-Y', $member->membership_start)->format('Y-m-d'),
                    'end_date'        => Carbon::createFromFormat('d-m-Y', $member->membership_end)->format('Y-m-d'),
                    'active_time'     => now(),
                    'inactive_time'   => null,
                    'employee_id'     => $employee->id,
                ]);

                EmployeeArea::create([
                    'employee_id' => $employee->id,
                    'area_id'     => self::AREA_ID,
                ]);
            });
        }

        if ($isAdmission == false) {
            $employee = $mPersonalEmployee->where('emp_code', $member->id)->first();
            if (!$employee) {
                Log::channel('biotime')->warning("Biotime: employee not found for member id $member->id");
                throw new Exception("Biotime: employee not found for member id $member->id");
            }

            $employment = EmployeeEmployment::where('employee_id', $employee->id)->first();
            if (!$employment) {
                Log::channel('biotime')->warning("Biotime: employment not found for member id $member->id");
                throw new Exception("Biotime: employment not found for member id $member->id");
            }

            $employment->update([
                'end_date' => Carbon::createFromFormat('d-m-Y', $member->membership_end)->format('Y-m-d'),
            ]);
        }
    }
}
