<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\PremiumProxyRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: PremiumProxyRepository::class)]
#[ORM\Table(name: 'premium_proxy')]
#[ORM\HasLifecycleCallbacks]
class PremiumProxy
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $label = null;

    #[ORM\Column(length: 255)]
    private ?string $hostPort = null;

    /**
     * Full proxy URL encrypted with SecretBox; never expose it via toString/serialization.
     */
    #[ORM\Column(type: Types::TEXT)]
    private ?string $encryptedUrl = null;

    #[ORM\Column(options: ['default' => true])]
    private bool $enabled = true;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = new \DateTimeImmutable();
    }

    #[ORM\PreUpdate]
    public function touchUpdatedAt(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getLabel(): ?string
    {
        return $this->label;
    }

    public function setLabel(?string $label): self
    {
        $this->label = $label;

        return $this;
    }

    public function getHostPort(): ?string
    {
        return $this->hostPort;
    }

    public function setHostPort(string $hostPort): self
    {
        $this->hostPort = $hostPort;

        return $this;
    }

    public function getEncryptedUrl(): ?string
    {
        return $this->encryptedUrl;
    }

    public function setEncryptedUrl(string $encryptedUrl): self
    {
        $this->encryptedUrl = $encryptedUrl;

        return $this;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function setEnabled(bool $enabled): self
    {
        $this->enabled = $enabled;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
