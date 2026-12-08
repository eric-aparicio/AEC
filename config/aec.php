<?php

return [
    // Self-service sign-up at /register (creates a new organization).
    // Set AEC_REGISTRATION=false on private installations.
    'registration' => (bool) env('AEC_REGISTRATION', true),
];
