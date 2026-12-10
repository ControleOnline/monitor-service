<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A service checked by the monitor, registered in the admin. Services found in the client database and
 * services self-registered by the healthcheck SDK come from their own sources and are not rows here.
 */
#[ORM\Entity]
#[ORM\Table(name: 'monitor_monitors')]
#[ORM\UniqueConstraint(name: 'monitors_company_code_unique', columns: ['company_id', 'code'])]
#[UniqueEntity(fields: ['company', 'code'], message: 'Já existe um item com esse identificador.', errorPath: 'code')]
class Monitor implements CompanyItem
{
    public const METHODS = ['GET', 'HEAD', 'POST'];
    public const SOURCES = ['manual', 'sdk', 'database'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private Company $company;

    #[ORM\Column(length: 40)]
    #[Assert\NotBlank]
    #[Assert\Regex(self::CODE_PATTERN, message: 'Use letras minúsculas, números e hífen.')]
    private string $code = '';

    #[ORM\Column(length: 120)]
    #[Assert\Length(max: 120)]
    private string $name = '';

    #[ORM\Column(length: 2048)]
    #[Assert\NotBlank]
    #[Assert\Url(protocols: ['http', 'https'], requireTld: true)]
    private string $url = '';

    #[ORM\Column(length: 4)]
    #[Assert\Choice(choices: self::METHODS)]
    private string $method = 'GET';

    /** Seconds. */
    #[ORM\Column]
    #[Assert\Range(min: 1, max: 30)]
    private int $timeout = 10;

    /** @var list<int> */
    #[ORM\Column(type: Types::JSON)]
    #[Assert\Count(min: 1, minMessage: 'Informe ao menos um status HTTP esperado.')]
    #[Assert\All([new Assert\Range(min: 100, max: 599)])]
    private array $expectedStatus = [200];

    /** Minimum seconds between two checks. */
    #[ORM\Column]
    #[Assert\Range(min: 30, max: 86400)]
    private int $minInterval = 60;

    #[ORM\Column(length: 10)]
    #[Assert\Choice(choices: self::SOURCES)]
    private string $source = 'manual';

    /** Validate the healthcheck JSON contract. */
    #[ORM\Column(options: ['default' => false])]
    private bool $contract = false;

    #[ORM\Column(options: ['default' => true])]
    private bool $enabled = true;

    public function __construct(Company $company)
    {
        $this->company = $company;
    }

    public function getId(): ?int { return $this->id; }
    public function getCompany(): Company { return $this->company; }
    public function getCode(): string { return $this->code; }
    public function setCode(?string $code): static { $this->code = strtolower(trim((string) $code)); return $this; }
    public function getName(): string { return $this->name; }
    public function setName(?string $name): static { $this->name = trim((string) $name); return $this; }
    public function getUrl(): string { return $this->url; }
    public function setUrl(?string $url): static { $this->url = trim((string) $url); return $this; }
    public function getMethod(): string { return $this->method; }
    public function setMethod(string $method): static { $this->method = strtoupper($method); return $this; }
    public function getTimeout(): int { return $this->timeout; }
    public function setTimeout(?int $timeout): static { $this->timeout = $timeout ?? 10; return $this; }
    /** @return list<int> */
    public function getExpectedStatus(): array { return $this->expectedStatus; }
    /** @param list<int> $statuses */
    public function setExpectedStatus(array $statuses): static { $this->expectedStatus = array_values(array_unique(array_map('intval', $statuses))); return $this; }
    public function getMinInterval(): int { return $this->minInterval; }
    public function setMinInterval(?int $seconds): static { $this->minInterval = $seconds ?? 60; return $this; }
    public function getSource(): string { return $this->source; }
    public function setSource(string $source): static { $this->source = $source; return $this; }
    public function isContract(): bool { return $this->contract; }
    public function setContract(bool $contract): static { $this->contract = $contract; return $this; }
    public function isEnabled(): bool { return $this->enabled; }
    public function setEnabled(bool $enabled): static { $this->enabled = $enabled; return $this; }
}
