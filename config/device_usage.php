<?php

return [
    'temporary_idle_minutes' => (int) env('TEMPORARY_DEVICE_IDLE_MINUTES', 15),
    'personal_idle_minutes' => (int) env('PERSONAL_DEVICE_IDLE_MINUTES', 120),
    'temporary_max_hours' => (int) env('TEMPORARY_DEVICE_MAX_HOURS', 8),
    'remember_days' => (int) env('PERSONAL_DEVICE_REMEMBER_DAYS', 30),
    'confirmation_minutes' => 5,
];
