<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Alert channel of a company (WhatsApp, e-mail or Telegram). Tokens and API keys are stored encrypted
 * (enc:v1:, SecretBox) and never shown back.
 */
#[ORM\Entity]
#[ORM\Table(name: 'monitor_channels')]
#[ORM\UniqueConstraint(name: 'channels_company_code_unique', columns: ['company_id', 'code'])]
#[UniqueEntity(fields: ['company', 'code'], message: 'Já existe um item com esse identificador.', errorPath: 'code')]
class Channel implements CompanyItem
{
    public const TYPES = ['whatsapp', 'email', 'telegram'];
    public const PROVIDERS = ['unofficial', 'official'];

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

    #[ORM\Column(length: 10)]
    #[Assert\Choice(choices: self::TYPES)]
    private string $type = 'email';

    #[ORM\Column(length: 120)]
    #[Assert\Length(max: 120)]
    private string $name = '';

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    #[Assert\Count(min: 1, minMessage: 'Informe ao menos um destinatário.')]
    private array $recipients = [];

    #[ORM\Column(options: ['default' => true])]
    private bool $enabled = true;

    /** Telegram: enc:v1: bot token. */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $botTokenEncrypted = null;

    /** WhatsApp (ControleOnline/whatsapp-sdk-php): unofficial (api-whatsapp) or official (Meta Cloud API). */
    #[ORM\Column(length: 10)]
    #[Assert\Choice(choices: self::PROVIDERS)]
    private string $provider = 'unofficial';

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $serverUrl = null;

    /** WhatsApp: enc:v1: API key. */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $apiKeyEncrypted = null;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $originNumber = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $phoneNumberId = null;

    public function __construct(Company $company)
    {
        $this->company = $company;
    }

    public function getId(): ?int { return $this->id; }
    public function getCompany(): Company { return $this->company; }
    public function getCode(): string { return $this->code; }
    public function setCode(?string $code): static { $this->code = strtolower(trim((string) $code)); return $this; }
    public function getType(): string { return $this->type; }
    public function setType(string $type): static { $this->type = $type; return $this; }
    public function getName(): string { return $this->name; }
    public function setName(?string $name): static { $this->name = trim((string) $name); return $this; }
    /** @return list<string> */
    public function getRecipients(): array { return $this->recipients; }
    /** @param list<string> $recipients */
    public function setRecipients(array $recipients): static { $this->recipients = array_values(array_filter(array_map(static fn ($r) => trim((string) $r), $recipients), static fn ($r) => '' !== $r)); return $this; }
    public function isEnabled(): bool { return $this->enabled; }
    public function setEnabled(bool $enabled): static { $this->enabled = $enabled; return $this; }
    public function getBotTokenEncrypted(): ?string { return $this->botTokenEncrypted; }
    public function setBotTokenEncrypted(?string $value): static { $this->botTokenEncrypted = $value; return $this; }
    public function getProvider(): string { return $this->provider; }
    public function setProvider(?string $provider): static { $this->provider = $provider ?? 'unofficial'; return $this; }
    public function getServerUrl(): ?string { return $this->serverUrl; }
    public function setServerUrl(?string $url): static { $this->serverUrl = self::blankToNull($url); return $this; }
    public function getApiKeyEncrypted(): ?string { return $this->apiKeyEncrypted; }
    public function setApiKeyEncrypted(?string $value): static { $this->apiKeyEncrypted = $value; return $this; }
    public function getOriginNumber(): ?string { return $this->originNumber; }
    public function setOriginNumber(?string $number): static { $this->originNumber = self::blankToNull($number); return $this; }
    public function getPhoneNumberId(): ?string { return $this->phoneNumberId; }
    public function setPhoneNumberId(?string $id): static { $this->phoneNumberId = self::blankToNull($id); return $this; }

    /**
     * Rules that depend on the type and on the stored secrets. Called by the admin after the new secrets
     * (write-only form fields) were applied, so a blank "keep current" field still counts.
     *
     * @return list<string>
     */
    public function problems(): array
    {
        $problems = [];
        foreach ($this->recipients as $recipient) {
            $ok = match ($this->type) {
                'email' => false !== filter_var($recipient, FILTER_VALIDATE_EMAIL),
                'whatsapp' => 1 === preg_match('/^\d{10,15}$/', $recipient),
                'telegram' => 1 === preg_match('/^-?\d{3,20}$|^@[A-Za-z0-9_]{4,}$/', $recipient),
                default => false,
            };
            if (!$ok) {
                $problems[] = sprintf('Destinatário inválido para %s: "%s".', $this->type, $recipient);
            }
        }
        if ('telegram' === $this->type && null === $this->botTokenEncrypted) {
            $problems[] = 'Canal Telegram precisa do token do bot.';
        }
        if ('whatsapp' === $this->type) {
            if (null === $this->apiKeyEncrypted) {
                $problems[] = 'Canal WhatsApp precisa da chave da API.';
            }
            $validServer = null !== $this->serverUrl && false !== filter_var($this->serverUrl, FILTER_VALIDATE_URL) && in_array(parse_url($this->serverUrl, PHP_URL_SCHEME), ['http', 'https'], true);
            if ('unofficial' === $this->provider && (!$validServer || !preg_match('/^\d{10,15}$/', (string) $this->originNumber))) {
                $problems[] = 'WhatsApp não oficial precisa da URL do servidor e do número de origem.';
            }
            if ('official' === $this->provider && null === $this->phoneNumberId) {
                $problems[] = 'WhatsApp oficial precisa do phone_number_id.';
            }
        }

        return $problems;
    }

    #[Assert\Callback]
    public function validateRecipients(ExecutionContextInterface $context): void
    {
        foreach ($this->problems() as $problem) {
            if (str_starts_with($problem, 'Destinatário')) {
                $context->buildViolation($problem)->atPath('recipients')->addViolation();
            }
        }
    }

    private static function blankToNull(?string $value): ?string
    {
        $value = trim((string) $value);

        return '' === $value ? null : $value;
    }
}
