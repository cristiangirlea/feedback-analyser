<?php

namespace App\Enums;

enum AgentRunStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case AwaitingApproval = 'awaiting_approval';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case NotEnoughEvidence = 'not_enough_evidence';
    case Stopped = 'stopped';
    case Failed = 'failed';

    public function permits(self $next): bool
    {
        return match ($this) {
            self::Queued => in_array($next, [self::Running, self::Failed], true),
            self::Running => in_array($next, [self::AwaitingApproval, self::Approved, self::Rejected, self::NotEnoughEvidence, self::Stopped, self::Failed], true),
            self::AwaitingApproval => $next === self::Running,
            default => false,
        };
    }
}
