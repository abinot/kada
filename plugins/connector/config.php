<?php

return [
    'connector_allowed_hosts' => array_values(array_filter(array_map(
        'trim', explode(',', strtolower((string) env('KADA_CONNECTOR_ALLOWED_HOSTS', ''))),
    ))),
];
