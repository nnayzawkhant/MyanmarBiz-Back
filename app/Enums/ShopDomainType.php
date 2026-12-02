<?php

namespace App\Enums;

enum ShopDomainType: string
{
    case Subdomain = 'subdomain';
    case Custom = 'custom';
}
