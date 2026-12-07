<?php

namespace App\Enums;

/** What a person may do in one workspace. Each role includes the ones below it. */
enum Role: string
{
    case Owner = 'owner';
    case Editor = 'editor';
    case Viewer = 'viewer';

    public function atLeast(self $required): bool
    {
        return $this->rank() >= $required->rank();
    }

    private function rank(): int
    {
        return match ($this) {
            self::Owner => 3,
            self::Editor => 2,
            self::Viewer => 1,
        };
    }
}
