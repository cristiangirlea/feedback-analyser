<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A row of the registry of pinned models (`models`), above a workspace. Each one is unique as a
 * whole: task, name, revision and file hash.
 *
 * @property int $id
 * @property string $task
 * @property string $name
 * @property string $revision
 * @property string $file_hash
 */
class RegisteredModel extends Model
{
    protected $table = 'models';

    protected $fillable = ['task', 'name', 'revision', 'file_hash'];
}
