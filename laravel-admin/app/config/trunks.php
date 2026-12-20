<?php

return [
    'address' => env('PBX_PRIVATE_BIND_ADDRESS'),
    'port' => (int) env('SIP_APPLY_PORT', 5000),
    'token' => env('SIP_APPLY_TOKEN'),
    'hosts' => array_filter(array_map('trim', explode(',', env('SIP_TRUNK_HOSTS', '')))),
];
