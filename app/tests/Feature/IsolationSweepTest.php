<?php

use App\Enums\Role;
use App\Models\Alert;
use App\Models\AnalysisRun;
use App\Models\Comment;
use App\Models\Question;
use App\Models\Segment;
use App\Models\Theme;
use App\Models\ThemeAssignment;
use App\Models\ThemeExemplar;
use App\Models\ThemeSuggestion;

require_once __DIR__.'/../Support/export.php';
require_once __DIR__.'/../Support/writes.php';
use Database\Factories\UserFactory;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;

/**
 * Two workspaces, each with one planted, recognisable value per field a response could carry.
 *
 * @return object{owner: object, member: object, invitation: array, values: list<string>, ids: array<string, int>}
 */
function plantWorkspace(string $tag): object
{
    $owner = actor(Role::Owner, null, ['name' => "Owner Of {$tag}", 'email' => "owner.{$tag}@example.test"], "owner-token-{$tag}");
    renameWorkspace($owner->workspace, "Workspace {$tag} Holdings");
    $member = actor(Role::Editor, $owner->workspace, ['name' => "Member Of {$tag}", 'email' => "member.{$tag}@example.test"], "member-token-{$tag}");
    $invitation = inviteTo($owner->workspace, "invited.{$tag}@example.test");
    // A source with one import that has a good row and a bad one, so every import route has something to show.
    $source = sourceIn($owner->workspace, "Source Of {$tag}");
    $import = importFile($owner, $source, "comment_{$tag}\nfine\n\"\"\n", ['text' => "comment_{$tag}"]);
    // A stored comment with one masked part, so the comment routes have something to show.
    $masked = "Masked words of {$tag} for [PERSON]";
    $comment = commentIn($owner->workspace, $source, $masked, [[strlen($masked) - 8, strlen($masked), 'PERSON']], ['labels' => ['channel' => "channel_{$tag}"]]);

    $question = inWorkspace($owner->workspace, fn () => Question::query()->create([
        'masked_question' => "Question of {$tag}", 'retrieval_mode' => 'fused', 'outcome' => 'answered',
        'answer' => "Answer for {$tag}", 'citations' => [['claim' => 0, 'comment_id' => $comment->id, 'quote' => $masked]],
        'writer' => 'fixture', 'retrieved_ids' => [$comment->id],
    ]));
    $segment = segmentIn($owner->workspace, $masked, axis(0));
    $theme = themeIn($owner->workspace, axis(0));
    $other = themeIn($owner->workspace, axis(1));
    $second = segmentIn($owner->workspace, "Second {$tag}", axis(1));
    $suggestion = inWorkspace($owner->workspace, function () use ($tag, $theme, $segment, $other, $second, $comment) {
        Segment::query()->whereKey($segment)->update(['comment_id' => $comment->id]);
        Theme::query()->whereKey($other)->update(['name' => "Other Theme {$tag}"]);
        Theme::query()->whereKey($theme)->update(['name' => "Theme Of {$tag}"]);
        $run = AnalysisRun::query()->create(['kind' => 'themes_group', 'status' => 'succeeded']);
        ThemeAssignment::query()->create(['theme_id' => $theme, 'segment_id' => $segment, 'analysis_run_id' => $run->id]);
        Comment::query()->update(['commented_at' => '2026-01-05']);
        Alert::query()->create(['theme_id' => $theme, 'week_start' => '2026-01-05', 'figures' => ['mentions' => 1]]);
        ThemeExemplar::query()->create(['theme_id' => $theme, 'segment_id' => $segment]);

        ThemeAssignment::query()->create(['theme_id' => $theme, 'segment_id' => $second, 'analysis_run_id' => $run->id]);
        ThemeSuggestion::query()->create(['theme_id' => $theme, 'other_theme_id' => $other, 'kind' => 'merge', 'distance' => 0.1, 'analysis_run_id' => $run->id]);

        return ThemeSuggestion::query()->create(['theme_id' => $theme, 'kind' => 'split', 'parts' => [[$segment]], 'analysis_run_id' => $run->id])->id;
    });

    return (object) [
        'owner' => $owner,
        'member' => $member,
        'invitation' => $invitation,
        'values' => [
            "Theme Of {$tag}", "Other Theme {$tag}", "Second {$tag}", "Workspace {$tag} Holdings", "Owner Of {$tag}", "owner.{$tag}@example.test", "Member Of {$tag}", "member.{$tag}@example.test",
            "owner-token-{$tag}", "member-token-{$tag}", $owner->prefix, $member->prefix,
            "invited.{$tag}@example.test", $invitation['invitation']->prefix,
            "Question of {$tag}", "Answer for {$tag}", "Source Of {$tag}", "comment_{$tag}", "Masked words of {$tag}", "channel_{$tag}",
        ],
        'ids' => [
            '{workspace}' => $owner->workspace->id,
            '{user}' => $member->user->id,
            '{token}' => $member->tokenId,
            '{invitation}' => $invitation['invitation']->id,
            '{source}' => $source->id,
            '{import}' => $import,
            '{question}' => $question->id,
            '{comment}' => $comment->id,
            '{theme}' => $theme,
            '{investigation}' => reviewFixture($owner, $theme, 'approved'),
            '{segment}' => $segment,
            '{suggestion}' => $suggestion,
        ],
    ];
}

