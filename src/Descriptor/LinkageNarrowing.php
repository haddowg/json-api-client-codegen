<?php

declare(strict_types=1);

namespace haddowg\JsonApiCodegen\Descriptor;

/**
 * What one write narrows a to-one's linkage to, beside the relationship it references.
 *
 * A server that lets an update clear a to-one but never point it at another resource offers the
 * relation there with its `data` typed `null`, and one that never lets it be cleared types it
 * without `null`. Each write is narrowed on its own, so a create can take a reference where the
 * update takes only `null`.
 */
enum LinkageNarrowing: string
{
    /** The write takes whatever the relationship does. */
    case None = 'none';

    /** The write takes `null` and nothing else: it may clear the relation, never re-point it. */
    case NullOnly = 'null';

    /** The write refuses `null`: the relation can't be cleared there. */
    case NonNull = 'non-null';
}
