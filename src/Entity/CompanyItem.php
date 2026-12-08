<?php

namespace App\Entity;

/**
 * A row that belongs to one company and is identified inside it by a short code
 * (monitor, AI provider, alert channel). The code is what the URLs, the state files and the alerts use.
 */
interface CompanyItem
{
    public const CODE_PATTERN = '/^[a-z0-9][a-z0-9-]{0,39}$/';

    public function getCompany(): Company;

    public function getCode(): string;

    public function isEnabled(): bool;
}
