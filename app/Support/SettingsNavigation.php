<?php

namespace App\Support;

use App\Models\User;

class SettingsNavigation
{
    public static function dashboardUrl(?User $user, array $query = []): string
    {
        return route(match (true) {
            $user?->isAdmin() => 'admin.dashboard',
            $user?->isTeacher() => 'teacher.dashboard',
            $user?->isParent() => 'parent.dashboard',
            default => 'home',
        }, $query);
    }

    public static function accountRoute(User $user): string
    {
        return match (true) {
            $user->isAdmin() => 'admin.profile',
            $user->isTeacher() => 'teacher.profile',
            $user->isParent() => 'parent.profile',
            default => 'settings',
        };
    }

    public static function profileRoute(User $user): string
    {
        return match (true) {
            $user->isAdmin() => 'admin.profile',
            $user->isTeacher() => 'teacher.profile',
            $user->isParent() => 'parent.profile',
            default => 'profile',
        };
    }

    /**
     * Settings sidebar groups matching the Account, Security & attendance, and App structure.
     *
     * @return array<string, list<array{destination: string, icon: string, label: string, description: string, href?: string|null}>>
     */
    public static function groups(?User $user): array
    {
        if ($user?->isTeacher()) {
            return [
                'Account' => [
                    [
                        'destination' => 'profile',
                        'icon' => 'bi-person',
                        'label' => 'Profile',
                        'description' => 'Photo, employee details, and department info',
                    ],
                ],
                'Security' => [
                    [
                        'destination' => 'credentials',
                        'icon' => 'bi-lock',
                        'label' => 'Email, phone & password',
                        'description' => 'Update your contact and sign-in details',
                    ],
                    [
                        'destination' => 'biometrics',
                        'icon' => 'bi-fingerprint',
                        'label' => 'Fingerprint & face',
                        'description' => 'Register this device for fingerprint or face sign-in',
                    ],
                    [
                        'destination' => 'recovery',
                        'icon' => 'bi-key',
                        'label' => 'Recovery codes',
                        'description' => 'Backup keys for account access',
                    ],
                ],
                'Preferences' => [
                    [
                        'destination' => 'preferences',
                        'icon' => 'bi-sliders',
                        'label' => 'Notification preferences',
                        'description' => 'Email alerts, push notifications, and workspace options',
                    ],
                ],
            ];
        }

        $accountItems = [
            [
                'destination' => 'profile',
                'icon' => 'bi-person-circle',
                'label' => $user?->isStudent() ? 'My Profile' : 'Profile',
                'description' => $user?->isStudent() ? 'Photo and school information' : 'Photo and account information',
                // A student's details are shown once, on their profile page.
                'href' => $user?->isStudent() ? route('profile') : null,
            ],
        ];

        if ($user?->isStudent()) {
            $accountItems[] = [
                'destination' => 'family',
                'icon' => 'bi-people',
                'label' => 'Guardians',
                'description' => 'Manage who can view your attendance',
            ];
        }

        return [
            'Account' => $accountItems,
            'Security & attendance' => [
                [
                    'destination' => 'credentials',
                    'icon' => 'bi-shield-lock',
                    'label' => 'Email, phone & password',
                    'description' => 'Update your contact and sign-in details',
                ],
                [
                    'destination' => 'biometrics',
                    'icon' => 'bi-person-bounding-box',
                    'label' => 'Biometrics',
                    'description' => 'Face verification and device sign-in',
                ],
                [
                    'destination' => 'device',
                    'icon' => 'bi-phone',
                    'label' => 'Attendance device',
                    'description' => 'Manage the device you use to check in',
                ],
                [
                    'destination' => 'recovery',
                    'icon' => 'bi-life-preserver',
                    'label' => 'Recovery codes',
                    'description' => 'Backup keys for account access',
                ],
            ],
            'App' => [
                [
                    'destination' => 'preferences',
                    'icon' => 'bi-sliders',
                    'label' => 'Notifications & app',
                    'description' => 'Alerts, layout, and updates',
                ],
            ],
        ];
    }
}
