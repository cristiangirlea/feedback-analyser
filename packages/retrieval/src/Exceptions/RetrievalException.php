<?php

declare(strict_types=1);

namespace Citable\Retrieval\Exceptions;

use RuntimeException;

/** The parent of every refusal the package raises itself. */
abstract class RetrievalException extends RuntimeException {}
