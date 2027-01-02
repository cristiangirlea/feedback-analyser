<?php

use App\Enums\Role;
use App\Models\Membership;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ApiTokens;
use App\Support\WorkspaceContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

require __DIR__.'/../../vendor/autoload.php';
require __DIR__.'/workspaceRows.php';

$_ENV['APP_KEY'] = 'base64:'.base64_encode(random_bytes(32));
$_ENV['APP_ENV'] = 'testing';
$app = require __DIR__.'/../../bootstrap/app.php';
TestCase::readNoSettingsFile($app);
$app->make(Kernel::class)->bootstrap();
TestCase::assertTestDatabase(TestCase::connectedDatabase($app));

DB::beginTransaction();
$user = User::factory()->create(['name' => 'Private Example', 'email' => 'hidden@example.test']);
$workspace = Workspace::factory()->create(['name' => 'Private workspace']);
$id = $workspace->id;
$token = app(WorkspaceContext::class)->run($id, function () use ($id, $user) {
    Membership::query()->create(['user_id' => $user->id, 'role' => Role::Owner]);
    $model = DB::table('models')->insertGetId(['task' => 'classify', 'name' => 'fixture', 'revision' => 'r1', 'file_hash' => str_repeat('c', 64)]);
    plantRows($id, $user->id, $model);
    DB::table('workspaces')->where('id', $id)->update(['sentiment_model_id' => $model]);
    $rows = fn (string $table) => DB::table($table)->where('workspace_id', $id);
    $odd = "=1+2,\"line\"\n+3\r\t@-4 🙂\u{200f}";
    $rows('sources')->update(['name' => $odd]);
    $rows('imports')->update(['stored_name' => str_repeat('d', 40)]);
    $rows('comments')->update([
        'masked_text' => 'Late again, says [PERSON].'.$odd, 'rating' => 3, 'language' => 'en',
        'labels' => json_encode((object) ['0' => $odd]), 'external_id' => 'private-external',
    ]);
    $comment = $rows('comments')->value('id');
    $quote = ['comment_id' => $comment, 'quote' => 'Late again'];
    $rows('questions')->update([
        'masked_question' => $odd, 'filters' => json_encode(['q' => $odd, 'from' => '2026-11-01']), 'answer' => 'It was late.', 'outcome' => 'answered',
        'citations' => json_encode([['claim' => 0] + $quote]), 'feedback' => 'up',
        'check_results' => json_encode(['private' => 'private-metadata']),
    ]);
    $rows('agent_runs')->update(['decision' => 'approved', 'status' => 'approved']);
    $rows('drafts')->update([
        'status' => 'approved', 'reviewer_id' => $user->id, 'reviewed_at' => now(),
        'brief' => json_encode([
            'changed' => 'More delays', 'doubt' => false, 'cause_guess' => 'Shortage',
            'evidence' => [$quote, ['comment_id' => 999999, 'quote' => null]],
            'figures' => ['mentions' => 1, 'private' => 'private-metadata'],
        ]),
    ]);
    DB::table('sentiments')->insert([
        'workspace_id' => $id, 'model_id' => $model, 'comment_id' => $comment,
        'label' => 'negative', 'score' => 0.75, 'derived' => true,
    ]);

    return app(ApiTokens::class)->signIn($user)->plainText;
});

$request = Request::create("/api/v1/workspaces/{$id}/export", 'GET', [], [], [], [
    'HTTP_ACCEPT' => 'application/json',
    'HTTP_AUTHORIZATION' => 'Bearer '.$token,
]);
$response = $app->make(HttpKernel::class)->handle($request);
if ($response->getStatusCode() !== 200) {
    throw new RuntimeException('Export failed.');
}
$response->sendContent();
DB::rollBack();
