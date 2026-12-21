<?php

namespace App\Services;

use App\Models\StaffNotification;
use App\Models\StaffPushDevice;
use App\Support\UdoLanguage;
use Google\Auth\ApplicationDefaultCredentials;
use Google\Auth\Credentials\ServiceAccountCredentials;
use Google\Auth\HttpHandler\HttpHandlerFactory;
use GuzzleHttp\Client;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class FcmPush
{
    public function send(StaffNotification $notice, StaffPushDevice $device): void
    {
        $project = (string) config('services.fcm.project_id');
        if (! preg_match('/\A[a-z][a-z0-9-]{4,28}[a-z0-9]\z/', $project)) {
            return;
        }

        $body = match ($notice->type) {
            'lead_created' => 'A new lead is in your inbox.',
            'test_drive_scheduled' => 'One of your leads booked a test drive.',
            default => null,
        };

        if ($body === null) {
            return;
        }

        $body = UdoLanguage::text($device->language, $body);

        try {
            $response = Http::withToken($this->accessToken($project))->timeout(8)
                ->post("https://fcm.googleapis.com/v1/projects/{$project}/messages:send", [
                    'message' => [
                        'fid' => $device->installation_id,
                        'notification' => ['title' => 'CAI Mahindra UDO', 'body' => $body],
                        'android' => [
                            'ttl' => '900s',
                            'notification' => ['tag' => 'udo-inbox-'.$notice->id, 'visibility' => 'PRIVATE'],
                        ],
                    ],
                ]);
        } catch (Throwable) {
            throw new RuntimeException('Firebase push could not be sent.');
        }

        if (collect($response->json('error.details', []))->contains('errorCode', 'UNREGISTERED')) {
            StaffPushDevice::whereKey($device->id)
                ->where('personal_access_token_id', $device->personal_access_token_id)->delete();

            return;
        }

        if ($response->tooManyRequests() || $response->serverError()) {
            throw new RuntimeException('Firebase push returned a retryable error.');
        }

        if ($response->failed()) {
            logger()->warning('fcm.push.rejected', ['status' => $response->status()]);
        }
    }

    private function accessToken(string $project): string
    {
        return Cache::remember('udo.fcm.access_token.'.$project, now()->addMinutes(45), function (): string {
            $scope = ['https://www.googleapis.com/auth/firebase.messaging'];
            $path = config('services.fcm.credentials');
            $handler = HttpHandlerFactory::build(new Client(['connect_timeout' => 3, 'timeout' => 6]));
            $credentials = $path
                ? new ServiceAccountCredentials($scope, $path)
                : ApplicationDefaultCredentials::getCredentials($scope, $handler);

            $token = $credentials->fetchAuthToken($handler)['access_token'] ?? null;
            if (! is_string($token) || $token === '') {
                throw new RuntimeException('Firebase access token is unavailable.');
            }

            return $token;
        });
    }
}
