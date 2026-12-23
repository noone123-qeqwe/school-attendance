<?php

return [
    'python' => env('FACE_MATCH_PYTHON', '/usr/bin/python3'),
    'detector_model' => env('FACE_MATCH_DETECTOR_MODEL', '/opt/face-models/yunet.onnx'),
    'recognizer_model' => env('FACE_MATCH_RECOGNIZER_MODEL', '/opt/face-models/sface.onnx'),
    'attendance_pad_model' => env('FACE_ATTENDANCE_PAD_MODEL', '/opt/face-models/anti-spoof-mn3.onnx'),
    'daemon_socket' => env('FACE_MATCH_DAEMON_SOCKET', ''),
    'daemon_idle_unload' => max(30, (int) env('FACE_MATCH_IDLE_UNLOAD', 300)),
    'threads' => (string) env('FACE_MATCH_THREADS', '1'),
    'diagnostics' => (bool) env('FACE_MATCH_DIAGNOSTICS', false),
    'reference_cache_ttl' => max(0, (int) env('FACE_MATCH_REFERENCE_CACHE_TTL', 86400)),
    'attendance_enabled' => (bool) env('FACE_ATTENDANCE_LIVENESS_ENABLED', false),
    'attendance_pad_threshold' => env('FACE_ATTENDANCE_PAD_THRESHOLD', 0.90),
    // Temporary test of candidate anti-spoof models. Scores are recorded for these user IDs
    // until this date and never affect a face check. Remove once a model has been chosen.
    'shadow_models' => [
        'v2' => env('FACE_SHADOW_MODEL_V2', '/opt/face-models/minifasnet-v2.onnx'),
        'v1se' => env('FACE_SHADOW_MODEL_V1SE', '/opt/face-models/minifasnet-v1se.onnx'),
    ],
    'shadow_user_ids' => env('FACE_SHADOW_USER_IDS', '2'),
    'shadow_until' => env('FACE_SHADOW_UNTIL', '2027-01-06'),
    'threshold' => (function () {
        $threshold = env('FACE_MATCH_THRESHOLD');

        return $threshold === null || $threshold === '' ? 0.363 : $threshold;
    })(),
];
