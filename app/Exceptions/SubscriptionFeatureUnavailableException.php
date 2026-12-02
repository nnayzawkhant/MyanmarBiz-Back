<?php

namespace App\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

class SubscriptionFeatureUnavailableException extends HttpException
{
    public function __construct()
    {
        parent::__construct(
            403,
            'This feature is not included in your current plan. Upgrade your plan to use it.',
        );
    }
}
