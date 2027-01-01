<?php

namespace App\Masking;

use Illuminate\Support\Facades\Config;

/**
 * Which model files made a span or a vector: the revision and the SHA-256 of each file, as the bridge's model
 * fetch recorded them in a `manifest.json` beside the files once it had checked each one against
 * its pinned hash. The app reads those manifests from the models volume (MASK_MODEL_MANIFEST_DIR, EMBED_MODEL_MANIFEST_DIR);
 * it keeps no copy of the pins. A manifest must name exactly the files the worker loads, each with
 * a SHA-256, and nothing it does not know; anything else is no provenance, and the stage pauses.
 */
final class ModelProvenance
{
    // The files the bridge's worker loads for its redact task, by folder (worker/ai_bridge/tasks.py at v0.7.0).
    public const array REDACT_FILES = [
        'redact' => ['model.onnx', 'tokenizer.json'],
        'redact-uncased' => ['model.onnx', 'tokenizer.json'],
    ];

    // The files it loads for its embed task.
    public const array EMBED_FILES = [
        'embed' => ['model.onnx', 'tokenizer.json'],
    ];

    public const array CLASSIFY_FILES = [
        'classify' => ['config.json', 'model.onnx', 'tokenizer.json'],
    ];

    // The keys the fetch writes, at the top of a manifest and for each file.
    private const array MANIFEST_KEYS = ['repository', 'revision', 'license', 'files'];

    private const array FILE_KEYS = ['sha256', 'bytes'];

    // The widths of the registry's columns these go to.
    public const int REVISION_COLUMN = 255;

    public const int FILE_HASH_COLUMN = 1024;

    // A manifest of the fetch is a few hundred bytes; a larger file is not one.
    private const int MANIFEST_BYTES = 4096;

    /**
     * @return array{revision: string, file_hash: string}|null null when the manifests are missing or malformed
     */
    public static function redact(): ?array
    {
        return self::of(Config::string('masking.model_manifest_dir'), self::REDACT_FILES);
    }

    /**
     * @return array{revision: string, file_hash: string}|null null when the manifest is missing or malformed
     */
    public static function embed(): ?array
    {
        return self::of(Config::string('embedding.model_manifest_dir'), self::EMBED_FILES);
    }

    /** @return array{revision: string, file_hash: string}|null */
    public static function rerank(): ?array
    {
        return self::of(Config::string('masking.model_manifest_dir'), ['rerank' => ['model.onnx', 'tokenizer.json']]);
    }

    /** @return array{revision: string, file_hash: string}|null */
    public static function classify(): ?array
    {
        return self::of(Config::string('sentiment.model_manifest_dir'), self::CLASSIFY_FILES);
    }

    /**
     * @param  array<string, list<string>>  $models  the files the worker loads, by folder
     * @return array{revision: string, file_hash: string}|null
     */
    private static function of(string $folder, array $models): ?array
    {
        $folder = rtrim($folder, '/');

        if ($folder === '') {
            return null;
        }

        $revisions = [];
        $hashes = [];

        foreach ($models as $name => $required) {
            $manifest = self::read("{$folder}/{$name}/manifest.json");

            if ($manifest === null) {
                return null;
            }

            $revisions[] = $manifest['repository'].'@'.$manifest['revision'];
            $files = $manifest['files'];

            if (! is_array($files) || array_diff(array_keys($files), $required) !== [] || array_diff($required, array_keys($files)) !== []) {
                return null;
            }

            foreach ($required as $file) {
                $entry = $files[$file];

                if (! is_array($entry) || array_diff(array_map('strval', array_keys($entry)), self::FILE_KEYS) !== []
                    || ! is_string($entry['sha256'] ?? null) || preg_match('/\A[0-9a-f]{64}\z/', $entry['sha256']) !== 1
                    || (array_key_exists('bytes', $entry) && (! is_int($entry['bytes']) || $entry['bytes'] < 1))) {
                    return null;
                }

                $hashes[] = "{$name}/{$file}:{$entry['sha256']}";
            }
        }

        $revision = implode(',', $revisions);
        $fileHash = implode(',', $hashes);

        if (strlen($revision) > self::REVISION_COLUMN || strlen($fileHash) > self::FILE_HASH_COLUMN) {
            return null;
        }

        return ['revision' => $revision, 'file_hash' => $fileHash];
    }

    /**
     * A manifest with only the keys the fetch writes, a repository and a full revision; its files are checked by the caller.
     *
     * @return array{repository: string, revision: string, files: mixed}|null
     */
    private static function read(string $path): ?array
    {
        $raw = @file_get_contents($path, length: self::MANIFEST_BYTES + 1);

        if (! is_string($raw) || strlen($raw) > self::MANIFEST_BYTES) {
            return null;
        }

        $manifest = json_decode($raw, true, 8);

        if (! is_array($manifest) || array_is_list($manifest) || array_diff(array_map('strval', array_keys($manifest)), self::MANIFEST_KEYS) !== []
            || ! is_string($manifest['repository'] ?? null) || preg_match('/\A[A-Za-z0-9._-]{1,64}\/[A-Za-z0-9._-]{1,64}\z/', $manifest['repository']) !== 1
            || ! is_string($manifest['revision'] ?? null) || preg_match('/\A[0-9a-f]{40}\z/', $manifest['revision']) !== 1
            || (array_key_exists('license', $manifest) && ! is_string($manifest['license']))
            || ! array_key_exists('files', $manifest)) {
            return null;
        }

        /** @var array{repository: string, revision: string, files: mixed} $manifest */
        return $manifest;
    }
}
