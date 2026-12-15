<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/** What the import would do with a row. */
enum Action: string
{
    case Create = 'create';
    case Update = 'update';
    case Unchanged = 'unchanged';
    case Skip = 'skip';
    case Conflict = 'conflict';
}
