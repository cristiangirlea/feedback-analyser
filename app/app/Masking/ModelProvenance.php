<?php

namespace App\Masking;

use Illuminate\Support\Facades\Config;

/**
 * Which model files made a span: the revision and the SHA-256 of each file, as the bridge's model
 * fetch recorded them in a `manifest.json` beside the files once it had checked each one against
 * its pinned hash. The app reads those manifests from the models volume (MASK_MODEL_MANIFEST_DIR);
 * it keeps no copy of the pins.
 */
final class ModelProvenance
{
    // The folders the bridge's redact task loads its models from, cased and uncased.
    public const array REDACT_FOLDERS = ['redact', 'redact-uncased'];

    /**
     * @return array{revision: string, file_hash: string}|null null when the manifests are missing or malformed
     */
    public static function redact(): ?array
    {
        $folder = rtrim(Config::string('masking.model_manifest_dir'), '/');

        if ($folder === '') {
            return null;
        }

        $revisions = [];
        $hashes = [];

        foreach (self::REDACT_FOLDERS as $name) {
            $raw = @file_get_contents("{$folder}/{$name}/manifest.json", length: 65536);
            $manifest = is_string($raw) ? json_decode($raw, true, 8) : null;

            if (! is_array($manifest)
                || ! is_string($manifest['repository'] ?? null) || preg_match('/\A[A-Za-z0-9._-]{1,96}\/[A-Za-z0-9._-]{1,96}\z/', $manifest['repository']) !== 1
                || ! is_string($manifest['revision'] ?? null) || preg_match('/\A[0-9a-f]{40}\z/', $manifest['revision']) !== 1
                || ! is_array($manifest['files'] ?? null) || $manifest['files'] === []) {
                return null;
            }

            $revisions[] = $manifest['repository'].'@'.$manifest['revision'];
            $files = $manifest['files'];
            ksort($files);

            foreach ($files as $file => $entry) {
                if (! is_string($file) || preg_match('/\A[A-Za-z0-9._-]{1,64}\z/', $file) !== 1
                    || ! is_array($entry) || ! is_string($entry['sha256'] ?? null) || preg_match('/\A[0-9a-f]{64}\z/', $entry['sha256']) !== 1) {
                    return null;
                }

                $hashes[] = "{$name}/{$file}:{$entry['sha256']}";
            }
        }

        return ['revision' => implode(',', $revisions), 'file_hash' => implode(',', $hashes)];
    }
}
