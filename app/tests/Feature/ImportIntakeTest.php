<?php

use App\Enums\Role;
use App\Imports\ColumnMapping;
use App\Imports\ImportIntake;
use App\Imports\Preview;
use App\Models\Import;
use App\Models\Membership;
use App\Models\Source;
use App\Support\WorkspaceContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

/*
 * The one path from a file to a started import, shared by the upload endpoint and the demo seed:
 * each caller's locks and its check of who may import run inside the transaction, the check once
 * the source or import is found, and a refusal there keeps nothing.
 */

beforeEach(function () {
    $this->editor = actor(Role::Editor);
    $this->source = sourceIn($this->editor->workspace);
    $this->file = tempnam(sys_get_temp_dir(), 'intake-');
    file_put_contents($this->file, "comment,channel\nLate again,email\n");
    $this->in = fn (Closure $callback): mixed => app(WorkspaceContext::class)->run($this->editor->workspace->id, $callback);
    $this->refusing = function (): void {
        throw new AuthorizationException;
    };
    // The transaction level each caller's step ran at, by its name.
    $this->levels = (object) ['seen' => []];
    $this->noting = fn (string $name): Closure => function () use ($name): void {
        $this->levels->seen[$name] = DB::transactionLevel();
    };
});

afterEach(fn () => @unlink($this->file));

it('runs the locks and the check inside the transaction of a new file, and keeps neither the import nor the file when the check refuses', function () {
    $before = DB::transactionLevel();

    expect(fn () => ($this->in)(fn () => app(ImportIntake::class)->receive($this->source->id, $this->file, true, ($this->noting)('lock'), $this->refusing, $this->editor->user->id)))
        ->toThrow(AuthorizationException::class)
        ->and(everywhere('imports')->count())->toBe(0)
        ->and(Storage::disk('uploads')->allFiles())->toBe([])
        ->and($this->levels->seen['lock'])->toBeGreaterThan($before);

    $this->levels->seen = [];
    [$import, $created] = ($this->in)(fn () => app(ImportIntake::class)->receive($this->source->id, $this->file, true, ($this->noting)('lock'), ($this->noting)('authorize'), $this->editor->user->id));

    expect($created)->toBeTrue()
        ->and(array_keys($this->levels->seen))->toBe(['lock', 'authorize'])
        ->and($this->levels->seen['lock'])->toBeGreaterThan($before)
        ->and($this->levels->seen['authorize'])->toBeGreaterThan($before)
        ->and($import->status->value)->toBe('uploaded')
        ->and(Storage::disk('uploads')->allFiles())->toHaveCount(1);
});

it('runs the locks and the check inside the transaction of a start, and starts nothing when the check refuses', function () {
    [$import] = ($this->in)(fn () => app(ImportIntake::class)->receive($this->source->id, $this->file, true, fn () => null, fn () => null, $this->editor->user->id));
    $start = fn (Closure $lock, Closure $authorize): Import => ($this->in)(fn (): Import => app(ImportIntake::class)->start($import, ColumnMapping::from(['text' => 'comment']), app(Preview::class)->of($import), $lock, $authorize, $this->editor->user->id));
    $before = DB::transactionLevel();

    expect(fn () => $start(($this->noting)('lock'), $this->refusing))->toThrow(AuthorizationException::class)
        ->and(importOf($this->editor, $import->id)->status->value)->toBe('uploaded')
        ->and($this->levels->seen['lock'])->toBeGreaterThan($before);

    $this->levels->seen = [];

    expect($start(($this->noting)('lock'), ($this->noting)('authorize'))->status->value)->toBe('parsed')
        ->and(array_keys($this->levels->seen))->toBe(['lock', 'authorize'])
        ->and($this->levels->seen['lock'])->toBeGreaterThan($before)
        ->and($this->levels->seen['authorize'])->toBeGreaterThan($before);
});

/*
 * Between the first checks of a request and its transaction, an owner removes what it names and
 * makes the caller a viewer. The missing source or import answers first, as it always has.
 */

it('answers an upload with 404, not 403, when its source is deleted and the caller demoted after the first check', function () {
    $window = (object) ['open' => true];
    Gate::after(function () use ($window): void {
        if (! $window->open) {
            return;
        }

        $window->open = false;
        Source::query()->whereKey($this->source->id)->delete();
        Membership::query()->where('user_id', $this->editor->user->id)->update(['role' => Role::Viewer]);
    });

    upload($this->editor, $this->source, "comment\nLate again\n")->assertNotFound();

    expect($window->open)->toBeFalse()
        ->and(everywhere('memberships')->where('user_id', $this->editor->user->id)->value('role'))->toBe(Role::Viewer->value)
        ->and(everywhere('imports')->count())->toBe(0)
        ->and(Storage::disk('uploads')->allFiles())->toBe([]);
});

it('answers a start with 404, not 403, when its import is deleted and the caller demoted after the first check', function () {
    $id = upload($this->editor, $this->source, "comment\nLate again\n")->assertCreated()->json('data.id');
    $window = (object) ['open' => true];
    Gate::after(function () use ($window, $id): void {
        if (! $window->open) {
            return;
        }

        $window->open = false;
        Import::query()->whereKey($id)->delete();
        Membership::query()->where('user_id', $this->editor->user->id)->update(['role' => Role::Viewer]);
    });

    call($this->editor->token, 'POST', "api/v1/workspaces/{$this->editor->workspace->id}/imports/{$id}/start", ['column_mapping' => ['text' => 'comment']])->assertNotFound();

    expect($window->open)->toBeFalse()
        ->and(everywhere('memberships')->where('user_id', $this->editor->user->id)->value('role'))->toBe(Role::Viewer->value)
        ->and(everywhere('imports')->count())->toBe(0);
});
