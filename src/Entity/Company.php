<?php

namespace App\Entity;

use App\Repository\CompanyRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A client of the monitor. Everything about it (alert policy, monitors, AIs, channels, users) lives in the
 * database. The slug is the client id the healthcheck agents send (HEALTHCHECK_CLIENT).
 */
#[ORM\Entity(repositoryClass: CompanyRepository::class)]
#[ORM\Table(name: 'monitor_companies')]
#[ORM\UniqueConstraint(name: 'companies_slug_unique', columns: ['slug'])]
#[ORM\UniqueConstraint(name: 'companies_registration_token_unique', columns: ['registration_token_hash'])]
#[UniqueEntity('slug')]
class Company
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 120)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 120)]
    private string $name = '';

    #[ORM\Column(length: 60)]
    #[Assert\NotBlank]
    #[Assert\Regex('/^[a-z0-9][a-z0-9-]{0,59}$/', message: 'Use letras minúsculas, números e hífen.')]
    private string $slug = '';

    #[ORM\Column(options: ['default' => true])]
    private bool $active = true;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** "sha256:<hex>" of the registration token used by the healthcheck agents. The token itself is never stored. */
    #[ORM\Column(length: 71, nullable: true)]
    private ?string $registrationTokenHash = null;

    public function __construct(string $name = '', string $slug = '')
    {
        $this->name = $name;
        $this->slug = $slug;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = trim($name);

        return $this;
    }

    public function getSlug(): string
    {
        return $this->slug;
    }

    public function setSlug(string $slug): static
    {
        $this->slug = strtolower(trim($slug));

        return $this;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function setActive(bool $active): static
    {
        $this->active = $active;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getRegistrationTokenHash(): ?string
    {
        return $this->registrationTokenHash;
    }

    public function hasRegistrationToken(): bool
    {
        return null !== $this->registrationTokenHash;
    }

    /**
     * Generates a new registration token, keeps only its hash and returns the plain value, which must be
     * shown once and never stored or logged. A new token invalidates the previous one.
     */
    public function regenerateRegistrationToken(): string
    {
        $token = bin2hex(random_bytes(32));
        $this->registrationTokenHash = self::hashToken($token);

        return $token;
    }

    public static function hashToken(string $token): string
    {
        return 'sha256:' . hash('sha256', $token);
    }

    public function __toString(): string
    {
        return $this->name;
    }
}
