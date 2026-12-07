<?php

// No strict types on purpose: this file calls the package the way a host without them does.

use Citable\Retrieval\Filter;
use Citable\Retrieval\Operator;
use Citable\Retrieval\Scope;

return [
    'float tenant' => static fn (): Scope => Scope::where('tenant_id', 1.0),
    'float second constraint' => static fn (): Scope => Scope::where('tenant_id', 1)->andWhere('team', 2.0),
    'float filter' => static fn (): Scope => Scope::where('tenant_id', 1)->filter('rating', Operator::AtMost, 2.0),
    'float in a filter object' => static fn (): Scope => new Scope(['tenant_id' => 1], [new Filter('rating', Operator::Equals, 3.0)]),
    'numeric string tenant' => static fn (): Scope => Scope::where('tenant_id', '1'),
];
