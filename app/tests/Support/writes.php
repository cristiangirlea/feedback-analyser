<?php

use App\Enums\Role;
use Database\Factories\UserFactory;

require_once __DIR__.'/tools.php';

/**
 * Every protected write of one workspace, by name, for an owner, a member to act on, a token
 * of that member and a pending invitation. The role matrix proves this list has every route.
 *
 * @return array<string, array{string, string, array<string, mixed>}>
 */
function protectedWrites(object $owner, object $target, int $invitationId, string $secretForOwner, int $sourceId, int $importId): array
{
    $base = "api/v1/workspaces/{$owner->workspace->id}";

    return [
        'sign out' => ['POST', 'api/v1/logout', []],
        'create a workspace' => ['POST', 'api/v1/workspaces', ['name' => 'Another One']],
        'accept an invitation' => ['POST', 'api/v1/invitations/accept', ['secret' => $secretForOwner]],
        'erase' => ['DELETE', $base, ['name' => $owner->workspace->name, 'password' => UserFactory::PASSWORD]],
        'rename' => ['PATCH', $base, ['name' => 'Renamed']],
        'invite' => ['POST', "{$base}/members", ['email' => 'someone@example.test', 'role' => 'viewer']],
        'change a role' => ['PATCH', "{$base}/members/{$target->user->id}", ['role' => 'editor']],
        'remove a member' => ['DELETE', "{$base}/members/{$target->user->id}", []],
        'revoke an invitation' => ['DELETE', "{$base}/invitations/{$invitationId}", []],
        'create a token' => ['POST', "{$base}/tokens", ['name' => 'replacement']],
        'revoke a token' => ['DELETE', "{$base}/tokens/{$target->tokenId}", []],
        'create a source' => ['POST', "{$base}/sources", ['name' => 'Survey']],
        'rename a source' => ['PATCH', "{$base}/sources/{$sourceId}", ['name' => 'Renamed source']],
        'delete a source' => ['DELETE', "{$base}/sources/{$sourceId}", []],
        'upload a file' => ['POST', "{$base}/sources/{$sourceId}/imports", ['file' => uploadOf("comment\nA new file\n")]],
        'start an import' => ['POST', "{$base}/imports/{$importId}/start", ['column_mapping' => ['text' => 'comment']]],
        'skip a held row' => ['POST', "{$base}/imports/{$importId}/skip", ['hold' => '00000000-0000-4000-8000-000000000000']],
        'resume a held import' => ['POST', "{$base}/imports/{$importId}/resume", ['hold' => '00000000-0000-4000-8000-000000000000']],
    ];
}

function writeFixture(): array
{
    $owner = actor(userAttributes: ['email' => 'owner@example.test']);
    $target = actor(Role::Viewer, $owner->workspace, ['email' => 'target@example.test']);
    $pending = inviteTo($owner->workspace, 'pending@example.test');
    $elsewhere = actor();
    $forOwner = inviteTo($elsewhere->workspace, 'owner@example.test');

    $source = sourceIn($owner->workspace);
    $import = upload($owner, $source, "comment\nAlready here\n")->assertCreated()->json('data.id');

    stubBridge();

    $themes = themeWriteCases($owner);
    $theme = (int) explode('/', $themes['accept theme'][1])[5];
    $run = reviewFixture($owner, $theme);
    $base = "api/v1/workspaces/{$owner->workspace->id}";
    $question = questionIn($owner->workspace);
    $writes = [
        // Ask needs a committed fixture, so StoredAnswerTest checks its locks after the writer returns.
        'ask' => ['POST', "{$base}/questions", ['question' => 'Why?']],
        'rate question' => ['PUT', "{$base}/questions/{$question}/feedback", ['feedback' => 'up']],
        'start investigation' => ['POST', "{$base}/themes/{$theme}/investigations", []],
        'edit draft' => ['PATCH', "{$base}/investigations/{$run}/draft", ['revision' => 1, 'type' => 'help_article']],
        'approve draft' => ['POST', "{$base}/investigations/{$run}/approve", ['revision' => 1]],
        'reject draft' => ['POST', "{$base}/investigations/{$run}/reject", ['revision' => 1]],
    ];

    return [$owner, $writes + $themes + protectedWrites($owner, $target, $pending['invitation']->id, $forOwner['plainText'], $source->id, $import), $elsewhere];
}

function prepareHeldImport(string $uri): void
{
    // A skip or a resume needs an import that masking holds.
    if (preg_match('#/imports/(\d+)/(skip|resume)$#', $uri, $held) === 1) {
        everywhere('imports')->where('id', (int) $held[1])->update(['status' => 'parsed', 'mask_hold_id' => '00000000-0000-4000-8000-000000000000', 'mask_held_line' => 2, 'mask_held_reason' => 'mask_timed_out', 'mask_held_at' => now()->utc()]);
    }
}
