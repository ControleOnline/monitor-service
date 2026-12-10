<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * AI webhook called when a service of the company goes down. The HMAC secret is stored encrypted
 * (enc:v1:, SecretBox) and never shown back.
 */
#[ORM\Entity]
#[ORM\Table(name: 'monitor_ai_providers')]
#[ORM\UniqueConstraint(name: 'ai_providers_company_code_unique', columns: ['company_id', 'code'])]
#[UniqueEntity(fields: ['company', 'code'], message: 'Já existe um item com esse identificador.', errorPath: 'code')]
class AiProvider implements CompanyItem
{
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
    #[Assert\Url(protocols: ['https'], requireTld: true, message: 'Use uma URL https.')]
    private string $webhookUrl = '';

    /** enc:v1: value (SecretBox). */
    #[ORM\Column(type: 'text')]
    private string $secretEncrypted = '';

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
    public function getWebhookUrl(): string { return $this->webhookUrl; }
    public function setWebhookUrl(?string $url): static { $this->webhookUrl = trim((string) $url); return $this; }
    public function getSecretEncrypted(): string { return $this->secretEncrypted; }
    public function setSecretEncrypted(string $value): static { $this->secretEncrypted = $value; return $this; }
    public function isEnabled(): bool { return $this->enabled; }
    public function setEnabled(bool $enabled): static { $this->enabled = $enabled; return $this; }
}
