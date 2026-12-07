<?php

namespace App\Imports\Reading;

/**
 * Physical lines of a stream, one at a time, in memory bounded by the limit whatever the file
 * holds: a line longer than the limit is read past and reported without its content, with the
 * number of quotes it held, so a CSV reader keeps its place. It can start anywhere in the file
 * and says where it is.
 */
final class LineReader
{
    private const int CHUNK_BYTES = 65536;

    private string $buffer = '';

    private int $position = 0;

    private int $line = 0;

    private int $offset = 0;

    private bool $ended = false;

    /**
     * @param  resource  $stream
     */
    public function __construct(private $stream, private readonly int $maxBytes)
    {
        $this->seek(0, 0);
    }

    // Goes on from a byte offset an earlier reader reported, with the lines it had read by then.
    public function seek(int $offset, int $line): void
    {
        fseek($this->stream, $offset);
        $this->buffer = '';
        $this->position = 0;
        $this->offset = $offset;
        $this->line = $line;
        $this->ended = false;
    }

    // The byte after the last line that was returned.
    public function offset(): int
    {
        return $this->offset;
    }

    // How many lines were read up to that byte.
    public function line(): int
    {
        return $this->line;
    }

    /**
     * @return array{int, string|null, int}|null the line number, the line (null when it is too long) and the quotes of a line too long; null at the end
     */
    public function next(): ?array
    {
        $line = '';
        $tooLong = false;
        $quotes = 0;
        $sawBytes = false;
        $atStart = $this->offset === 0;

        while (true) {
            $newline = strpos($this->buffer, "\n", $this->position);
            $end = $newline === false ? strlen($this->buffer) : $newline;
            $length = $end - $this->position;

            if ($length > 0 || $newline !== false) {
                $sawBytes = true;
            }

            if ($tooLong) {
                $quotes += substr_count($this->buffer, '"', $this->position, $length);
            } elseif (strlen($line) + $length > $this->maxBytes) {
                $tooLong = true;
                $quotes = substr_count($line, '"') + substr_count($this->buffer, '"', $this->position, $length);
                $line = '';
            } else {
                $line .= substr($this->buffer, $this->position, $length);
            }

            $this->offset += $length;

            if ($newline !== false) {
                $this->position = $newline + 1;
                $this->offset++;

                break;
            }

            $this->buffer = '';
            $this->position = 0;

            if ($this->ended || ! $this->fill()) {
                if (! $sawBytes) {
                    return null;
                }

                break;
            }
        }

        $this->line++;

        if ($tooLong) {
            return [$this->line, null, $quotes];
        }

        // A byte-order mark at the start of the file is not part of the first line.
        if ($atStart && str_starts_with($line, "\xEF\xBB\xBF")) {
            $line = substr($line, 3);
        }

        return [$this->line, str_ends_with($line, "\r") ? substr($line, 0, -1) : $line, 0];
    }

    private function fill(): bool
    {
        $chunk = fread($this->stream, self::CHUNK_BYTES);

        if ($chunk === false || $chunk === '') {
            $this->ended = true;

            return false;
        }

        $this->buffer = $chunk;

        return true;
    }
}
