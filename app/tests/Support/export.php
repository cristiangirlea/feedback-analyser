<?php

// Read small fixtures in memory. The independent reader checks the directory and checksums too.
function exportFiles(string $zip): array
{
    expect(substr($zip, -22, 4))->toBe("PK\x05\x06");
    $files = [];
    $offset = 0;
    while (substr($zip, $offset, 4) === "PK\x03\x04") {
        $length = unpack('v', $zip, $offset + 26)[1];
        $name = substr($zip, $offset + 30, $length);
        $offset += 30 + $length;
        $stream = inflate_init(ZLIB_ENCODING_RAW);
        $files[$name] = inflate_add($stream, substr($zip, $offset), ZLIB_FINISH);
        $offset += inflate_get_read_len($stream) + 16;
    }
    expect(array_keys($files))->toBe(['README.txt', 'workspace.jsonl', 'sources.jsonl', 'comments.jsonl', 'segments.jsonl', 'themes.jsonl', 'questions.jsonl', 'investigations.jsonl']);

    return $files;
}

function exportRows(array $files, string $name): array
{
    return array_map(fn (string $line) => json_decode($line, true, 64, JSON_THROW_ON_ERROR), explode("\n", rtrim($files[$name.'.jsonl'])));
}
