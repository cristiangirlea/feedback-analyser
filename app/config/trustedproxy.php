<?php

$proxies = array_values(array_filter(array_map(trim(...), explode(',', (string) env('TRUSTED_PROXIES', '')))));

return [

    // Addresses or ranges of the front proxy, comma separated. With none, forwarded
    // headers are ignored, so a client cannot pick the address its requests are counted under.
    'proxies' => $proxies === [] ? null : $proxies,

];
