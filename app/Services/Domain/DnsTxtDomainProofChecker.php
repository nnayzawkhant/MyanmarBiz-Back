<?php

namespace App\Services\Domain;

class DnsTxtDomainProofChecker implements DomainProofChecker
{
    public function hasVerificationRecord(string $domain, string $token): bool
    {
        $records = dns_get_record('_myanmarbiz-verification.'.$domain, DNS_TXT);
        if ($records === false) {
            return false;
        }

        foreach ($records as $record) {
            if (($record['txt'] ?? null) === 'myanmarbiz-verification='.$token) {
                return true;
            }
        }

        return false;
    }
}
