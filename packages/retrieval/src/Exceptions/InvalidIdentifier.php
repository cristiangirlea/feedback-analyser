<?php

declare(strict_types=1);

namespace Citable\Retrieval\Exceptions;

/** A table, column or configuration name is not a plain SQL identifier. */
final class InvalidIdentifier extends RetrievalException {}
