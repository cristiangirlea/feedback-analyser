<?php

namespace App\Support;

use Illuminate\Cache\RateLimiting\Limit;

/**
 * A limit reserved on its own, before the other limits of its request: a request it refuses
 * touches none of them. When a group has one, the answer shows only the gates' numbers, since
 * the other limits may count other clients too.
 */
class GateLimit extends Limit {}
