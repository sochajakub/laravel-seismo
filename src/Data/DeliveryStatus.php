<?php

declare(strict_types=1);

namespace Verti\Seismo\Data;

enum DeliveryStatus: string
{
    case Success = 'success';
    case RetryableFailure = 'retryable_failure';
    case PermanentFailure = 'permanent_failure';
}