/**
 * Everything of a workspace that the sweep must leave untouched.
 *
 * @return array<string, mixed>
 */
function sweepSnapshot(int $workspaceId): array
{
    $rows = fn (string $table, array $columns) => everywhere($table)->where('workspace_id', $workspaceId)->orderBy('id')->get($columns)->map(fn ($row) => (array) $row)->all();

    return [
        'name' => everywhere('workspaces')->where('id', $workspaceId)->value('name'),
        'members' => $rows('memberships', ['user_id', 'role']),
        'tokens' => $rows('api_tokens', ['id', 'name', 'can_write', 'revoked_at']),
        'invitations' => $rows('invitations', ['id', 'email', 'accepted_at', 'revoked_at']),
        'sources' => $rows('sources', ['id', 'name', 'column_mapping']),
        'imports' => $rows('imports', ['id', 'source_id', 'status', 'rows_read', 'stored_name', 'mask_hold_id']),
        'import rows' => $rows('import_rows', ['id', 'import_id', 'line_number', 'status']),
        'questions' => $rows('questions', ['id', 'masked_question', 'answer', 'feedback']),
        'themes' => $rows('themes', ['id', 'name', 'status', 'version']),
        'investigations' => $rows('agent_runs', ['id', 'status', 'decision']),
        'drafts' => $rows('drafts', ['id', 'text', 'status', 'revision', 'brief']),
        'alerts' => $rows('alerts', ['id', 'theme_id', 'week_start', 'figures']),
        'assignments' => $rows('theme_assignments', ['theme_id', 'segment_id']),
        'suggestions' => $rows('theme_suggestions', ['id', 'theme_id']),
        'audit entries' => $rows('audit_log', ['id', 'action', 'subject_id']),
    ];
}

/**
 * The sweep over every registered route. The list comes from the router, so a new route with
 * no entry below fails the test. Each protected route is called without a token, and by an
 * owner of another workspace with the first workspace's ids; nothing of the first may come back.
 */
