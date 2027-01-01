<?php

$state = getenv('STUB_MODEL_STATE');
$script = json_decode(file_get_contents($state), true, flags: JSON_THROW_ON_ERROR);
$step = array_shift($script['steps']) ?? ['status' => 500];
$script['requests'][] = [
    'method' => $_SERVER['REQUEST_METHOD'],
    'path' => $_SERVER['REQUEST_URI'],
    'headers' => array_change_key_case(getallheaders()),
    'body' => json_decode(file_get_contents('php://input'), true, flags: JSON_THROW_ON_ERROR),
];
file_put_contents($state, json_encode($script, JSON_THROW_ON_ERROR), LOCK_EX);
usleep(1000 * ($step['delay'] ?? 0));
http_response_code($step['status'] ?? 200);
header('Content-Type: application/json');
foreach ($step['headers'] ?? [] as $header) {
    header($header);
}
echo json_encode($step['body'] ?? ['error' => ['message' => 'answerMarker']], JSON_THROW_ON_ERROR);
