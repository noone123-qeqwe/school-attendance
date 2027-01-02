<?php

return [
    'python' => env('FACE_MATCH_PYTHON', '/usr/bin/python3'),
    'detector_model' => env('FACE_MATCH_DETECTOR_MODEL', '/opt/face-models/yunet.onnx'),
    'recognizer_model' => env('FACE_MATCH_RECOGNIZER_MODEL', '/opt/face-models/sface.onnx'),
    'attendance_pad_model' => env('FACE_ATTENDANCE_PAD_MODEL', '/opt/face-models/anti-spoof-mn3.onnx'),
    'daemon_socket' => env('FACE_MATCH_DAEMON_SOCKET', ''),
    'daemon_idle_unload' => max(30, (int) env('FACE_MATCH_IDLE_UNLOAD', 1800)),
    'threads' => (string) env('FACE_MATCH_THREADS', 'adaptive'),
    'diagnostics' => (bool) env('FACE_MATCH_DIAGNOSTICS', false),
    'reference_cache_ttl' => max(0, (int) env('FACE_MATCH_REFERENCE_CACHE_TTL', 14 * 86400)),
    // Face check-in for students with consent and a saved face. Set to false to switch it off.
    'attendance_enabled' => (bool) env('FACE_ATTENDANCE_LIVENESS_ENABLED', true),
    'attendance_pad_threshold' => env('FACE_ATTENDANCE_PAD_THRESHOLD', 0.90),
    // MiniFASNet anti-spoof models. For these user IDs both must pass attendance_pad_threshold,
    // in place of attendance_pad_model, at registration, sign-in and face check-in.
    // Use * for everyone, or an empty list to turn them off.
    'context_pad_user_ids' => env('FACE_CONTEXT_PAD_USER_IDS', '*'),
    'context_pad_models' => [
        'v2' => env('FACE_SHADOW_MODEL_V2', '/opt/face-models/minifasnet-v2.onnx'),
        'v1se' => env('FACE_SHADOW_MODEL_V1SE', '/opt/face-models/minifasnet-v1se.onnx'),
    ],
    // These user IDs have no limit on refused face sign-ins until this time (app timezone), and those
    // refusals do not lock their password sign-in. Password and class check-in limits still apply.
    'limit_test_user_ids' => env('FACE_LIMIT_TEST_USER_IDS', '2'),
    'limit_test_until' => env('FACE_LIMIT_TEST_UNTIL', '2026-12-31 23:59:59'),
    // On an unrecognized device these user IDs must also turn their head left and right in a random order.
    // Use * for everyone, or leave it empty to turn the check off.
    'turn_check_user_ids' => env('FACE_TURN_CHECK_USER_IDS', '2'),
    // Strict check-in: the page opens on face instead of fingerprint, and face asks for the same turns on any device.
    // Test classes always use it.
    'attendance_strict_user_ids' => env('FACE_ATTENDANCE_STRICT_USER_IDS', ''),
    // A strict check-in asks one in this many fingerprint users for their face instead. 0 switches it off.
    'fingerprint_spot_check' => (int) env('FACE_ATTENDANCE_FINGERPRINT_SPOT_CHECK', 3),
    // Scores of every model are recorded for these user IDs until this date.
    'shadow_user_ids' => env('FACE_SHADOW_USER_IDS', '2'),
    'shadow_until' => env('FACE_SHADOW_UNTIL', '2027-01-06'),
    // Score at which a new scan counts as a face that another account already registered. Measured in docs/biometric-face-architecture.md.
    'duplicate_threshold' => env('FACE_DUPLICATE_THRESHOLD', 0.55),
    // How much closer a confirmed twin's live face must be to their own saved face than to their twin's.
    'twin_margin' => env('FACE_TWIN_MARGIN', 0.05),
    'threshold' => (function () {
        $threshold = env('FACE_MATCH_THRESHOLD');

        return $threshold === null || $threshold === '' ? 0.363 : $threshold;
    })(),
];
