<?php

namespace BeeCoded\EFactura\Tests\Fixtures;

class SelfBilledInvoice extends TestInvoice
{
    /** This consumer files self-billed documents under the buyer's grant. */
    public function getEfacturaCui(): string
    {
        return '87654321';
    }
}
