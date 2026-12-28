<?php

namespace App\Services\PhoneNotifications;

/** Reads the two Firebase files. Anything incomplete counts as not set up. */
class FirebaseSettings
{
    public function ready(): bool
    {
        return $this->serviceAccount() !== null && $this->androidApp() !== null;
    }

    /** @return array{project_id: string, client_email: string, private_key: string}|null */
    public function serviceAccount(): ?array
    {
        $file = $this->json(config('phone_notifications.service_account'));
        foreach (['project_id', 'client_email', 'private_key'] as $key) {
            if (!is_string($file[$key] ?? null) || $file[$key] === '') {
                return null;
            }
        }

        return [
            'project_id' => $file['project_id'],
            'client_email' => $file['client_email'],
            'private_key' => $file['private_key'],
        ];
    }

    /**
     * What the app needs to register with Firebase. These values are not secret.
     *
     * @return array{projectId: string, senderId: string, appId: string, apiKey: string}|null
     */
    public function androidApp(): ?array
    {
        $file = $this->json(config('phone_notifications.android'));
        foreach ((array) ($file['client'] ?? []) as $client) {
            if (data_get($client, 'client_info.android_client_info.package_name') !== config('phone_notifications.android_package')) {
                continue;
            }
            $app = [
                'projectId' => data_get($file, 'project_info.project_id'),
                'senderId' => data_get($file, 'project_info.project_number'),
                'appId' => data_get($client, 'client_info.mobilesdk_app_id'),
                'apiKey' => data_get($client, 'api_key.0.current_key'),
            ];
            $complete = collect($app)->every(fn ($value) => is_string($value) && $value !== '');

            // Files from two different projects would register phones that can never be reached.
            return $complete && $app['projectId'] === ($this->serviceAccount()['project_id'] ?? null) ? $app : null;
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function json(mixed $value): array
    {
        $value = is_string($value) ? trim($value) : '';
        if ($value !== '' && $value[0] !== '{') {
            $value = (string) base64_decode($value, true);
        }
        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : [];
    }
}
