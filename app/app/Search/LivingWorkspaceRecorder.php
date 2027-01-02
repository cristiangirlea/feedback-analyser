<?php

namespace App\Search;

use App\Models\Workspace;
use App\Workspaces\ErasureLock;
use Citable\Retrieval\Record\SearchRecord;
use Citable\Retrieval\Record\SearchRecorder;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/** A search record has no foreign key to its workspace, so it is written only while the workspace is there. */
final readonly class LivingWorkspaceRecorder implements SearchRecorder
{
    public function __construct(private SearchRecorder $records, private ErasureLock $lock) {}

    public function record(SearchRecord $record): void
    {
        if (! $this->lock->share((int) $record->scopeValue)) {
            throw (new ModelNotFoundException)->setModel(Workspace::class);
        }

        $this->records->record($record);
    }
}
