<?php

namespace App\Exceptions;

// CL-115: a delivery approval that would leave a branch selling below the new cost
class BelowCostException extends \Exception
{
}
