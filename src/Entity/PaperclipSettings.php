<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Connection of the C3PO to Paperclip (one row for the whole monitor, managed by super admins).
 * When a service goes DOWN, an issue is opened in the chosen company and assigned to the chosen agent.
 * The API credential is stored encrypted (SecretBox) and never shown back.
 */
#[ORM\Entity]
#[ORM\Table(name: 'monitor_paperclip_settings')]
class PaperclipSettings
{
    public const DEFAULT_BASE_URL = 'https://ia.controleonline.com';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    private string $baseUrl = self::DEFAULT_BASE_URL;

    /** enc:v1: value (SecretBox). */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $apiKeyEncrypted = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $companyId = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $companyName = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $agentId = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $agentName = null;

    #[ORM\Column(options: ['default' => false])]
    private bool $enabled = false;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastTestAt = null;

    #[ORM\Column(nullable: true)]
    private ?bool $lastTestOk = null;

    /** Safe description of the last failure (never the credential). */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $lastError = null;

    public function getId(): ?int { return $this->id; }
    public function getBaseUrl(): string { return $this->baseUrl; }
    public function setBaseUrl(?string $url): static { $this->baseUrl = rtrim(trim((string) $url), '/') ?: self::DEFAULT_BASE_URL; return $this; }
    public function getApiKeyEncrypted(): ?string { return $this->apiKeyEncrypted; }
    public function setApiKeyEncrypted(?string $value): static { $this->apiKeyEncrypted = $value; return $this; }
    public function hasApiKey(): bool { return null !== $this->apiKeyEncrypted && '' !== $this->apiKeyEncrypted; }
    public function getCompanyId(): ?string { return $this->companyId; }
    public function getCompanyName(): ?string { return $this->companyName; }
    public function setCompany(?string $id, ?string $name): static { $this->companyId = $id ?: null; $this->companyName = $id ? $name : null; return $this; }
    public function getAgentId(): ?string { return $this->agentId; }
    public function getAgentName(): ?string { return $this->agentName; }
    public function setAgent(?string $id, ?string $name): static { $this->agentId = $id ?: null; $this->agentName = $id ? $name : null; return $this; }
    public function isEnabled(): bool { return $this->enabled; }
    public function setEnabled(bool $enabled): static { $this->enabled = $enabled; return $this; }
    public function getLastTestAt(): ?\DateTimeImmutable { return $this->lastTestAt; }
    public function getLastTestOk(): ?bool { return $this->lastTestOk; }
    public function getLastError(): ?string { return $this->lastError; }

    /** Ready to open issues: enabled, with credential, company and agent. */
    public function isReady(): bool
    {
        return $this->enabled && $this->hasApiKey() && null !== $this->companyId && null !== $this->agentId;
    }

    public function recordTest(bool $ok, ?string $error): static
    {
        $this->lastTestAt = new \DateTimeImmutable();
        $this->lastTestOk = $ok;
        $this->lastError = null === $error ? null : mb_substr($error, 0, 255);

        return $this;
    }
}
