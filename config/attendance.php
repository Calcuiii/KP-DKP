<?php

return [
    // Store SHA-256 digests only. Keep raw tokens in the caller's secret manager.
    'token_hash' => env('SI_MELAYUR_ATTENDANCE_TOKEN_HASH'),
    'previous_token_hash' => env('SI_MELAYUR_ATTENDANCE_PREVIOUS_TOKEN_HASH'),
    'can_verify' => env('SI_MELAYUR_ATTENDANCE_CAN_VERIFY', false),
    'mobile' => [
        'google_client_id' => env('ATTENDANCE_GOOGLE_WEB_CLIENT_ID'),
        'office' => [
            'active' => env('ATTENDANCE_OFFICE_ACTIVE', false),
            'latitude' => env('ATTENDANCE_OFFICE_LATITUDE'),
            'longitude' => env('ATTENDANCE_OFFICE_LONGITUDE'),
            'radius_meters' => env('ATTENDANCE_OFFICE_RADIUS_METERS'),
            'max_accuracy_meters' => env('ATTENDANCE_OFFICE_MAX_ACCURACY_METERS'),
        ],
    ],
];
