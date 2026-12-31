<?php

namespace App\Enums;

enum AgentRunStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case AwaitingApproval = 'awaiting_approval';
}
