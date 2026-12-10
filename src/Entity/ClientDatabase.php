<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Connection to the client's own database (multi-tenancy model), from which the monitor reads the
 * services to check. The password is stored encrypted (SecretBox) and never shown back.
 */
#[ORM\Entity]
#[ORM\Table(name: 'monitor_client_databases')]
#[ORM\UniqueConstraint(name: 'client_databases_company_unique', columns: ['company_id'])]
class ClientDatabase
{
    public const DEFAULT_URL_TEMPLATE = 'https://{app_host}/';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\OneToOne]
    #[ORM\JoinColumn(nullable: false)]
    private Company $company;

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank]
    #[Assert\Hostname(requireTld: false)]
    private string $host = '';

    #[ORM\Column]
    #[Assert\Range(min: 1, max: 65535)]
    private int $port = 3306;

    #[ORM\Column(length: 64)]
    #[Assert\NotBlank]
    #[Assert\Regex('/^[A-Za-z0-9_$-]{1,64}$/')]
    private string $dbName = '';

    #[ORM\Column(length: 64)]
    #[Assert\NotBlank]
    private string $username = '';

    /** enc:v1: value (SecretBox). */
    #[ORM\Column(type: 'text')]
    private string $passwordEncrypted = '';

    /** How the check URL is derived from a tenancy: "{app_host}" is replaced by tenancies.app_host. */
    #[ORM\Column(length: 255)]
    #[Assert\NotBlank]
    #[Assert\Regex('#^https?://\{app_host\}(/.*)?$#', message: 'Use https://{app_host}/caminho')]
    private string $urlTemplate = self::DEFAULT_URL_TEMPLATE;

    #[ORM\Column(options: ['default' => true])]
    private bool $onlyInstalled = true;

    /** How often the list of services is read again from this database; null = global MONITOR_SERVER_LIST_TTL. */
    #[ORM\Column(nullable: true)]
    #[Assert\Range(min: 1, max: 1440)]
    private ?int $refreshMinutes = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastTestAt = null;

    #[ORM\Column(nullable: true)]
    private ?bool $lastTestOk = null;

    /** Safe description of the last failure (no DSN, no password). */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $lastError = null;

    public function __construct(Company $company)
    {
        $this->company = $company;
    }

    public function getId(): ?int { return $this->id; }
    public function getCompany(): Company { return $this->company; }
    public function getHost(): string { return $this->host; }
    public function setHost(?string $host): static { $this->host = trim((string) $host); return $this; }
    public function getPort(): int { return $this->port; }
    public function setPort(?int $port): static { $this->port = $port ?? 3306; return $this; }
    public function getDbName(): string { return $this->dbName; }
    public function setDbName(?string $dbName): static { $this->dbName = trim((string) $dbName); return $this; }
    public function getUsername(): string { return $this->username; }
    public function setUsername(?string $username): static { $this->username = trim((string) $username); return $this; }
    public function getPasswordEncrypted(): string { return $this->passwordEncrypted; }
    public function setPasswordEncrypted(string $value): static { $this->passwordEncrypted = $value; return $this; }
    public function getUrlTemplate(): string { return $this->urlTemplate; }
    public function setUrlTemplate(?string $template): static { $this->urlTemplate = trim((string) $template) ?: self::DEFAULT_URL_TEMPLATE; return $this; }
    public function isOnlyInstalled(): bool { return $this->onlyInstalled; }
    public function setOnlyInstalled(bool $onlyInstalled): static { $this->onlyInstalled = $onlyInstalled; return $this; }
    public function getRefreshMinutes(): ?int { return $this->refreshMinutes; }
    public function setRefreshMinutes(?int $minutes): static { $this->refreshMinutes = $minutes; return $this; }
    public function getLastTestAt(): ?\DateTimeImmutable { return $this->lastTestAt; }
    public function getLastTestOk(): ?bool { return $this->lastTestOk; }
    public function getLastError(): ?string { return $this->lastError; }

    public function recordTest(bool $ok, ?string $error): static
    {
        $this->lastTestAt = new \DateTimeImmutable();
        $this->lastTestOk = $ok;
        $this->lastError = null === $error ? null : mb_substr($error, 0, 255);

        return $this;
    }

    /** Plain array cached on disk for /monitor/run (password stays encrypted). */
    public function toCacheArray(): array
    {
        return [
            'company' => $this->company->getSlug(),
            'host' => $this->host,
            'port' => $this->port,
            'db_name' => $this->dbName,
            'username' => $this->username,
            'password' => $this->passwordEncrypted,
            'url_template' => $this->urlTemplate,
            'only_installed' => $this->onlyInstalled,
            'refresh_minutes' => $this->refreshMinutes,
        ];
    }
}
