<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * How a company is alerted. A company without a row uses the defaults below.
 */
#[ORM\Entity]
#[ORM\Table(name: 'monitor_alert_policies')]
#[ORM\UniqueConstraint(name: 'alert_policies_company_unique', columns: ['company_id'])]
class AlertPolicy
{
    public const DEFAULT_CONFIRM_FAILURES = 2;
    public const DEFAULT_NOTIFY_RECOVERY = true;
    public const DEFAULT_MIN_SECONDS_BETWEEN_ALERTS = 900;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\OneToOne]
    #[ORM\JoinColumn(nullable: false)]
    private Company $company;

    /** Consecutive failures before a service is DOWN. */
    #[ORM\Column]
    #[Assert\Range(min: 1, max: 10)]
    private int $confirmFailures = self::DEFAULT_CONFIRM_FAILURES;

    /** Also alert DOWN -> UP. */
    #[ORM\Column(options: ['default' => true])]
    private bool $notifyRecovery = self::DEFAULT_NOTIFY_RECOVERY;

    #[ORM\Column]
    #[Assert\Range(min: 0, max: 86400)]
    private int $minSecondsBetweenAlerts = self::DEFAULT_MIN_SECONDS_BETWEEN_ALERTS;

    public function __construct(Company $company)
    {
        $this->company = $company;
    }

    public function getId(): ?int { return $this->id; }
    public function getCompany(): Company { return $this->company; }
    public function getConfirmFailures(): int { return $this->confirmFailures; }
    public function setConfirmFailures(?int $value): static { $this->confirmFailures = $value ?? self::DEFAULT_CONFIRM_FAILURES; return $this; }
    public function isNotifyRecovery(): bool { return $this->notifyRecovery; }
    public function setNotifyRecovery(bool $value): static { $this->notifyRecovery = $value; return $this; }
    public function getMinSecondsBetweenAlerts(): int { return $this->minSecondsBetweenAlerts; }
    public function setMinSecondsBetweenAlerts(?int $value): static { $this->minSecondsBetweenAlerts = $value ?? self::DEFAULT_MIN_SECONDS_BETWEEN_ALERTS; return $this; }
}
