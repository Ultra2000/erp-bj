<?php

namespace App\Exceptions;

/** Un achat ne peut pas reprendre du stock déjà vendu ou déplacé. */
class PurchaseStockException extends \RuntimeException
{
}
