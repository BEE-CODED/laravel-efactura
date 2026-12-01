<?php

declare(strict_types=1);

namespace BeeCoded\EFactura\Events;

use BeeCoded\EFactura\Models\EfacturaUpload;

/** Invalidate the affected upload's presentation. Read its committed state before presenting a verdict. */
final class FilingAttributionChanged
{
    public function __construct(public readonly EfacturaUpload $upload) {}
}
