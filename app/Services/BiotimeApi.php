<?php

namespace App\Services;

use App\Models\Biotime\PersonnelEmployee;
use Exception;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * | Biotime HTTP APIs (token auth, device sync and employee delete)
 */
class BiotimeApi
{
    public const SYNC_FAILED_MESSAGE = "Synchronization is not done in the device, kindly do this manually.";
    public const DELETE_FAILED_MESSAGE = "Unable to delete the member from the device. Reason: ";

    private const TOKEN_CACHE_KEY = 'biotime_api_token';
    private const CONNECT_TIMEOUT = 3;  // seconds
    private const TIMEOUT         = 10; // seconds

    /**
     * | Push the member's employee record to the device
     * | Never throws, returns false if the sync is not done
     */
    public function syncMember($member): bool
    {
        if (!config('constants.BIOMETRIC_ENABLED', false)) {
            return true;
        }

        try {
            $employeeId = PersonnelEmployee::where('emp_code', $member->id)->value('id');
            if (!$employeeId)
                throw new Exception("employee not found");

            $this->resyncToDevice([$employeeId]);
            return true;
        } catch (Throwable $e) {
            Log::channel('biotime')->error("Biotime API: device sync failed for member id $member->id. " . $e->getMessage());
            return false;
        }
    }

    /**
     * | Delete the member's employee record from Biotime
     * | Never throws, returns the failure reason or null if deleted. An employee that does not exist counts as deleted
     */
    public function deleteMember($member): ?string
    {
        if (!config('constants.BIOMETRIC_ENABLED', false)) {
            return null;
        }

        try {
            $employeeId = PersonnelEmployee::where('emp_code', $member->id)->value('id');
            if (!$employeeId) {
                Log::channel('biotime')->warning("Biotime API: employee not found for member id $member->id, nothing to delete");
                return null;
            }

            $this->deleteEmployee($employeeId);
            return null;
        } catch (Throwable $e) {
            Log::channel('biotime')->error("Biotime API: delete failed for member id $member->id. " . $e->getMessage());
            return $this->failureReason($e);
        }
    }

    /**
     * | Short reason for the user, the full error is in the log
     */
    private function failureReason(Throwable $e): string
    {
        return match (true) {
            $e instanceof ConnectionException => "Biotime server is not reachable",
            $e instanceof QueryException      => "Biotime database error",
            default                           => Str::limit($e->getMessage(), 200),
        };
    }

    /**
     * | Resync employees to the device
     * | @param employeeIds primary keys of personnel_employee
     */
    private function resyncToDevice(array $employeeIds): void
    {
        $response = $this->sendWithToken('POST', '/personnel/api/employees/resync_to_device/', ['employees' => $employeeIds]);

        if (!$response->successful())
            throw new Exception("Resync API returned HTTP " . $response->status() . ": " . $response->body());
    }

    /**
     * | Delete an employee
     * | @param employeeId primary key of personnel_employee
     */
    private function deleteEmployee(int $employeeId): void
    {
        $response = $this->sendWithToken('DELETE', "/personnel/api/employees/$employeeId/");

        // 404 = already deleted
        if (!$response->successful() && $response->status() !== 404)
            throw new Exception("Delete API returned HTTP " . $response->status() . ": " . $response->body());
    }

    /**
     * | Send a request with the saved token
     */
    private function sendWithToken(string $method, string $url, array $body = []): Response
    {
        $options = $body ? ['json' => $body] : [];
        $send    = fn(string $token) => $this->client()->withToken($token, 'Token')->send($method, $url, $options);

        $response = $send(Cache::get(self::TOKEN_CACHE_KEY) ?: $this->generateToken());

        // Saved token is no longer valid, create a new one and retry once
        if ($response->status() === 401) {
            $response = $send($this->generateToken());
        }

        return $response;
    }

    /**
     * | Create a token and save it forever, it has no expiry
     */
    private function generateToken(): string
    {
        $response = $this->client()->post('/api-token-auth/', [
            'username' => config('services.biotime.username'),
            'password' => config('services.biotime.password'),
        ]);

        $token = $response->json('token');
        if (!$response->successful() || !$token)
            throw new Exception("Token API returned HTTP " . $response->status() . ": " . ($response->json('non_field_errors.0') ?? 'no token in response'));

        Cache::forever(self::TOKEN_CACHE_KEY, $token);
        return $token;
    }

    private function client(): PendingRequest
    {
        $baseUrl = config('services.biotime.base_url');
        if (!$baseUrl)
            throw new Exception("BIOTIME_API_BASE_URL is not set");

        return Http::baseUrl($baseUrl)
            ->acceptJson()
            ->withoutRedirecting() // a redirect to the login page must not count as success
            ->connectTimeout(self::CONNECT_TIMEOUT)
            ->timeout(self::TIMEOUT);
    }
}
