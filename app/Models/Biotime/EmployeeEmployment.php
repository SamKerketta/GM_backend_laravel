<?php

namespace App\Models\Biotime;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class EmployeeEmployment extends Model
{
    use HasFactory;
    protected $connection = 'pgsql';
    protected $table = 'personnel_employment';
    public $timestamps = false;

    protected $guarded = [];
}
