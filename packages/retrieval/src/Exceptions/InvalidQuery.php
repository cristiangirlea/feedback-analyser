<?php

declare(strict_types=1);

namespace Citable\Retrieval\Exceptions;

/** A query is too long or is not text PostgreSQL can store. */
final class InvalidQuery extends RetrievalException {}
