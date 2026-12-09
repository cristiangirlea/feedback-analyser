<?php

declare(strict_types=1);

namespace Citable\Retrieval\Exceptions;

/** A query vector is missing, of the wrong shape, or from another model than the vector ranking version names. */
final class InvalidVector extends RetrievalException {}