it('refuses every route to a request without a token and to another workspace', function () {
    config(['limits.api.failed_auth_per_address' => 200]);
    $victim = plantWorkspace('Zeta');
    // An owner elsewhere, so a refusal is never explained by a low role.
    $intruder = actor(Role::Owner, null, ['name' => 'Ingrid Intruder', 'email' => 'ingrid@example.test']);

    $theirs = $victim->ids;
    $mixed = ['{workspace}' => $intruder->workspace->id] + $theirs;
    $theirSecret = $victim->invitation['plainText'];

    $file = fn () => uploadOf("comment\nsmuggled\n");
    $mapping = ['column_mapping' => ['text' => 'comment_Zeta']];

    // Per route: attempts as [ids for the address, body, statuses allowed].
    // A route with no id acts in the caller's own workspace, so it succeeds; the data check still applies.
    $attempts = [
        // MCP has no workspace id in its address. The bearer token alone chooses it.
        'POST api/v1/mcp' => [[[], ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], [200]]],
        'POST api/v1/logout' => [[[], [], [204]]],
        'GET api/v1/me' => [[[], [], [200]]],
        'GET api/v1/workspaces' => [[[], [], [200]]],
        'POST api/v1/workspaces' => [[[], ['name' => 'Fresh Start'], [201]]],
        // A real secret of the other workspace, held by someone it was not addressed to.
        'POST api/v1/invitations/accept' => [[[], ['secret' => $theirSecret], [422], 422]],
        'GET api/v1/workspaces/{workspace}' => [[$theirs, [], [404]]],
        'GET api/v1/workspaces/{workspace}/export' => [[$theirs, [], [404]]],
        'DELETE api/v1/workspaces/{workspace}' => [[$theirs, [], [404]]],
        'GET api/v1/workspaces/{workspace}/retention/preview' => [[$theirs, [], [404]]],
        'PATCH api/v1/workspaces/{workspace}' => [[$theirs, ['name' => 'Taken Over', 'retention_months' => 1], [404]]],
        'GET api/v1/workspaces/{workspace}/members' => [[$theirs, [], [404]]],
        'POST api/v1/workspaces/{workspace}/members' => [[$theirs, ['email' => 'ingrid@example.test', 'role' => 'owner'], [404]]],
        'PATCH api/v1/workspaces/{workspace}/members/{user}' => [[$theirs, ['role' => 'viewer'], [404]], [$mixed, ['role' => 'viewer'], [404]]],
        'DELETE api/v1/workspaces/{workspace}/members/{user}' => [[$theirs, [], [404]], [$mixed, [], [404]]],
        'GET api/v1/workspaces/{workspace}/invitations' => [[$theirs, [], [404]]],
        'DELETE api/v1/workspaces/{workspace}/invitations/{invitation}' => [[$theirs, [], [404]], [$mixed, [], [404]]],
        'GET api/v1/workspaces/{workspace}/tokens' => [[$theirs, [], [404]]],
        'POST api/v1/workspaces/{workspace}/tokens' => [[$theirs, ['name' => 'planted'], [404]]],
        'DELETE api/v1/workspaces/{workspace}/tokens/{token}' => [[$theirs, [], [404]], [$mixed, [], [404]]],
        'GET api/v1/workspaces/{workspace}/sources' => [[$theirs, [], [404]]],
        'POST api/v1/workspaces/{workspace}/sources' => [[$theirs, ['name' => 'Planted'], [404]]],
        'GET api/v1/workspaces/{workspace}/sources/{source}' => [[$theirs, [], [404]], [$mixed, [], [404]]],
        'PATCH api/v1/workspaces/{workspace}/sources/{source}' => [[$theirs, ['name' => 'Taken Over'], [404]], [$mixed, ['name' => 'Taken Over'], [404]]],
        'DELETE api/v1/workspaces/{workspace}/sources/{source}' => [[$theirs, [], [404]], [$mixed, [], [404]]],
        'GET api/v1/workspaces/{workspace}/sources/{source}/imports' => [[$theirs, [], [404]], [$mixed, [], [404]]],
        'POST api/v1/workspaces/{workspace}/sources/{source}/imports' => [[$theirs, ['file' => $file()], [404]], [$mixed, ['file' => $file()], [404]]],
        'GET api/v1/workspaces/{workspace}/imports/{import}' => [[$theirs, [], [404]], [$mixed, [], [404]]],
        'GET api/v1/workspaces/{workspace}/imports/{import}/preview' => [[$theirs, [], [404]], [$mixed, [], [404]]],
        'POST api/v1/workspaces/{workspace}/imports/{import}/start' => [[$theirs, $mapping, [404]], [$mixed, $mapping, [404]]],
        'POST api/v1/workspaces/{workspace}/imports/{import}/skip' => [[$theirs, ['hold' => '00000000-0000-4000-8000-000000000000'], [404]], [$mixed, ['hold' => '00000000-0000-4000-8000-000000000000'], [404]]],
        'POST api/v1/workspaces/{workspace}/imports/{import}/resume' => [[$theirs, ['hold' => '00000000-0000-4000-8000-000000000000'], [404]], [$mixed, ['hold' => '00000000-0000-4000-8000-000000000000'], [404]]],
        'GET api/v1/workspaces/{workspace}/imports/{import}/rows' => [[$theirs, [], [404]], [$mixed, [], [404]]],
        'POST api/v1/workspaces/{workspace}/themes/{theme}/investigations' => [[$theirs, [], [404]], [$mixed, [], [404]]],
        'GET api/v1/workspaces/{workspace}/investigations' => [[$theirs, [], [404]]],
        'GET api/v1/workspaces/{workspace}/investigations/{investigation}' => [[$theirs, [], [404]], [$mixed, [], [404]]],
        'PATCH api/v1/workspaces/{workspace}/investigations/{investigation}/draft' => [[$theirs, [], [404]], [$mixed, [], [404]]],
        'POST api/v1/workspaces/{workspace}/investigations/{investigation}/approve' => [[$theirs, [], [404]], [$mixed, [], [404]]],
        'POST api/v1/workspaces/{workspace}/investigations/{investigation}/reject' => [[$theirs, [], [404]], [$mixed, [], [404]]],
        'GET api/v1/workspaces/{workspace}/investigations/{investigation}/export' => [[$theirs, [], [404]], [$mixed, [], [404]]],
        'GET api/v1/workspaces/{workspace}/alerts' => [[$theirs, [], [404]]],
        'GET api/v1/workspaces/{workspace}/themes/{theme}/trend' => [[$theirs, [], [404]], [$mixed, [], [404]]],
        'GET api/v1/workspaces/{workspace}/themes/board' => [[$theirs, [], [404]]],
        'GET api/v1/workspaces/{workspace}/themes' => [[$theirs, [], [404]]],
        'GET api/v1/workspaces/{workspace}/themes/{theme}' => [[$theirs, [], [404]], [$mixed, [], [404]]],
        'GET api/v1/workspaces/{workspace}/themes/{theme}/segments' => [[$theirs, [], [404]], [$mixed, [], [404]]],
        'GET api/v1/workspaces/{workspace}/themes/{theme}/split' => [[$theirs, [], [404]], [$mixed, [], [404]]],
        'POST api/v1/workspaces/{workspace}/themes/{theme}/accept' => [[$theirs, [], [404]], [$mixed, [], [404]]],
        'POST api/v1/workspaces/{workspace}/themes/{theme}/rename' => [[$theirs, [], [404]], [$mixed, [], [404]]],
        'POST api/v1/workspaces/{workspace}/themes/{theme}/archive' => [[$theirs, [], [404]], [$mixed, [], [404]]],
        'POST api/v1/workspaces/{workspace}/themes/{theme}/split' => [[$theirs, [], [404]], [$mixed, [], [404]]],
        'POST api/v1/workspaces/{workspace}/themes/{theme}/merge' => [[$theirs, [], [404]], [$mixed, [], [404]]],
        'POST api/v1/workspaces/{workspace}/themes/{theme}/move' => [[$theirs, [], [404]], [$mixed, [], [404]]],
        'POST api/v1/workspaces/{workspace}/questions' => [[$theirs, ['question' => 'Why?'], [404]]],
        'GET api/v1/workspaces/{workspace}/questions' => [[$theirs, [], [404]]],
        'GET api/v1/workspaces/{workspace}/questions/{question}' => [[$theirs, [], [404]], [$mixed, [], [404]]],
        'PUT api/v1/workspaces/{workspace}/questions/{question}/feedback' => [[$theirs, ['feedback' => 'up'], [404]], [$mixed, ['feedback' => 'up'], [404]]],
        'GET api/v1/workspaces/{workspace}/comments' => [[$theirs, [], [404]]],
        'GET api/v1/workspaces/{workspace}/comments/{comment}' => [[$theirs, [], [404]], [$mixed, [], [404]]],
    ];

    // The public routes are swept too: reachable without a token, and still showing nothing.
    $public = [
        'GET healthz' => [[], [200]],
        'GET readyz' => [[], [200]],
        'POST api/v1/register' => [['name' => 'N', 'email' => 'owner.Zeta@example.test', 'password' => 'a-long-enough-password', 'workspace_name' => 'W'], [403]],
        'POST api/v1/login' => [['email' => 'owner.Zeta@example.test', 'password' => 'not-the-password'], [401]],
    ];

    $routes = registeredRoutes();
    $known = array_merge(array_keys($public), array_keys($attempts), TOOL_ROUTES);
    sort($known);

    expect([...array_keys($public), 'POST api/v1/invitations/accept'])->toBe(PUBLIC_ROUTES)
        ->and($routes)->not->toBeEmpty()
        ->and(array_values(array_diff($routes, $known)))->toBe([], 'a registered route has no entry in the sweep')
        ->and(array_values(array_diff($known, $routes)))->toBe([], 'the sweep names a route that is not registered');

    // The address an attempt was sent with is not a leak when it comes back.
    $secrets = array_values(array_diff($victim->values, ['owner.Zeta@example.test']));
    $before = sweepSnapshot($victim->owner->workspace->id);
    $calls = 0;

    foreach ($public as $route => [$body, $allowed]) {
        [$method, $uri] = explode(' ', $route);
        $response = call(null, $method, $uri, $body);
        expect(in_array($response->status(), $allowed, true))->toBeTrue("{$route} answered {$response->status()}");
        expect($response->getContent())->not->toContain(...$secrets);
        $calls++;
    }

    foreach ($attempts as $route => $list) {
        [$method, $template] = explode(' ', $route);

        foreach ($list as $attempt) {
            [$ids, $body, $allowed] = $attempt;
            // 401 everywhere, except the one route that then asks for a password instead.
            $withoutToken = $attempt[3] ?? 401;
            $response = call(null, $method, strtr($template, array_map(strval(...), $theirs)), $body);
            expect($response->status())->toBe($withoutToken, "{$route} without a token");
            expect($response->getContent())->not->toContain(...$victim->values);

            // A fresh token each time, since one attempt signs the intruder out.
            $token = tokenFor($intruder->workspace, $intruder->user, canWrite: $method !== 'GET' && $route !== 'POST api/v1/mcp')->plainText;
            $response = call($token, $method, strtr($template, array_map(strval(...), $ids)), $body);
            expect(in_array($response->status(), $allowed, true))->toBeTrue("{$route} as another workspace answered {$response->status()}");
            expect($response->getContent())->not->toContain(...$victim->values);
            $calls += 2;
        }
    }

    expect($calls)->toBeGreaterThanOrEqual(2 * count($attempts) + count($public))
        ->and(sweepSnapshot($victim->owner->workspace->id))->toBe($before)
        // Nothing the intruder sent was kept on the disk either: the victim's one upload is all there is.
        ->and(Storage::disk('uploads')->allFiles())->toHaveCount(1);
});

