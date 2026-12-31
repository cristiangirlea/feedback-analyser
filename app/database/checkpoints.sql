-- Only a live run has a key a checkpoint can reference.
alter table @app@.agent_runs add column live_run_id bigint generated always as
    (case when status in ('queued', 'running', 'awaiting_approval') then id end) stored unique;

create schema @store@;
revoke all on schema @store@ from public;
create table @store@.checkpoint_migrations (v integer primary key);
insert into @store@.checkpoint_migrations select generate_series(0, 9);
create table @store@.checkpoints (
    thread_id text not null,
    checkpoint_ns text not null default '',
    checkpoint_id text not null,
    parent_checkpoint_id text,
    type text,
    checkpoint jsonb not null,
    metadata jsonb not null default '{}',
    primary key (thread_id, checkpoint_ns, checkpoint_id)
);
create table @store@.checkpoint_blobs (
    thread_id text not null,
    checkpoint_ns text not null default '',
    channel text not null,
    version text not null,
    type text not null,
    blob bytea,
    primary key (thread_id, checkpoint_ns, channel, version)
);
create table @store@.checkpoint_writes (
    thread_id text not null,
    checkpoint_ns text not null default '',
    checkpoint_id text not null,
    task_id text not null,
    idx integer not null,
    channel text not null,
    type text,
    blob bytea not null,
    task_path text not null default '',
    primary key (thread_id, checkpoint_ns, checkpoint_id, task_id, idx)
);

create index checkpoints_thread_id_idx on @store@.checkpoints(thread_id);
create index checkpoint_blobs_thread_id_idx on @store@.checkpoint_blobs(thread_id);
create index checkpoint_writes_thread_id_idx on @store@.checkpoint_writes(thread_id);

alter table @store@.checkpoints add column run_id bigint generated always as (thread_id::bigint) stored
    references @app@.agent_runs(live_run_id) on delete cascade;
alter table @store@.checkpoint_blobs add column run_id bigint generated always as (thread_id::bigint) stored
    references @app@.agent_runs(live_run_id) on delete cascade;
alter table @store@.checkpoint_writes add column run_id bigint generated always as (thread_id::bigint) stored
    references @app@.agent_runs(live_run_id) on delete cascade;

grant usage on schema @store@ to @analyst@;
grant select, insert on @store@.checkpoint_blobs to @analyst@;
grant select, insert, update on @store@.checkpoints, @store@.checkpoint_writes to @analyst@;

create function @store@.forget_run() returns trigger
language plpgsql security definer set search_path = pg_catalog, pg_temp as $$
begin
    delete from @store@.checkpoint_writes where run_id = old.id;
    delete from @store@.checkpoint_blobs where run_id = old.id;
    delete from @store@.checkpoints where run_id = old.id;
    return new;
end
$$;
revoke all on function @store@.forget_run() from public;
create trigger forget_run before update of status on @app@.agent_runs
    for each row when (new.status not in ('queued', 'running', 'awaiting_approval'))
    execute function @store@.forget_run();
