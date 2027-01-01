<?php

use App\Support\Secret;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));
require __DIR__.'/../vendor/autoload.php';

$app = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$request = Request::capture();
$response = $kernel->handle($request);

// Only admitted calls count, including those that returned no ids.
$run = $request->attributes->getInt('agent_run_id');
if ($run > 0) {
    $name = substr($request->route()->getName(), strlen('tool.'));
    $data = json_decode($response->getContent(), true)['data'] ?? [];
    $ids = match ($name) {
        'get_comment', 'theme_stats' => isset($data['id']) ? [$data['id']] : [],
        'search_comments' => array_column($data['comments'] ?? [], 'id'),
        'related_themes' => array_column($data, 'id'),
        default => [],
    };
    $arguments = $request->only(['theme_id', 'comment_id', 'weeks', 'limit', 'first', 'second', 'theme_sentiment', 'words', 'from', 'to']);
    $line = json_encode(compact('name', 'arguments', 'ids'), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    if (preg_match(Secret::ANYWHERE, $line) === 0) {
        file_put_contents("/work/calls-{$run}.jsonl", $line."\n", FILE_APPEND | LOCK_EX);
    }
}
$response->send();
$kernel->terminate($request, $response);
