<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreMemberRequest;
use App\Http\Requests\UpdateMemberRequest;
use App\Models\AttendanceLog;
use App\Models\Member;
use App\Models\Transaction;
use App\Services\BiotimeApi;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MemberController extends Controller
{
    /**
     * ================== CRUD OF MEMBERS ======================
     */

    /**
     * | Add Members Data in Member table
     */
    public function createMember(StoreMemberRequest $request)
    {
        try {
            $paymentController  = new PaymentController;
            $mMember            = new Member();
            $mreqs         = $this->makeMemberRequest($request);

            // 🟡 Handle photo upload
            if ($request->hasFile('photo')) {
                $photoPath = $request->file('photo')->store('members', 'public');
                $mreqs['photo'] = $photoPath; // saved as: members/xyz.jpg
            }

            DB::beginTransaction();
            $memberDetails = $mMember->addMember($mreqs);
            $msg           = "Member has been added succesfully and member id is  $memberDetails->id";

            if ($request->isPayment == true) {
                $paymentReqs =  new Request([
                    'memberId'         => $memberDetails->id,
                    'forMonth'         => $request->forMonth,
                    "amountPaid"       => $request->amountPaid,
                    "paymentFor"       => $request->paymentFor,
                    "paymentDate"      => $request->paymentDate,
                    "paymentMethod"    => $request->paymentMethod,
                    "monthFrom"        => $request->membershipStart,
                    "planId"           => $request->planId,
                    "discount"         => $request->discount,
                    "isPartialPayment" => $request->isPartialPayment ?? false,
                    "isAdmission"      => $request->isAdmission ?? false,
                ]);
                $paymentDetails = $paymentController->offlinePayment($paymentReqs, false); // device is synced after the commit below
                if (!$paymentDetails->original['status'])
                    throw new Exception($paymentDetails->original['message']);

                $invoiceNo = $paymentDetails->original['data'];
                $msg = "Member has been added succesfully. Member id is $memberDetails->id & Invoice No is $invoiceNo";
            }

            DB::commit();

            // The employee is created in Biotime only on admission. Member is already saved, so a failed sync only adds a message
            if ($request->isPayment == true && to_bool($request->isAdmission) && !(new BiotimeApi())->syncMember($memberDetails))
                $msg .= ". " . BiotimeApi::SYNC_FAILED_MESSAGE;

            return responseMsg(true, $msg, "");
        } catch (Exception $e) {
            DB::rollBack(0); // undo everything, including the payment's inner transaction
            return responseMsg(false, $e->getMessage(), "");
        }
    }

    /**
     * | Fetch all Member List
     */
    public function memberList(Request $request)
    {
        try {
            $perPage    = $request->perPage ?? 10;
            $name       = $request->name;
            $dueStatus  = $request->dueStatus;

            $mMember    = new Member();
            $memberList = $mMember->fetchMember($name, $dueStatus)
                ->paginate($perPage);


            return responseMsg(true, "List of Members", $memberList);
        } catch (Exception $e) {
            return responseMsg(false, $e->getMessage(), "");
        }
    }

    /**
     * | Deletion of the Member
     */
    public function deleteMember(Request $request)
    {
        try {
            $request->validate([
                'id' => 'required'
            ]);
            $member = Member::find($request->id);
            if (!$member)
                throw new Exception("Invalid member");

            $member->update(['status' => '0']);
            $msg = "Member Deleted Succesfully";

            // Member is already deleted here, so a failed device delete only adds a message
            $reason = (new BiotimeApi())->deleteMember($member);
            if ($reason)
                $msg .= ". " . BiotimeApi::DELETE_FAILED_MESSAGE . $reason;

            return responseMsg(true, $msg, "");
        } catch (Exception $e) {
            return responseMsg(false, $e->getMessage(), "");
        }
    }

    /**
     * | Update Member Details
     */
    public function updateMember(UpdateMemberRequest $request)
    {
        $mMember    = new Member();
        try {
            if (isset($request->phone)) {
                $existance =  $mMember->checkPhoneExistanceByMemberId($request->id, $request->phone);
                if ($existance) {
                    throw new Exception("The Mobile No Already Existing to other member");
                }
            }
            $mreqs = [
                "id"                => $request->id,
                "name"              => $request->name,
                "dob"               => $request->dob,
                "gender"            => $request->gender,
                "email"             => $request->email,
                "phone"             => $request->phone,
                "address"           => $request->address,
            ];

            // 🟡 Handle photo upload
            if ($request->hasFile('photo')) {
                $photoPath = $request->file('photo')->store('members', 'public');
                $mreqs['photo'] = $photoPath; // saved as: members/xyz.jpg
            }

            $mMember->editMember($mreqs);
            return responseMsg(true, "Member Details Updated", "");
        } catch (Exception $e) {
            return responseMsg(false, $e->getMessage(), "");
        }
    }

    /**
     * | Get Member Details By Id
     */
    public function getMemberDetail(Request $request)
    {
        try {
            $request->validate(['id' => 'required']);
            $memberDetails = Member::find($request->id);

            return responseMsg(true, "Member Details", $memberDetails);
        } catch (Exception $e) {
            return responseMsg(false, $e->getMessage(), "");
        }
    }

    /**
     * | Make Member Request Format
     */
    public function makeMemberRequest($request)
    {
        return [
            "name"              => $request->name,
            "dob"               => $request->dob,
            "gender"            => $request->gender,
            "email"             => $request->email,
            "phone"             => $request->phone,
            "address"           => $request->address,
            "membership_start"  => $request->membershipStart,
            "membership_end"    => $request->endDate,
            "plan_id"           => $request->planId,
            "shift_id"          => $request->shiftId,
            "assigned_trainer"  => $request->assignedTrainer, // optional
            "id_proof"          => $request->idProof,
            "status"            => $request->status ?? 1
        ];
    }

    /**
     * | Biometric Logs
     */
    public function storeBiometric(Request $request)
    {
        try {
            $logData = $request->all();

            // Example: match user_id to member
            $member = Member::where('id', $logData['user_id'])->first();

            if ($member) {
                AttendanceLog::create([
                    'member_id'    => $member->id,
                    'checkin_time' => $logData['timestamp'],
                    'method'       => $logData['method'] ?? 'Unknown'
                ]);
            }
            return responseMsg(true, "Biomertic data stored", "");
        } catch (Exception $e) {
            return responseMsg(false, $e->getMessage(), "");
        }
    }
}
