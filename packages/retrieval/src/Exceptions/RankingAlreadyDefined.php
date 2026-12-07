<?php

declare(strict_types=1);

namespace Citable\Retrieval\Exceptions;

/** A ranking version name is already taken; a changed ranking needs a new name. */
final class RankingAlreadyDefined extends RetrievalException {}
