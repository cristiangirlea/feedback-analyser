<?php

namespace App\Http\Controllers;

use App\Http\Present;
use App\Imports\ColumnMapping;
use App\Imports\SourceDeletion;
use App\Models\Source;
use App\Rules\NoSecret;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class SourceController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('view', $this->currentWorkspace());

        return $this->page($request, Source::query(), 'id', Present::source(...));
    }

    public function show(string $workspace, string $source): JsonResponse
    {
        // The source is looked for first: one of another workspace is missing, whatever the caller's role.
        $found = $this->find($source);
        Gate::authorize('view', $this->currentWorkspace());

        return response()->json(['data' => Present::source($found)]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validateBody($request, [
            'name' => ['required', ...self::nameRules()],
            'column_mapping' => ['sometimes', 'nullable', 'array'],
        ]);
        $mapping = isset($data['column_mapping']) ? ColumnMapping::from($data['column_mapping']) : null;

        $source = DB::transaction(function () use ($request, $data, $mapping): Source {
            $this->lockForWrite($request);
            Gate::authorize('manageSources', $this->currentWorkspace());

            $source = Source::query()->create(['name' => $data['name'], 'column_mapping' => $mapping?->toArray() ?? []]);
            Audit::record(Audit::SOURCE_CREATED, Audit::SUBJECT_SOURCE, $source->id, $this->user($request)->id);

            return $source;
        });

        return response()->json(['data' => Present::source($source)], 201);
    }

    // A new name, a new mapping, or both.
    public function update(Request $request, string $workspace, string $source): JsonResponse
    {
        $this->find($source);

        $data = $this->validateBody($request, [
            'name' => ['required_without:column_mapping', ...self::nameRules()],
            'column_mapping' => ['required_without:name', 'array'],
        ]);
        $changes = isset($data['name']) ? ['name' => $data['name']] : [];

        if (isset($data['column_mapping'])) {
            $changes['column_mapping'] = ColumnMapping::from($data['column_mapping'])->toArray();
        }

        $updated = DB::transaction(function () use ($request, $source, $changes): Source {
            $this->lockForWrite($request);
            $found = $this->find($source, lock: true);
            Gate::authorize('manageSources', $this->currentWorkspace());

            $found->update($changes);
            Audit::record(Audit::SOURCE_UPDATED, Audit::SUBJECT_SOURCE, $found->id, $this->user($request)->id);

            return $found;
        });

        return response()->json(['data' => Present::source($updated)]);
    }

    // For an owner. Removes the source with its imports, their rows and its comments, through the one deletion path.
    public function destroy(Request $request, SourceDeletion $deletion, string $workspace, string $source): Response
    {
        DB::transaction(function () use ($request, $deletion, $source): void {
            $this->lockForWrite($request);
            $found = $this->find($source, lock: true);
            Gate::authorize('deleteSources', $this->currentWorkspace());

            $deletion->delete($found, $this->user($request)->id);
        });

        return response()->noContent();
    }

    /**
     * A name is one line of text; a control character would only reach the database to be refused there, and logged.
     *
     * @return list<mixed>
     */
    private static function nameRules(): array
    {
        return ['string', 'max:120', 'not_regex:/[[:cntrl:]]/', new NoSecret];
    }

    private function find(string $id, bool $lock = false): Source
    {
        $query = Source::query();
        $source = ($lock ? $query->lockForUpdate() : $query)->find((int) $id);

        if ($source === null) {
            throw new NotFoundHttpException;
        }

        return $source;
    }
}
