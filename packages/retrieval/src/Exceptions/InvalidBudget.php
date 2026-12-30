<?php

declare(strict_types=1);

namespace Citable\Retrieval\Exceptions;

/** A request's rerank budget is outside its range. */
final class InvalidBudget extends RetrievalException {}
