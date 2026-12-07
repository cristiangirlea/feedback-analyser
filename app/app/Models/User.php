<?php

namespace App\Models;

use App\Enums\Role;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string $password
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory;

    protected $fillable = ['name', 'email', 'password'];

    // The password column holds a hash made by the caller; nothing here guesses whether a value is one.
    protected $hidden = ['password'];

    /**
     * The role held in the current workspace, read fresh so a change counts at once.
     */
    public function roleInCurrentWorkspace(): ?Role
    {
        return Membership::query()->where('user_id', $this->id)->first()?->role;
    }

    public function hasRole(Role $required): bool
    {
        return $this->roleInCurrentWorkspace()?->atLeast($required) ?? false;
    }
}
