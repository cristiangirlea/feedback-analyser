<?php

$proxies = array_values(array_filter(array_map(trim(...), explode(',', (string) env('TRUSTED_PROXIES', '')))));

// The development tools proxy shares a network with the analyst, so trust only the proxy's own address.
$tools = null;
if (env('APP_ENV') === 'local' && env('DEV_TOOLS_PROXY') === 'tools') {
    $tools = gethostbynamel('tools') ?: [];
    $proxies = array_merge($proxies, $tools);
}

return [
    'tool_peers' => $tools,

    // Addresses or ranges of the front proxy, comma separated. With none, forwarded
    // headers are ignored, so a client cannot pick the address its requests are counted under.
    'proxies' => $proxies === [] ? null : $proxies,

];
