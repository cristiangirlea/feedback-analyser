<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

class ThemeExemplar extends Model
{
    use BelongsToWorkspace;

    public $timestamps = false;

    protected $fillable = ['theme_id', 'segment_id'];
}
