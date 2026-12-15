<?php

namespace App\Models\Biotime;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PersonnelEmployee extends Model
{
    use HasFactory;
    protected $connection = 'pgsql';
    protected $table = 'personnel_employee';
    protected $guarded = [];
    public $timestamps = false;
}
