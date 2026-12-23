<?php

namespace App\Services;

use App\Models\Biotime\EmployeeEmployment;
use App\Models\Biotime\PersonnelEmployee;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Facades\Log;

class Biotime
{
    private const EMP_TYPE = 2;

    private $biometricEnabled;
    private $currentTime;
    public function __construct()
    {

        $this->biometricEnabled = config('constants.BIOMETRIC_ENABLED', false);
        $this->currentTime = Carbon::now();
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
            $employee = $mPersonalEmployee->create([
                'create_time' => $this->currentTime,
                'change_time' => $this->currentTime,
                'status' => 0,
                'emp_code' => $member->member_id,
                'first_name' => $splitName['first_name'],
                'last_name' => $splitName['last_name'],
                'update_time' => $this->currentTime,
                'hire_date' => $this->currentTime->format('Y-m-d'),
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
        }

        if ($isAdmission == false) {
            $employee = $mPersonalEmployee->where('emp_code', $member->member_id)->first();
            if (!$employee) {
                Log::warning("Biotime: employee not found for member id $member->member_id");
                throw new Exception("Biotime: employee not found for member id $member->member_id");
            }

            $employment = EmployeeEmployment::where('employee_id', $employee->id)->first();
            if (!$employment) {
                Log::warning("Biotime: employment not found for member id $member->member_id");
                throw new Exception("Biotime: employment not found for member id $member->member_id");
            }

            $employment->update([
                'end_date' => Carbon::createFromFormat('d-m-Y', $member->membership_end)->format('Y-m-d'),
            ]);
        }
    }
}
