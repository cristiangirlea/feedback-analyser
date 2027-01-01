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
    case Cancelled = 'cancelled';

    public function permits(self $next): bool
    {
        return match ($this) {
            self::Queued => in_array($next, [self::Running, self::Failed, self::Cancelled], true),
            self::Running => in_array($next, [self::AwaitingApproval, self::Approved, self::Rejected, self::NotEnoughEvidence, self::Stopped, self::Failed, self::Cancelled], true),
            self::AwaitingApproval => in_array($next, [self::Running, self::Cancelled], true),
            default => false,
        };
    }
}
