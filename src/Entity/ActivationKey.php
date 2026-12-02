<?php

namespace App\Entity;

use App\Enum\ActivationKeyStatus;
use App\Repository\ActivationKeyRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: ActivationKeyRepository::class)]
#[ORM\Table(name: 'activation_keys')]
#[ORM\Index(name: 'idx_keys_avail', columns: ['product_id'], options: ['where' => "status = 'AVAILABLE'"])]
class ActivationKey
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::BIGINT)]  
    private ?string $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private ?Product $product = null;

    // ManyToOne allows a single OrderItem (quantity > 1) to hold multiple  activation keys
    #[ORM\ManyToOne(targetEntity: OrderItem::class)]
    #[ORM\JoinColumn(nullable: true)]
    private ?OrderItem $orderItem = null;

    #[ORM\Column(length: 64, unique: true)]
    private ?string $keyHash = null;

    /** @var resource|string|null */
    #[ORM\Column(type: Types::BINARY)]
    private mixed $keyCiphertext = null;

    /** @var resource|string|null */
    #[ORM\Column(type: Types::BINARY)]
    private mixed $encryptionIv = null;

    /** @var resource|string|null */
    #[ORM\Column(type: Types::BINARY)]
    private mixed $authTag = null;

    #[ORM\Column(length: 24)]
    private ?string $keyMask = null;

    #[ORM\Column(enumType: ActivationKeyStatus::class)]
    private ?ActivationKeyStatus $status = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $reservedUntil = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $allocatedAt = null;

    #[ORM\Column]
    private ?\DateTimeImmutable $createdAt = null;

    public function getId(): ?string
    {
        return $this->id;
    }

    public function getProduct(): ?Product
    {
        return $this->product;
    }

    public function setProduct(?Product $product): static
    {
        $this->product = $product;

        return $this;
    }

    public function getOrderItem(): ?OrderItem
    {
        return $this->orderItem;
    }

    public function setOrderItem(?OrderItem $orderItem): static
    {
        $this->orderItem = $orderItem;

        return $this;
    }

    public function getKeyHash(): ?string
    {
        return $this->keyHash;
    }

    public function setKeyHash(string $keyHash): static
    {
        $this->keyHash = $keyHash;

        return $this;
    }

    public function getKeyCiphertext(): ?string
    {
        return $this->keyCiphertext === null ? null : $this->readBinary($this->keyCiphertext);
    }

    public function setKeyCiphertext(string $keyCiphertext): static
    {
        $this->keyCiphertext = $keyCiphertext;

        return $this;
    }

    public function getEncryptionIv(): ?string
    {
        return $this->encryptionIv === null ? null : $this->readBinary($this->encryptionIv);
    }

    public function setEncryptionIv(string $encryptionIv): static
    {
        $this->encryptionIv = $encryptionIv;

        return $this;
    }

    public function getAuthTag(): ?string
    {
        return $this->authTag === null ? null : $this->readBinary($this->authTag);
    }

    public function setAuthTag(string $authTag): static
    {
        $this->authTag = $authTag;

        return $this;
    }

    public function getKeyMask(): ?string
    {
        return $this->keyMask;
    }

    public function setKeyMask(string $keyMask): static
    {
        $this->keyMask = $keyMask;

        return $this;
    }

    public function getStatus(): ?ActivationKeyStatus
    {
        return $this->status;
    }

    public function setStatus(ActivationKeyStatus $status): static
    {
        $this->status = $status;

        return $this;
    }

    public function getReservedUntil(): ?\DateTimeImmutable
    {
        return $this->reservedUntil;
    }

    public function setReservedUntil(?\DateTimeImmutable $reservedUntil): static
    {
        $this->reservedUntil = $reservedUntil;

        return $this;
    }

    public function getAllocatedAt(): ?\DateTimeImmutable
    {
        return $this->allocatedAt;
    }

    public function setAllocatedAt(?\DateTimeImmutable $allocatedAt): static
    {
        $this->allocatedAt = $allocatedAt;

        return $this;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(\DateTimeImmutable $createdAt): static
    {
        $this->createdAt = $createdAt;

        return $this;
    }
    
    private function readBinary(mixed $value): string
    {
        // PostgreSQL BYTEA columns are hydrated as PHP stream resources by PDO
        if (is_resource($value)) {
            rewind($value);

            return (string) stream_get_contents($value);
        }

        return (string) $value;
    }
}
