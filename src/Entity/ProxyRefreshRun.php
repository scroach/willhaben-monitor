<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\ProxyRefreshRunRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: ProxyRefreshRunRepository::class)]
#[ORM\Table(name: 'proxy_refresh_run')]
class ProxyRefreshRun
{
    public const STATUS_RUNNING = 'running';
    public const STATUS_SUCCESS = 'success';
    public const STATUS_FAILED = 'failed';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $startedAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $finishedAt = null;

    #[ORM\Column(length: 16)]
    private string $status = self::STATUS_RUNNING;

    #[ORM\Column(options: ['default' => 0])]
    private int $fetchedCount = 0;

    #[ORM\Column(options: ['default' => 0])]
    private int $checkedCount = 0;

    #[ORM\Column(options: ['default' => 0])]
    private int $verifiedCount = 0;

    #[ORM\Column(length: 1000, nullable: true)]
    private ?string $error = null;

    public function __construct(\DateTimeImmutable $startedAt)
    {
        $this->startedAt = $startedAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getStartedAt(): \DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function getFinishedAt(): ?\DateTimeImmutable
    {
        return $this->finishedAt;
    }

    public function setFinishedAt(?\DateTimeImmutable $finishedAt): self
    {
        $this->finishedAt = $finishedAt;

        return $this;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): self
    {
        $this->status = $status;

        return $this;
    }

    public function getFetchedCount(): int
    {
        return $this->fetchedCount;
    }

    public function setFetchedCount(int $fetchedCount): self
    {
        $this->fetchedCount = $fetchedCount;

        return $this;
    }

    public function getCheckedCount(): int
    {
        return $this->checkedCount;
    }

    public function setCheckedCount(int $checkedCount): self
    {
        $this->checkedCount = $checkedCount;

        return $this;
    }

    public function getVerifiedCount(): int
    {
        return $this->verifiedCount;
    }

    public function setVerifiedCount(int $verifiedCount): self
    {
        $this->verifiedCount = $verifiedCount;

        return $this;
    }

    public function getError(): ?string
    {
        return $this->error;
    }

    public function setError(?string $error): self
    {
        $this->error = $error;

        return $this;
    }
}
