<?php

return [
    'source' => env('ELPJ_SOURCE', 'PRODAS'),
    'token' => env('ELPJ_INTEGRATION_TOKEN'),
    'contract_version' => 'event-lpj-v1',
    'allowed_event_types' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('ELPJ_EVENT_TYPES', 'ukt,kenshi')),
    ))),
];
