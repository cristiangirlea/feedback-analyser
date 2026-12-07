<?php

declare(strict_types=1);

namespace Citable\Retrieval\Exceptions;

/** A limit is below one or above the hard maximum. */
final class LimitOutOfBounds extends RetrievalException {}
