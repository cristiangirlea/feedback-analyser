<?php

namespace App\Workspaces;

use RuntimeException;

// Fixed ASCII names and raw DEFLATE let each file go straight to the client.
final class ZipStream
{
    private const int ZIP64 = 0xFFFFFFFF;

    private int $offset = 0;

    private int $files = 0;

    private string $directory = '';

    /** @param int $until The deadline on the clock of hrtime(). */
    public function __construct(private readonly int $until, private readonly int $limit = self::ZIP64) {}

    /** @param iterable<string> $chunks */
    public function file(string $name, iterable $chunks): void
    {
        $start = $this->offset;
        // Bit 3 puts the CRC and sizes after the data, so no header needs a rewrite.
        $fields = pack('v5', 20, 8, 8, 0, 33);
        $this->send("PK\x03\x04".$fields.pack('V3v2', 0, 0, 0, strlen($name), 0).$name);
        $data = $this->offset;
        $size = 0;
        $crc = hash_init('crc32b');
        $stream = deflate_init(ZLIB_ENCODING_RAW, ['level' => 1]);
        if ($stream === false) {
            throw new RuntimeException('Cannot start compression.');
        }
        foreach ($chunks as $chunk) {
            $size += strlen($chunk);
            if ($size >= $this->limit) {
                throw new RuntimeException('The file needs ZIP64.');
            }
            hash_update($crc, $chunk);
            $this->send(deflate_add($stream, $chunk, ZLIB_NO_FLUSH));
        }
        $this->send(deflate_add($stream, '', ZLIB_FINISH));
        $sizes = strrev(hash_final($crc, true)).pack('V2', $this->offset - $data, $size);
        $this->send("PK\x07\x08".$sizes);
        $this->directory .= "PK\x01\x02".pack('v', 20).$fields.$sizes.pack('v5V2', strlen($name), 0, 0, 0, 0, 0, $start).$name;
        $this->files++;
    }

    public function finish(): void
    {
        $this->send($this->directory."PK\x05\x06".pack('v4V2v', 0, 0, $this->files, $this->files, strlen($this->directory), $this->offset, 0));
    }

    private function send(string|false $bytes): void
    {
        if ($bytes === false || $this->offset + strlen($bytes) >= $this->limit) {
            throw new RuntimeException('Cannot write the ZIP.');
        }
        if (hrtime(true) > $this->until) {
            throw new RuntimeException('The export took too long.');
        }
        if ($bytes !== '') {
            $this->offset += strlen($bytes);
            echo $bytes;
            flush();
        }
        if (connection_aborted()) {
            throw new RuntimeException('The client disconnected.');
        }
    }
}
