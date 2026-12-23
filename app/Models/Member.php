<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

use function PHPUnit\Framework\returnSelf;

class Member extends Model
{
    use HasFactory;
    protected $guarded = [];


    // Capitalize Name (e.g. TANNU SHARMA)
    public function getNameAttribute($value)
    {
        return strtoupper($value);
    }

    // Capitalize gender (e.g. Male, Female, Other)
    public function getGenderAttribute($value)
    {
        return ucfirst($value); // or strtoupper($value) if preferred
    }

    // Format membership_start as d-m-Y
    public function getMembershipStartAttribute($value)
    {
        return Carbon::parse($value)->format('d-m-Y');
    }

    // Format membership_end as d-m-Y
    public function getMembershipEndAttribute($value)
    {
        return $value ? Carbon::parse($value)->format('d-m-Y') : null;
    }

    // Getting Photo url
    public function getPhotoUrlAttribute()
    {
        return $this->photo ? url('storage/' . $this->photo) : null;
    }

    //
    public function getShiftNameAttribute()
    {
        return config('constants.SHIFT_TYPES')[$this->shift_id] ?? 'Unknown Shift';
    }

    /**
     * | Add Member Details
     * | member_id is the zero padded primary key (e.g. id 1 => 00001)
     */
    public function addMember($req)
    {
        return DB::transaction(function () use ($req) {
            // member_id is NOT NULL, so keep it blank until the id is known
            $member = Member::create(array_merge($req, ['member_id' => '']));
            $member->update([
                'member_id' => str_pad($member->id, 5, '0', STR_PAD_LEFT)
            ]);
            return $member;
        });
    }

    /**
     * | Edit Member Details
     */
    public function editMember($req)
    {
        $mMember = Member::findorfail($req['id']);
        $mMember->update($req);
    }

    /**
     * | Fetch Member List
     */
    public function fetchMember($name = null, $dueStatus = null)
    {
        $today = Carbon::now()->toDateString();
        $query = Member::select(
            '*',
            DB::raw("CONCAT('(storage/', photo) AS photo_url"),
            DB::raw("IF(membership_end < '$today' OR due_balance > 0, 1, 0) as due_status"),
            DB::raw("
            CASE  
                    when 
                        shift_id = 1 then 'Morning'
                    when 
                        shift_id = 2 then 'Evening'
                    ELSE 
                    'Others'
            END AS shift_name
   ")

        )
            ->where('status', 1)
            ->orderByDesc('due_status');

        if ($dueStatus != 1) {
            $query->orderBy('name');
        }

        if (!empty($name)) {
            $query->where('name', 'like', '%' . $name . '%')
                ->orwhere('phone', 'like', '%' . $name . '%');
        }

        if (!is_null($dueStatus)) {
            $query->havingRaw("IF(membership_end < '$today' OR due_balance > 0, 1, 0) = ?", [$dueStatus])
                ->orderByDesc('membership_end');
        }


        return $query;
    }

    /**
     * | Check Existance
     */
    public function checkPhoneExistanceByMemberId($id, $phone)
    {
        $result = self::where('status')
            ->where('id', '<>', $id)
            ->where('phone', $phone)
            ->exists();

        return $result;
    }

    // 
}
