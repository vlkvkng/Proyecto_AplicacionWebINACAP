<?php

return [
    'rate_limits' => [
        'login' => (int) env('LOGIN_RATE_LIMIT', 5),
        'descargas' => (int) env('DOWNLOAD_RATE_LIMIT', 60),
        'intercambio' => (int) env('CSV_RATE_LIMIT', 30),
    ],
];
