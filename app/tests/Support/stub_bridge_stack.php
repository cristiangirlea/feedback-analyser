<?php

/*
 * Sets up the stub bridge for the web check's stack, which runs it with PHP's built-in server
 * (stub_bridge_server.php) in a container of the app's check image. Arguments: the state file,
 * the folder for the model manifests the worker reads, the step every submission meets, and a
 * marker with the step a submission whose texts hold it meets instead. The manifests are fake,
 * shaped as the model fetch writes them, and readable by the worker's user.
 */

require dirname(__DIR__, 2).'/vendor/autoload.php';

use App\Masking\ModelProvenance;
use Tests\Support\StubBridge;

[, $state, $manifests, $default, $marker, $markerStep] = array_pad($argv, 6, '');

if ($state === '' || $manifests === '' || $default === '' || $marker === '' || $markerStep === '') {
    fwrite(STDERR, "usage: stub_bridge_stack.php STATE MANIFESTS DEFAULT_STEP MARKER MARKER_STEP\n");
    exit(2);
}

$bridge = StubBridge::create($state);
$bridge->otherwise($default);
$bridge->byText([$marker => $markerStep]);

foreach (array_keys(ModelProvenance::REDACT_FILES) as $index => $name) {
    $folder = "{$manifests}/{$name}";

    if (! is_dir($folder)) {
        mkdir($folder, 0755, true);
    }

    file_put_contents("{$folder}/manifest.json", json_encode([
        'repository' => "Example/stub-ner-{$index}",
        'revision' => str_repeat((string) ($index + 1), 40),
        'license' => 'none',
        'files' => ['tokenizer.json' => ['sha256' => str_repeat('a', 63).$index, 'bytes' => 1], 'model.onnx' => ['sha256' => str_repeat('b', 63).$index, 'bytes' => 1]],
    ], JSON_THROW_ON_ERROR));
    chmod("{$folder}/manifest.json", 0644);
}

echo "stub bridge ready\n";
