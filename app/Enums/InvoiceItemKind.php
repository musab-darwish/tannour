<?php

namespace App\Enums;

/**
 * What an invoice line charges for: a product sold, or the fee of a service
 * (baking a customer's own flour).
 */
enum InvoiceItemKind: string
{
    case Product = 'product';
    case ServiceFee = 'service_fee';
}
