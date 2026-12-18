<?php

return [
    'hosts' => array_filter(array_map('trim', explode(',', env('SIP_TRUNK_HOSTS', '')))),
];
