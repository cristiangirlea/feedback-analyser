<?php

namespace App\Workspaces;

use App\Imports\Uploads;
use App\Jobs\EmbedWorkspaceJob;
use App\Jobs\MaskImportJob;
use App\Jobs\SentimentWorkspaceJob;
use App\Models\ApiToken;
use App\Models\AuditEntry;
use App\Models\Import;
use App\Models\User;
use App\Services\Credentials;
use App\Support\Audit;
use App\Support\WorkspaceLocks;
use Illuminate\Bus\UniqueLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

final readonly class WorkspaceErasure
{
    public function __construct(
        private WorkspaceLocks $locks,
        private ErasureLock $erasure,
        private Credentials $credentials,
        private UniqueLock $unique,
        private Uploads $uploads,
    ) {}

    public function erase(User $user, ApiToken $token, string $name, #[SensitiveParameter] string $password): void
    {
        DB::transaction(function () use ($user, $token, $name, $password): void {
            $workspace = $this->locks->workspace();
            $this->locks->memberships([$user->id]);
            $this->locks->bearer($token);
            Gate::forUser($user)->authorize('erase', $workspace);
            ExportSlot::refuseWhileExporting($workspace->id);

            $errors = [];
            if ($workspace->name !== $name) {
                $errors['name'] = 'Enter the workspace name exactly as shown.';
            }
            if ($this->credentials->verify($user->email, $password)?->id !== $user->id) {
                $errors['password'] = 'The password is wrong.';
            }
            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            $id = $workspace->id;
            $person = $user->id;
            // A removed queue row will never reach the worker that releases its lock.
            $this->unique->release(new EmbedWorkspaceJob($id));
            $this->unique->release(new SentimentWorkspaceJob($id));
            // A source can disappear while a masking job still waits for its import.
            $created = AuditEntry::query()->select('subject_id as id')->where('action', Audit::IMPORT_CREATED)
                ->where('subject_type', Audit::SUBJECT_IMPORT)->whereNotNull('subject_id');
            foreach (Import::query()->select('id')->union($created)->cursor() as $import) {
                $this->unique->release(new MaskImportJob($id, $import->id));
            }
            DB::table('jobs')->whereRaw("payload::jsonb ->> 'workspaceId' = ?", [(string) $id])->delete();
            // Last, so a search waits only for the deletion itself.
            $this->erasure->own($id);
            $workspace->delete();

            DB::afterCommit(function () use ($id, $person): void {
                Log::notice('workspace.erased', ['workspace_id' => $id, 'user_id' => $person]);
                $this->uploads->removeWorkspace($id);
            });
        });
    }
}