it('refuses every registered API write with a read-only owner token before changing anything', function () {
    config(['accounts.registration_open' => true]);
    [$owner, $writes, $elsewhere] = writeFixture();
    $reader = tokenFor($owner->workspace, $owner->user);
    $writes['register'] = ['POST', 'api/v1/register', [
        'name' => 'New Member', 'workspace_name' => 'New Workspace',
        'email' => 'new@example.test', 'password' => UserFactory::PASSWORD,
    ]];
    $writes['login'] = ['POST', 'api/v1/login', ['email' => $owner->user->email, 'password' => UserFactory::PASSWORD]];
    $writes['create a token'][2]['abilities'] = ['read', 'write'];

    $registered = collect(registeredRoutes())->filter(fn ($route) => str_contains($route, ' api/v1/')
        && ! str_starts_with($route, 'GET ') && $route !== 'POST api/v1/mcp');
    $covered = collect($writes)->map(fn ($write) => $write[0].' '.preg_replace('#(?<=/)\d+(?=/|$)#', '*', $write[1]));
    expect($covered->values()->all())->toEqualCanonicalizing($registered->values()->map(fn ($route) => preg_replace('/\{[a-z]+\}/', '*', $route))->all());

    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
        $logged[] = [$event->message, $event->context];
    });
    $snapshot = fn () => [
        sweepSnapshot($owner->workspace->id), sweepSnapshot($elsewhere->workspace->id),
        everywhere('workspaces')->count(), DB::table('users')->count(), Storage::disk('uploads')->allFiles(),
    ];
    foreach ($writes as $label => [$method, $uri, $body]) {
        prepareHeldImport($uri);
        $before = $snapshot();
        call($reader->plainText, $method, $uri, $body)->assertForbidden()
            ->assertExactJson(['message' => 'This token can only read.']);
        expect($snapshot())->toBe($before, $label);
    }

    $records = json_encode([$logged, everywhere('audit_log')->get()]);
    foreach ([$reader->plainText, $writes['accept an invitation'][2]['secret']] as $secret) {
        expect(str_contains($records, substr($secret, 17)))->toBeFalse();
    }

    $list = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'];
    $full = call($owner->token, 'POST', 'api/v1/mcp', $list)->assertOk();
    expect(call($reader->plainText, 'POST', 'api/v1/mcp', $list)->assertOk()->json())->toBe($full->json());
});

