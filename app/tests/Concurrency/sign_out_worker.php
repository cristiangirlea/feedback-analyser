<?php

/*
 * A second process for SignInSignOutTest: a real sign-out running at the same time as the
 * test's sign-in. It takes the locks a sign-out takes, in the order every write keeps (the
 * workspace row, the membership rows by id, the token), revokes the token and commits.
 *
 * Arguments: workspace id, user id, token id, milliseconds to hold the locks before committing.
 * It prints one word per step, so the test can tell where it is and how it ended; `started`
 * carries its backend pid.
 */

[, $workspace, $user, $token, $holdMs] = array_map(intval(...), $argv);

$step = function (string $word): void {
    echo $word, PHP_EOL;
    flush();
};

try {
    $db = new PDO(
        sprintf('pgsql:host=%s;port=%s;dbname=%s', getenv('DB_HOST'), getenv('DB_PORT'), getenv('DB_DATABASE')),
        (string) getenv('DB_USERNAME'),
        (string) getenv('DB_PASSWORD'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );

    // As the application does: without the setting the database shows this role no row.
    $db->prepare("select set_config('app.workspace_id', ?, false)")->execute([(string) $workspace]);

    $db->beginTransaction();
    // The backend pid, so the test can see in PostgreSQL what this session waits on.
    $step('started '.$db->query('select pg_backend_pid()')->fetchColumn());

    $db->prepare('select id from workspaces where id = ? for update')->execute([$workspace]);
    $step('workspace');

    $db->prepare("select id from memberships where workspace_id = ? and (role = 'owner' or user_id = ?) order by id for update")->execute([$workspace, $user]);
    $db->prepare('select id from api_tokens where id = ? for update')->execute([$token]);
    $step('locked');

    usleep($holdMs * 1000);

    $db->prepare('update api_tokens set revoked_at = now() where id = ?')->execute([$token]);
    $db->commit();
    $step('done');
} catch (Throwable $e) {
    // The state only (a deadlock is 40P01): the message could hold values.
    $step('failed '.($e instanceof PDOException ? $e->getCode() : $e::class));
    exit(1);
}
