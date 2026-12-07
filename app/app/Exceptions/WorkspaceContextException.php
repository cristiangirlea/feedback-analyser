<?php

namespace App\Exceptions;

use LogicException;

/** A workspace-scoped row was written, or a job dispatched, without a workspace, for another one, or in bulk. */
final class WorkspaceContextException extends LogicException
{
    public static function missing(string $model): self
    {
        return new self("No workspace is set, so a {$model} cannot be written.");
    }

    public static function mismatch(string $model): self
    {
        return new self("A {$model} cannot be written for a workspace other than the current one.");
    }

    public static function immutable(string $model): self
    {
        return new self("The workspace of a {$model} cannot change.");
    }

    public static function dispatch(string $job): self
    {
        return new self("A {$job} can only be dispatched for the workspace that is set; enter that workspace first.");
    }

    public static function bulkInsert(string $model): self
    {
        return new self("A {$model} cannot be inserted in bulk; create each one through its model.");
    }
}
