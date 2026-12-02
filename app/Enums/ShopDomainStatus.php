<?php

namespace App\Enums;

enum ShopDomainStatus: string
{
    case Pending = 'pending';
    case VerificationRequired = 'verification_required';
    case Verified = 'verified';
    case Active = 'active';
    case Rejected = 'rejected';
    case Suspended = 'suspended';
}
