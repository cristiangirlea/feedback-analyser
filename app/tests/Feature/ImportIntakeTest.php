<?php

use App\Enums\Role;
use App\Imports\ColumnMapping;
use App\Imports\ImportIntake;
use App\Imports\Preview;
use App\Models\Import;
use App\Support\WorkspaceContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Storage;

/*
 * The one path from a file to a started import, shared by the upload endpoint and the demo seed:
 * each caller's guard runs inside the transaction, and a refusal there keeps nothing.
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
});

afterEach(fn () => @unlink($this->file));

it('runs the guard inside the transaction of a new file, and keeps neither the import nor the file when it refuses', function () {
    // An object, so the count reaches through the arrow function below.
    $ran = (object) ['times' => 0];

    expect(fn () => ($this->in)(fn () => app(ImportIntake::class)->receive($this->source->id, $this->file, true, $this->refusing, $this->editor->user->id)))
        ->toThrow(AuthorizationException::class)
        ->and(everywhere('imports')->count())->toBe(0)
        ->and(Storage::disk('uploads')->allFiles())->toBe([]);

    [$import, $created] = ($this->in)(fn () => app(ImportIntake::class)->receive($this->source->id, $this->file, true, function () use ($ran): void {
        $ran->times++;
    }, $this->editor->user->id));

    expect($created)->toBeTrue()
        ->and($ran->times)->toBe(1)
        ->and($import->status->value)->toBe('uploaded')
        ->and(Storage::disk('uploads')->allFiles())->toHaveCount(1);
});

it('runs the guard inside the transaction of a start, and starts nothing when it refuses', function () {
    [$import] = ($this->in)(fn () => app(ImportIntake::class)->receive($this->source->id, $this->file, true, fn () => null, $this->editor->user->id));
    $start = fn (Closure $guard): Import => ($this->in)(fn (): Import => app(ImportIntake::class)->start($import, ColumnMapping::from(['text' => 'comment']), app(Preview::class)->of($import), $guard, $this->editor->user->id));

    expect(fn () => $start($this->refusing))->toThrow(AuthorizationException::class)
        ->and(importOf($this->editor, $import->id)->status->value)->toBe('uploaded')
        ->and($start(fn () => null)->status->value)->toBe('parsed');
});
