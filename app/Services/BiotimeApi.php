<?php

namespace App\Services;

use App\Models\Biotime\PersonnelEmployee;
use Exception;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * | Biotime HTTP APIs (token auth and device sync)
 */
class BiotimeApi
{
    public const SYNC_FAILED_MESSAGE = "Synchronization is not done in the device, kindly do this manually.";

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
     * | Resync employees to the device
     * | @param employeeIds primary keys of personnel_employee
     */
    private function resyncToDevice(array $employeeIds): void
    {
        $response = $this->sendResync($employeeIds, Cache::get(self::TOKEN_CACHE_KEY) ?: $this->generateToken());

        // Saved token is no longer valid, create a new one and retry once
        if ($response->status() === 401) {
            $response = $this->sendResync($employeeIds, $this->generateToken());
        }

        if (!$response->successful())
            throw new Exception("Resync API returned HTTP " . $response->status() . ": " . $response->body());
    }

    private function sendResync(array $employeeIds, string $token): Response
    {
        return $this->client()
            ->withToken($token, 'Token')
            ->post('/personnel/api/employees/resync_to_device/', ['employees' => $employeeIds]);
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