/**
 * The successful paths: a refusal proves little if the list that does answer is not filtered.
 * With rows in two workspaces, every list and show route answers a valid token of one with
 * its own rows and nothing of the other's.
 */
it('returns only the caller\'s workspace from every list and show route', function () {
    // Make the first source and the second workspace share a number, whichever test ran before this one.
    $ahead = DB::scalar("select nextval('sources_id_seq') - nextval('workspaces_id_seq') - 1");
    $sequence = $ahead > 0 ? 'workspaces_id_seq' : 'sources_id_seq';
    DB::select('select nextval(?::regclass) from generate_series(1, ?)', [$sequence, abs($ahead)]);
    $this->freezeTime();
    $a = plantWorkspace('Alpha');
    $b = plantWorkspace('Beta');
    $reader = tokenFor($a->owner->workspace, $a->owner->user);
    expect($a->ids['{source}'])->toBe($b->owner->workspace->id);

    $reads = collect(registeredRoutes())->filter(fn (string $route): bool => str_starts_with($route, 'GET api/'))->values()->all();

    // Per read route: the planted values of the caller's own workspace it must show (proof the query ran).
    $shows = [
        'GET api/v1/me' => ['Owner Of Alpha', 'Workspace Alpha Holdings'],
        'GET api/v1/workspaces' => ['Workspace Alpha Holdings'],
        'GET api/v1/workspaces/{workspace}' => ['Workspace Alpha Holdings'],
        'GET api/v1/workspaces/{workspace}/retention/preview' => ['"months":1', '"count":'],
        'GET api/v1/workspaces/{workspace}/members' => ['Owner Of Alpha', 'owner.Alpha@example.test', 'Member Of Alpha', 'member.Alpha@example.test'],
        'GET api/v1/workspaces/{workspace}/invitations' => ['invited.Alpha@example.test'],
        'GET api/v1/workspaces/{workspace}/tokens' => ['owner-token-Alpha', 'member-token-Alpha', $a->owner->prefix, $a->member->prefix],
        'GET api/v1/workspaces/{workspace}/sources' => ['Source Of Alpha'],
        'GET api/v1/workspaces/{workspace}/sources/{source}' => ['Source Of Alpha', 'comment_Alpha'],
        // An import carries no name of its own; its figures show that the list was read.
        'GET api/v1/workspaces/{workspace}/sources/{source}/imports' => ['"rows":{"read":2,"new":1,"duplicate":0,"rejected":1}'],
        'GET api/v1/workspaces/{workspace}/imports/{import}' => ['"rows":{"read":2,"new":1,"duplicate":0,"rejected":1}'],
        'GET api/v1/workspaces/{workspace}/imports/{import}/preview' => ['comment_Alpha'],
        'GET api/v1/workspaces/{workspace}/imports/{import}/rows' => ['missing_text'],
        'GET api/v1/workspaces/{workspace}/investigations' => ['Theme Of Alpha'],
        'GET api/v1/workspaces/{workspace}/investigations/{investigation}' => ['Theme Of Alpha', 'Masked words of Alpha'],
        'GET api/v1/workspaces/{workspace}/investigations/{investigation}/export' => ['Theme Of Alpha', 'Masked words of Alpha'],
        'GET api/v1/workspaces/{workspace}/alerts' => ['Theme Of Alpha'],
        'GET api/v1/workspaces/{workspace}/themes/{theme}/trend' => ['Theme Of Alpha', '"mentions":1'],
        'GET api/v1/workspaces/{workspace}/themes/board' => ['Theme Of Alpha'],
        'GET api/v1/workspaces/{workspace}/themes' => ['Theme Of Alpha'],
        'GET api/v1/workspaces/{workspace}/themes/{theme}' => ['Theme Of Alpha', 'Masked words of Alpha', '"suggestions"', 'Other Theme Alpha', '"label":"PERSON"'],
        'GET api/v1/workspaces/{workspace}/themes/{theme}/segments' => ['Masked words of Alpha', '"label":"PERSON"'],
        'GET api/v1/workspaces/{workspace}/themes/{theme}/split' => ['"part_count":2', '"groups"', '"label":"PERSON"', 'Second Alpha'],
        'GET api/v1/workspaces/{workspace}/questions' => ['Question of Alpha'],
        'GET api/v1/workspaces/{workspace}/questions/{question}' => ['Question of Alpha', 'Answer for Alpha', 'Masked words of Alpha'],
        'GET api/v1/workspaces/{workspace}/comments' => ['Masked words of Alpha', 'channel_Alpha', '"label":"PERSON"'],
        'GET api/v1/workspaces/{workspace}/comments/{comment}' => ['Masked words of Alpha', 'channel_Alpha', '"label":"PERSON"'],
    ];

    $archive = 'GET api/v1/workspaces/{workspace}/export';
    expect([...array_keys($shows), $archive])->toEqualCanonicalizing($reads);
    $uri = strtr(substr($archive, 4), array_map(strval(...), $a->ids));
    call($reader->plainText, 'GET', $uri)->assertForbidden();
    call($reader->plainText, 'HEAD', $uri)->assertForbidden();
    $files = exportFiles(call($a->owner->token, 'GET', $uri)->assertOk()->streamedContent());
    $unpacked = implode('', $files);
    expect($unpacked)->toContain('Source Of Alpha', 'Answer for Alpha', 'Masked words of Alpha', 'Theme Of Alpha');
    foreach ($b->values as $foreign) {
        expect(str_contains($unpacked, $foreign))->toBeFalse();
    }

    $foreignIds = fn (array $json, object $other): array => array_values(array_intersect(
        collect($json)->dot()->filter(fn ($value, $key) => preg_match('/(^|\.)user_id$|^data\.user\.id$/', (string) $key) === 1)->values()->all(),
        [$other->owner->user->id, $other->member->user->id],
    ));

    $before = sweepSnapshot($a->owner->workspace->id);
    foreach ($shows as $route => $own) {
        $uri = strtr(substr($route, 4).(str_ends_with($route, '/retention/preview') ? '?months=1' : ''), array_map(strval(...), $a->ids));
        $response = call($a->owner->token, 'GET', $uri)->assertOk();
        expect(call($reader->plainText, 'GET', $uri)->assertOk()->getContent())->toBe($response->getContent(), $route);
        call($reader->plainText, 'HEAD', $uri)->assertOk()->assertContent('');

        expect($response->getContent())->toContain(...$own)->not->toContain(...$b->values);
        // Different tables can assign the same number, so check each resource against its own id.
        expect(collect($response->json())->dot()->filter(fn ($value, $key) => str_ends_with((string) $key, 'workspace_id'))->contains($b->owner->workspace->id))->toBeFalse();
        $resource = basename($route);
        if (isset($a->ids[$resource])) {
            $response->assertJsonPath('data.id', $a->ids[$resource]);
        }
        expect($foreignIds($response->json(), $b))->toBe([], "{$route} carries a person of the other workspace");
    }

    $base = 'api/v1/workspaces/'.$a->owner->workspace->id;
    $export = $base.'/investigations/'.$a->ids['{investigation}'].'/export?format=markdown';
    expect(call($reader->plainText, 'GET', $export)->assertOk()->getContent())
        ->toBe(call($a->owner->token, 'GET', $export)->assertOk()->getContent());
    call($reader->plainText, 'GET', $base.'/comments?q=masked')->assertOk()->assertJsonPath('data.0.id', $a->ids['{comment}']);
    expect(sweepSnapshot($a->owner->workspace->id))->toBe($before);

    // The same holds the other way round, so neither workspace is special.
    foreach (array_keys($shows) as $route) {
        $uri = strtr(substr($route, 4).(str_ends_with($route, '/retention/preview') ? '?months=1' : ''), array_map(strval(...), $b->ids));
        expect(call($b->owner->token, 'GET', $uri)->assertOk()->getContent())->not->toContain(...$a->values);
    }
});

