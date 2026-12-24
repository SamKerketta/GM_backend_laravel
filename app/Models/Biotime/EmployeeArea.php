<?php

namespace App\Models\Biotime;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class EmployeeArea extends Model
{
    use HasFactory;
    protected $connection = 'pgsql';
    protected $table = 'personnel_employee_area';
    public $timestamps = false;

    protected $guarded = [];
}
