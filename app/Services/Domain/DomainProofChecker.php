<?php

namespace App\Services\Domain;

interface DomainProofChecker
{
    public function hasVerificationRecord(string $domain, string $token): bool;
}
