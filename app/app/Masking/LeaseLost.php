<?php

namespace App\Masking;

use RuntimeException;

// A masking run's lease passed to another run: it writes nothing more and ends.
final class LeaseLost extends RuntimeException {}
