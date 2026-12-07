<?php

declare(strict_types=1);

namespace Citable\Retrieval\Exceptions;

/** A scope named a column the corpus did not declare for that use. */
final class UndeclaredColumn extends RetrievalException {}
