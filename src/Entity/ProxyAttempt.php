<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\ProxyOutcome;
use App\Enum\ProxyTarget;
use App\Repository\ProxyAttemptRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: ProxyAttemptRepository::class)]
#[ORM\Table(name: 'proxy_attempt')]
#[ORM\Index(name: 'idx_proxy_attempt_proxy_host', columns: ['proxy_host'])]
#[ORM\Index(name: 'idx_proxy_attempt_created_at', columns: ['created_at'])]
#[ORM\Index(name: 'idx_proxy_attempt_proxy_host_created_at', columns: ['proxy_host', 'created_at'])]
class ProxyAttempt
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::BIGINT)]
    private ?int $id = null;

    /**
     * Normalized host:port, matching ProxyState.proxyUrl.
     */
    #[ORM\Column(length: 255)]
    private ?string $proxyHost = null;

    #[ORM\Column(type: 'string', length: 32, enumType: ProxyTarget::class)]
    private ?ProxyTarget $target = null;

    #[ORM\Column(type: 'string', length: 32, enumType: ProxyOutcome::class)]
    private ?ProxyOutcome $outcome = null;

    #[ORM\Column(nullable: true)]
    private ?int $latencyMs = null;

    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $bytes = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getProxyHost(): ?string
    {
        return $this->proxyHost;
    }

    public function setProxyHost(string $proxyHost): self
    {
        $this->proxyHost = $proxyHost;

        return $this;
    }

    public function getTarget(): ?ProxyTarget
    {
        return $this->target;
    }

    public function setTarget(ProxyTarget $target): self
    {
        $this->target = $target;

        return $this;
    }

    public function getOutcome(): ?ProxyOutcome
    {
        return $this->outcome;
    }

    public function setOutcome(ProxyOutcome $outcome): self
    {
        $this->outcome = $outcome;

        return $this;
    }

    public function getLatencyMs(): ?int
    {
        return $this->latencyMs;
    }

    public function setLatencyMs(?int $latencyMs): self
    {
        $this->latencyMs = $latencyMs;

        return $this;
    }

    public function getBytes(): ?int
    {
        return $this->bytes;
    }

    public function setBytes(?int $bytes): self
    {
        $this->bytes = $bytes;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(\DateTimeImmutable $createdAt): self
    {
        $this->createdAt = $createdAt;

        return $this;
    }
}
