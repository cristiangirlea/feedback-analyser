<?php

declare(strict_types=1);

namespace Citable\Retrieval\Exceptions;

/** A search came without a scope, or with one that has no equality constraint. */
final class ScopeRequired extends RetrievalException {}
