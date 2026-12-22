<?php

use Illuminate\Database\QueryException;
use Tests\AcrossWorkspaces;

/*
 * withoutDatabasePolicies() itself. Nothing here touches a table first, since a policy cannot
 * change under the test's open transaction once it has.
 */

it('restores the policies it made when making one of them fails part way', function () {
    $registered = count($this->beforeApplicationDestroyedCallbacks);

    // The first policy is made, the second cannot be.
    expect(fn () => withoutDatabasePolicies(['workspaces', 'no_such_table']))->toThrow(QueryException::class);

    $made = asOwner()->scalar("select count(*) from pg_policies where policyname = 'test_scope_only' and tablename = 'workspaces'");
    $restores = array_slice($this->beforeApplicationDestroyedCallbacks, $registered);

    // As the end of the test would run them; running them again then changes nothing.
    foreach ($restores as $restore) {
        $restore();
    }

    expect($made)->toBe(1)
        ->and($restores)->toHaveCount(1)
        ->and(asOwner()->scalar("select count(*) from pg_policies where policyname = 'test_scope_only'"))->toBe(0)
        ->and(AcrossWorkspaces::$everyRowIsVisible)->toBeFalse();
});
