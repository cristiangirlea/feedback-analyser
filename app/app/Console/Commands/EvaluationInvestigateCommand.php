<?php

namespace App\Console\Commands;

use App\Enums\AgentRunStatus as Status;
use App\Enums\Role;
use App\Investigations\Investigations;
use App\Models\AgentRun;
use App\Models\Alert;
use App\Models\AnalysisRun;
use App\Models\Comment;
use App\Models\Draft;
use App\Models\Membership;
use App\Models\RegisteredModel;
use App\Models\Segment;
use App\Models\Sentiment;
use App\Models\Source;
use App\Models\Theme;
use App\Models\ThemeAssignment;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Secret;
use App\Support\WorkspaceContext;
use App\Trends\Trend;
use App\Trends\WeeklyCounts;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class EvaluationInvestigateCommand extends Command
{
    use EvaluationReport;
    use EvaluationScratch;

    private const int GRACE_SECONDS = 60;

    protected $signature = 'evaluation:investigate {--tasks=} {--comments=} {--output=} {--model=} {--scratch} {--demo}';

    protected $description = 'Run investigations in an empty scratch database. The data is committed for the analyst and its tools: throw the database away afterwards.';

    private string $failure;

    /** @var array<int, string> */
    private array $comments = [];

    /** @var array<int, string> */
    private array $themes = [];

    public function handle(WorkspaceContext $context, Investigations $runs): int
    {
        $tasks = $this->option('tasks');
        $comments = $this->option('comments');
        $output = $this->option('output');
        $error = $this->scratchError($tasks, $comments, $output);
        if ($error !== null) {
            return $this->report($error, self::INVALID);
        }
        $folder = dirname($output).'/.investigations-'.bin2hex(random_bytes(12));
        if (! @mkdir($folder, 0700)) {
            return $this->report('output_failed', self::FAILURE);
        }

        $original = Config::getMany(['queue.default', 'agent.tokens', 'agent.poll_seconds']);
        $date = now('UTC')->toIso8601ZuluString();
        $started = hrtime(true);
        $this->failure = 'unsafe_database';
        $this->comments = $this->themes = [];
        try {
            if ($this->option('demo')) {
                Config::set(['agent.tokens' => 8100, 'agent.poll_seconds' => 1]);
            }
            $workspace = DB::transaction(function () use ($context, $tasks, $comments) {
                $this->guardDatabase();
                $this->failure = 'input_failed';
                Config::set('queue.default', 'sync');
                $workspace = Workspace::query()->create(['name' => 'Evaluation', 'trend_minimum' => 1]);
                $context->run($workspace->id, fn () => $this->seed($workspace, $tasks, $comments));

                return $workspace;
            });

            $this->failure = 'investigation_failed';
            $rows = $context->run($workspace->id, fn () => $this->investigate($runs, dirname($output)));
            $this->failure = 'output_failed';

            return $this->report($this->publish($folder, $output, $rows, [
                'stage' => 'investigate',
                'date' => $date,
                'items' => count($this->themes),
                'comments' => count($this->comments),
                'model' => $this->option('model'),
                'limits' => $this->limits(),
                'settings' => Config::getMany(['agent.max_age_seconds', 'agent.poll_seconds', 'agent.continuations', 'agent.retry_seconds']),
                'seconds' => (hrtime(true) - $started) / 1e9,
            ]), self::SUCCESS);
        } catch (Throwable) {
            return $this->report($this->failure, self::FAILURE);
        } finally {
            Config::set($original);
            @unlink($folder.'/rows');
            @unlink($folder.'/record');
            @rmdir($folder);
        }
    }

    /** @return array<string, array<string, mixed>> */
    private function inputRows(string $path): array
    {
        $rows = [];
        foreach (is_file($path) ? file($path) : [] as $line) {
            $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            if (! is_string($row['id'] ?? null) || isset($rows[$row['id']])) {
                throw new RuntimeException;
            }
            $rows[$row['id']] = $row;
        }
        if ($rows === []) {
            throw new RuntimeException;
        }

        return $rows;
    }

    private function seed(Workspace $workspace, string $tasks, string $comments): void
    {
        $items = $this->inputRows($tasks);
        $rows = $this->inputRows($comments);
        $counts = array_count_values(array_column($rows, 'task'));

        $person = User::query()->create(['name' => 'Evaluation', 'email' => 'editor@example.invalid', 'password' => '!']);
        Membership::query()->create(['user_id' => $person->id, 'role' => Role::Editor]);
        $source = Source::query()->create(['name' => 'Evaluation']);
        $analysis = AnalysisRun::query()->create(['kind' => 'themes_group', 'status' => 'succeeded']);
        $model = RegisteredModel::query()->createOrFirst([
            'task' => 'classify', 'name' => 'corpus', 'revision' => 'fixed', 'file_hash' => hash_file('sha256', $comments),
        ]);
        $workspace->sentiment_model_id = $model->id;
        $workspace->saveOrFail();

        foreach ($items as $id => $task) {
            $theme = Theme::query()->create([
                'name' => $task['name'],
                'description' => $task['description'],
                'keywords' => array_map(fn ($term) => ['term' => $term, 'weight' => 1.0], $task['keywords']),
                'status' => Theme::ACTIVE,
                'named_by' => 'person',
                'member_count' => $counts[$id] ?? throw new RuntimeException,
                'analysis_run_id' => $analysis->id,
            ]);
            $this->themes[$theme->id] = $id;
        }

        $themes = array_flip($this->themes);
        foreach ($rows as $id => $row) {
            $comment = Comment::query()->create([
                'source_id' => $source->id,
                'external_id' => $id,
                'dedup_key' => hash('sha256', $id),
                'masked_text' => $row['text'],
                'commented_at' => $row['date'],
                'language' => 'en',
            ]);
            $this->comments[$comment->id] = $id;
            $segment = Segment::query()->create([
                'comment_id' => $comment->id,
                'ordinal' => 0,
                'start_offset' => 0,
                'end_offset' => mb_strlen($row['text'], 'UTF-8'),
                'masked_text' => $row['text'],
            ]);
            ThemeAssignment::query()->create([
                'segment_id' => $segment->id,
                'theme_id' => $themes[$row['task']] ?? throw new RuntimeException,
                'analysis_run_id' => $analysis->id,
            ]);
            Sentiment::query()->create([
                'segment_id' => $segment->id, 'model_id' => $model->id, 'label' => $row['sentiment'], 'score' => 1,
            ]);
        }

        $workspace->refresh();
        foreach ($this->themes as $theme => $id) {
            $week = CarbonImmutable::parse($items[$id]['alert_week'], 'UTC');
            $weekly = WeeklyCounts::read($week->subWeeks(Trend::BASELINE), $week, [$theme]);
            Alert::query()->create([
                'theme_id' => $theme,
                'week_start' => $week->toDateString(),
                'figures' => array_intersect_key($weekly->week($theme, $week), array_flip(['mentions', 'comments', 'share'])) + [
                    'factor' => (float) $workspace->trend_factor,
                    'minimum' => $workspace->trend_minimum,
                ] + Trend::forWeek($weekly, $theme, $week)->figures(),
            ]);
        }
    }

    /** @return array{steps: int, tool_calls: int, tokens: int} */
    private function limits(): array
    {
        return [
            'steps' => Config::integer('agent.steps'),
            'tool_calls' => Config::integer('agent.tool_calls_per_run'),
            'tokens' => Config::integer('agent.tokens'),
        ];
    }

    private function investigate(Investigations $runs, string $folder): string
    {
        $person = User::query()->findOrFail(Membership::query()->sole()->user_id);
        /** @var Worker $worker */
        $worker = app('queue.worker');
        $options = new WorkerOptions(sleep: 1, maxTries: 3);
        $queue = Config::string('queue.connections.database.queue');
        $longest = Config::integer('agent.max_age_seconds') + self::GRACE_SECONDS;
        $rows = '';
        foreach ($this->themes as $theme => $id) {
            $started = hrtime(true);
            $run = $runs->start(Theme::query()->findOrFail($theme), $person, Alert::query()->where('theme_id', $theme)->sole());
            while (in_array($run->status, [Status::Queued, Status::Running], true)) {
                // The job ends an old run itself, so one past the grace has lost its job.
                if ($run->started_at?->copy()->addSeconds($longest)->isPast()) {
                    $this->failure = 'investigation_lost';
                    throw new RuntimeException;
                }
                $worker->runNextJob('database', $queue, $options);
                $run->refresh();
            }
            $seconds = (hrtime(true) - $started) / 1e9;
            $rows .= json_encode(['id' => $id, 'seconds' => $seconds] + $this->result($run, $folder),
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
        }
        if (preg_match(Secret::ANYWHERE, $rows) !== 0) {
            throw new RuntimeException;
        }

        return $rows;
    }

    /** @return array<string, mixed> */
    private function result(AgentRun $run, string $folder): array
    {
        $draft = Draft::query()->where('agent_run_id', $run->id)->first();
        $brief = null;
        if ($draft !== null) {
            $brief = $draft->brief + $draft->only(['type', 'text']);
            foreach ($brief['evidence'] as $index => $entry) {
                $brief['evidence'][$index]['comment_id'] = $this->comments[$entry['comment_id']];
            }
            unset($brief['doubt']);
        }

        $calls = [];
        $path = $folder.'/calls-'.$run->id.'.jsonl';
        foreach (is_file($path) ? file($path) : [] as $line) {
            $call = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            foreach (['theme_id' => $this->themes, 'comment_id' => $this->comments] as $key => $names) {
                if (isset($call['arguments'][$key])) {
                    $call['arguments'][$key] = $names[$call['arguments'][$key]] ?? null;
                }
            }
            $names = in_array($call['name'], ['theme_stats', 'related_themes'], true) ? $this->themes : $this->comments;
            $call['ids'] = array_map(fn ($id) => $names[$id], $call['ids']);
            $calls[] = $call;
        }

        return [
            'run' => $run->id,
            'status' => $run->status->value,
            'reason' => $run->reason,
            'doubt' => $draft?->brief['doubt'] ?? null,
            'draft' => $brief,
            'calls' => $calls,
            'used' => ['tool_calls' => $run->tool_calls],
            'limits' => $this->limits(),
        ];
    }
}