/**
 * Kept by design: two routes list the signed-in person's own memberships across workspaces,
 * because switching workspace needs them. This is the whole allow list, and what it allows.
 */
it('shows a person of two workspaces their own memberships on two routes only, as id, name and role', function () {
    $ownMembershipRoutes = [
        'GET api/v1/me' => 'data.workspaces',
        'GET api/v1/workspaces' => 'data',
    ];

    $a = plantWorkspace('Alpha');
    $b = plantWorkspace('Beta');
    joinWorkspace($b->owner->workspace, $a->owner->user, Role::Viewer);

    $allowed = ['id' => $b->owner->workspace->id, 'name' => 'Workspace Beta Holdings', 'role' => 'viewer'];
    $otherValuesOfB = array_values(array_diff($b->values, ['Workspace Beta Holdings']));
    $reads = collect(registeredRoutes())->filter(fn (string $route): bool => str_starts_with($route, 'GET api/'));

    foreach ($reads as $route) {
        $uri = strtr(substr($route, 4).(str_ends_with($route, '/retention/preview') ? '?months=1' : ''), array_map(strval(...), $a->ids));
        $response = call($a->owner->token, 'GET', $uri)->assertOk();

        if ($route === 'GET api/v1/workspaces/{workspace}/export') {
            $unpacked = implode('', exportFiles($response->streamedContent()));
            foreach ($b->values as $foreign) {
                expect(str_contains($unpacked, $foreign))->toBeFalse();
            }

            continue;
        }

        // Nothing else of the second workspace appears anywhere: no member, token or invitation.
        expect($response->getContent())->not->toContain(...$otherValuesOfB);

        if (! array_key_exists($route, $ownMembershipRoutes)) {
            expect($response->getContent())->not->toContain('Workspace Beta Holdings');

            continue;
        }

        $listed = collect($response->json($ownMembershipRoutes[$route]));
        expect($listed->firstWhere('id', $b->owner->workspace->id))->toBe($allowed);
        $listed->each(fn (array $workspace) => expect(array_keys($workspace))->toBe(['id', 'name', 'role']));
    }

    // A token of the first workspace still cannot act in the second, member of both or not.
    call($a->owner->token, 'GET', "api/v1/workspaces/{$b->owner->workspace->id}/members")->assertNotFound();
});

it('keeps the allow list of public routes short and exact', function () {
    expect(PUBLIC_ROUTES)->toBe(['GET healthz', 'GET readyz', 'POST api/v1/register', 'POST api/v1/login', 'POST api/v1/invitations/accept']);

    // Without a token the accept route wants a password, and says nothing until it has a right one.
    call(null, 'POST', 'api/v1/invitations/accept', [])->assertUnprocessable()->assertJsonValidationErrors(['secret', 'email', 'password']);

    // Public means reachable without a token, not that it shows anything.
    call(null, 'POST', 'api/v1/login', [])->assertUnprocessable();
});

it('counts a route that answers HEAD alone, and a second method of one route', function () {
    Route::match(['HEAD'], 'api/v1/probe-head', fn () => response()->noContent());
    Route::match(['GET', 'DELETE'], 'api/v1/probe-two', fn () => response()->noContent());

    expect(registeredRoutes())->toContain('HEAD api/v1/probe-head', 'GET api/v1/probe-two', 'DELETE api/v1/probe-two')
        ->and(registeredRoutes())->not->toContain('HEAD api/v1/probe-two', 'HEAD api/v1/me');
});
