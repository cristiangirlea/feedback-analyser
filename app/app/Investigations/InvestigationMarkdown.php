<?php

namespace App\Investigations;

final class InvestigationMarkdown
{
    // Escapes only what Markdown would act on, so the file also reads well as plain text.
    private static function plain(string $text): string
    {
        $reference = fn (array $match): string => '&#'.ord($match[0]).';';
        $text = (string) preg_replace('/[\\\\`*_\[\]<>|~&@]|:(?=\S)|(?<=www)\.|^[#+=:-]/im', '\\\\$0', $text);
        $text = (string) preg_replace('/^(\d+)([.)])/m', '$1\\\\$2', $text);
        // Spaces at the edge of a line, or in a row, would be dropped or make a code block.
        $text = (string) preg_replace_callback('/(?:^|(?<=\s))[ \t]|[ \t]$|[\x00-\x08\x0b-\x1f\x7f]|\n\z/m', $reference, $text);

        return str_replace("\n", "\\\n", $text);
    }

    // Some renderers make links after they resolve escapes. A fence keeps words from comments out of their reach.
    private static function block(string $text): string
    {
        preg_match_all('/`+/', $text, $ticks);
        $fence = str_repeat('`', max([2, ...array_map(strlen(...), $ticks[0])]) + 1);

        return $fence."\n".$text."\n".$fence;
    }

    private static function share(int|float|null $share): string
    {
        return $share === null ? 'unavailable' : number_format($share * 100, 1).'%';
    }

    /** @param array<string, mixed> $data */
    public static function render(array $data): string
    {
        $draft = $data['draft'];
        $figures = $draft['figures'];
        $blocks = [
            '# Investigation '.$data['id'], self::block($data['theme']['name']),
            'Approved on '.$draft['reviewed_at'].' at revision '.$draft['revision'].'.',
            '## What changed', self::plain($draft['changed']),
            '## Possible cause', self::plain($draft['cause_guess']),
            '## Action', ucfirst(str_replace('_', ' ', $draft['type'])).'.', self::plain($draft['text']),
            '## Figures', "Mentions {$figures['mentions']}, negative {$figures['negative']}, mixed {$figures['mixed']}.",
        ];
        foreach ([$figures['first'], $figures['second']] as $period) {
            $share = self::share($period['share']);
            $blocks[] = "{$period['from']} to {$period['to']}. Comments {$period['comments']}, mentions {$period['mentions']}, negative {$period['negative']}, mixed {$period['mixed']}, share {$share}.";
        }
        $blocks[] = '## Evidence';
        $blocks[] = $draft['doubt'] ? 'The comments disagree: some are negative and some are not.' : 'The figures show no clear disagreement.';
        if ($draft['lost_evidence']) {
            $blocks[] = 'All evidence has been lost.';
        }
        foreach ($draft['evidence'] as $row) {
            $blocks[] = 'Comment '.$row['comment_id'].($row['deleted'] ? ' ('.$row['note'].')' :
                ', '.($row['date'] ?? 'undated').', rating '.($row['rating'] ?? 'unknown').'.');
            if (! $row['deleted']) {
                $blocks[] = self::block($row['quote']);
            }
        }

        return implode("\n\n", $blocks)."\n";
    }
}
