<?php

namespace App\Imports;

use Closure;
use Illuminate\Support\Facades\Config;
use RuntimeException;

/**
 * The keyed hashes an import tells seen rows by, for one file of one source. A row without an
 * external id is told from its twins by its place among them, so the count of each kind of row
 * is kept while a file is read. A run that goes on in the middle of a file asks the rows
 * already written how many twins came before, instead of reading the file again.
 */
final class DedupKeys
{
    public const int MIN_KEY_BYTES = 32;

    private const string VERSION = 'v1';

    /** @var array<string, int> how often each row without an id was seen, by its keyed hash without the place */
    private array $seen = [];

    private readonly string $key;

    /**
     * @param  (Closure(list<string>): list<string>)|null  $written  which of the given keys the import's earlier rows carry; null for a file read from its start
     */
    public function __construct(private readonly int $workspaceId, private readonly int $sourceId, private readonly ?Closure $written = null)
    {
        $this->key = self::workspaceKey($workspaceId);
    }

    public static function isConfigured(): bool
    {
        return strlen(Config::string('imports.dedup_key')) >= self::MIN_KEY_BYTES;
    }

    // A key of the workspace's own, derived from the installation's.
    public static function workspaceKey(int $workspaceId): string
    {
        if (! self::isConfigured()) {
            throw new RuntimeException('IMPORT_DEDUP_KEY is not set, or is shorter than '.self::MIN_KEY_BYTES.' bytes.');
        }

        return hash_hmac('sha256', 'workspace:'.$workspaceId, Config::string('imports.dedup_key'), true);
    }

    public function for(MappedRow $row): string
    {
        return (string) $this->forBatch([$row])[0];
    }

    /**
     * The key of each row, in order; null for a bad row. With an external id the key covers the
     * id. Without one it covers every mapped field and how many rows exactly like this one came
     * before it in the file, so three identical answers get three keys and the same file gives
     * the same three.
     *
     * @param  list<MappedRow>  $rows
     * @return list<string|null>
     */
    public function forBatch(array $rows): array
    {
        $twins = [];

        foreach ($rows as $index => $row) {
            if ($row->isGood() && $row->externalId === null) {
                $twins[$index] = $this->hash(self::fields($row), raw: true);
            }
        }

        $this->countEarlier(array_values(array_unique(array_filter($twins, fn (string $twin): bool => ! isset($this->seen[$twin])))), $rows, $twins);
        $keys = [];

        foreach ($rows as $index => $row) {
            $keys[] = match (true) {
                ! $row->isGood() => null,
                $row->externalId !== null => $this->hash(['id', $row->externalId]),
                default => $this->hash([...self::fields($row), $this->seen[$twins[$index]] = ($this->seen[$twins[$index]] ?? 0) + 1]),
            };
        }

        return $keys;
    }

    /**
     * For kinds of row this run has not met yet: how many of each the earlier rows hold. Their
     * keys carry the places 1 to n without a gap, so n is found by doubling and then halving,
     * every kind in the same few questions.
     *
     * @param  list<string>  $unknown
     * @param  list<MappedRow>  $rows
     * @param  array<int, string>  $twins
     */
    private function countEarlier(array $unknown, array $rows, array $twins): void
    {
        if ($this->written === null) {
            return;
        }

        $fields = [];

        foreach ($twins as $index => $twin) {
            $fields[$twin] ??= self::fields($rows[$index]);
        }

        // Per kind: the highest place known to be written, the lowest known not to be, and the place asked next.
        $search = array_fill_keys($unknown, ['written' => 0, 'missing' => null, 'ask' => 1]);

        while ($search !== []) {
            $asked = [];

            foreach ($search as $twin => $state) {
                $asked[$this->hash([...$fields[$twin], $state['ask']])] = $twin;
            }

            $found = array_fill_keys(($this->written)(array_keys($asked)), true);

            foreach ($asked as $key => $twin) {
                $state = $search[$twin];

                if (isset($found[$key])) {
                    $state['written'] = $state['ask'];
                } else {
                    $state['missing'] = $state['ask'];
                }

                if ($state['missing'] !== null && $state['missing'] - $state['written'] === 1) {
                    $this->seen[$twin] = $state['written'];
                    unset($search[$twin]);

                    continue;
                }

                $state['ask'] = $state['missing'] === null ? $state['written'] * 2 : intdiv($state['written'] + $state['missing'], 2);
                $search[$twin] = $state;
            }
        }
    }

    /**
     * @return list<mixed>
     */
    private static function fields(MappedRow $row): array
    {
        return ['row', $row->text, $row->date, $row->rating, $row->language, $row->labels];
    }

    /**
     * @param  list<mixed>  $parts
     */
    private function hash(array $parts, bool $raw = false): string
    {
        $message = json_encode([self::VERSION, $this->workspaceId, $this->sourceId, ...$parts], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        return hash_hmac('sha256', $message, $this->key, $raw);
    }
}
