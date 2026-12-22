<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\ProxyHealth;
use App\Enum\ProxyTier;
use App\Repository\ProxyStateRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: ProxyStateRepository::class)]
#[ORM\Table(name: 'proxy_state')]
#[ORM\UniqueConstraint(name: 'uniq_proxy_state_proxy_url', columns: ['proxy_url'])]
#[ORM\HasLifecycleCallbacks]
class ProxyState
{
    /**
     * Synthetic row key for the tier 0 direct connection cooldown.
     */
    public const DIRECT_KEY = 'direct';

    public const DIRECT_SOURCE = 'direct';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /**
     * Normalized host:port key; never contains credentials.
     */
    #[ORM\Column(length: 255)]
    private ?string $proxyUrl = null;

    #[ORM\Column(type: 'string', enumType: ProxyTier::class, options: ['default' => 'free'])]
    private ProxyTier $tier = ProxyTier::FREE;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $source = null;

    #[ORM\Column(type: 'string', enumType: ProxyHealth::class, options: ['default' => 'healthy'])]
    private ProxyHealth $state = ProxyHealth::HEALTHY;

    #[ORM\Column(options: ['default' => 0])]
    private int $consecutiveFailures = 0;

    #[ORM\Column(options: ['default' => 0])]
    private int $blockCount = 0;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $cooldownUntil = null;

    #[ORM\Column(options: ['default' => 0])]
    private int $successCount = 0;

    #[ORM\Column(options: ['default' => 0])]
    private int $failCount = 0;

    #[ORM\Column(nullable: true)]
    private ?float $ewmaLatencyMs = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lastUsedAt = null;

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

    public function getProxyUrl(): ?string
    {
        return $this->proxyUrl;
    }

    public function setProxyUrl(string $proxyUrl): self
    {
        $this->proxyUrl = $proxyUrl;

        return $this;
    }

    public function getTier(): ProxyTier
    {
        return $this->tier;
    }

    public function setTier(ProxyTier $tier): self
    {
        $this->tier = $tier;

        return $this;
    }

    public function getSource(): ?string
    {
        return $this->source;
    }

    public function setSource(?string $source): self
    {
        $this->source = $source;

        return $this;
    }

    public function getState(): ProxyHealth
    {
        return $this->state;
    }

    public function setState(ProxyHealth $state): self
    {
        $this->state = $state;

        return $this;
    }

    public function getConsecutiveFailures(): int
    {
        return $this->consecutiveFailures;
    }

    public function setConsecutiveFailures(int $consecutiveFailures): self
    {
        $this->consecutiveFailures = $consecutiveFailures;

        return $this;
    }

    public function getBlockCount(): int
    {
        return $this->blockCount;
    }

    public function setBlockCount(int $blockCount): self
    {
        $this->blockCount = $blockCount;

        return $this;
    }

    public function getCooldownUntil(): ?\DateTimeImmutable
    {
        return $this->cooldownUntil;
    }

    public function setCooldownUntil(?\DateTimeImmutable $cooldownUntil): self
    {
        $this->cooldownUntil = $cooldownUntil;

        return $this;
    }

    public function getSuccessCount(): int
    {
        return $this->successCount;
    }

    public function setSuccessCount(int $successCount): self
    {
        $this->successCount = $successCount;

        return $this;
    }

    public function getFailCount(): int
    {
        return $this->failCount;
    }

    public function setFailCount(int $failCount): self
    {
        $this->failCount = $failCount;

        return $this;
    }

    public function getEwmaLatencyMs(): ?float
    {
        return $this->ewmaLatencyMs;
    }

    public function setEwmaLatencyMs(?float $ewmaLatencyMs): self
    {
        $this->ewmaLatencyMs = $ewmaLatencyMs;

        return $this;
    }

    public function getLastUsedAt(): ?\DateTimeImmutable
    {
        return $this->lastUsedAt;
    }

    public function setLastUsedAt(?\DateTimeImmutable $lastUsedAt): self
    {
        $this->lastUsedAt = $lastUsedAt;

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
