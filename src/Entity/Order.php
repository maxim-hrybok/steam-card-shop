<?php

namespace App\Entity;

use App\Enum\OrderStatus;
use App\Repository\OrderRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;//!!!!!

#[ORM\Entity(repositoryClass: OrderRepository::class)]
#[ORM\Table(name: '`orders`')]
#[ORM\Index(name: 'idx_orders_status_created', columns: ['status', 'created_at'])]
class Order
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    private Uuid $id;

    #[ORM\Column(length: 180)]
    private ?string $customerEmail = null;

    #[ORM\Column(length: 64, unique: true, nullable: true)]
    private ?string $accessTokenHash = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $accessTokenExpiresAt = null;

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $pspTransactionId = null;

    #[ORM\Column(enumType: OrderStatus::class)]
    private ?OrderStatus $status = null;

    #[ORM\Column]
    private ?int $totalCents = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $invoiceGeneratedAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $confirmationSentAt = null;

    #[ORM\Column]
    private ?\DateTimeImmutable $createdAt = null;

    /**
     * @var Collection<int, OrderItem>
     */
    #[ORM\OneToMany(targetEntity: OrderItem::class, mappedBy: 'purchaseOrder')]
    private Collection $items;

    public function __construct()
    {
        // Generate random UUIDv4 to prevent order URL enumeration
        $this->id = Uuid::v4();
        $this->items = new ArrayCollection();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getCustomerEmail(): ?string
    {
        return $this->customerEmail;
    }

    public function setCustomerEmail(string $customerEmail): static
    {
        $this->customerEmail = $customerEmail;

        return $this;
    }

    public function getAccessTokenHash(): ?string
    {
        return $this->accessTokenHash;
    }

    public function setAccessTokenHash(?string $accessTokenHash): static
    {
        $this->accessTokenHash = $accessTokenHash;

        return $this;
    }

    public function getAccessTokenExpiresAt(): ?\DateTimeImmutable
    {
        return $this->accessTokenExpiresAt;
    }

    public function setAccessTokenExpiresAt(?\DateTimeImmutable $accessTokenExpiresAt): static
    {
        $this->accessTokenExpiresAt = $accessTokenExpiresAt;

        return $this;
    }

    public function getPspTransactionId(): ?string
    {
        return $this->pspTransactionId;
    }

    public function setPspTransactionId(?string $pspTransactionId): static
    {
        $this->pspTransactionId = $pspTransactionId;

        return $this;
    }

    public function getStatus(): ?OrderStatus
    {
        return $this->status;
    }

    public function setStatus(OrderStatus $status): static
    {
        $this->status = $status;

        return $this;
    }

    public function getTotalCents(): ?int
    {
        return $this->totalCents;
    }

    public function setTotalCents(int $totalCents): static
    {
        $this->totalCents = $totalCents;

        return $this;
    }

    public function getInvoiceGeneratedAt(): ?\DateTimeImmutable
    {
        return $this->invoiceGeneratedAt;
    }

    public function setInvoiceGeneratedAt(?\DateTimeImmutable $invoiceGeneratedAt): static
    {
        $this->invoiceGeneratedAt = $invoiceGeneratedAt;

        return $this;
    }

    public function getConfirmationSentAt(): ?\DateTimeImmutable
    {
        return $this->confirmationSentAt;
    }

    public function setConfirmationSentAt(?\DateTimeImmutable $confirmationSentAt): static
    {
        $this->confirmationSentAt = $confirmationSentAt;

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

    /**
     * @return Collection<int, OrderItem>
     */
    public function getItems(): Collection
    {
        return $this->items;
    }

    public function addItem(OrderItem $item): static
    {
        if (!$this->items->contains($item)) {
            $this->items->add($item);
            $item->setPurchaseOrder($this);
        }

        return $this;
    }

    public function removeItem(OrderItem $item): static
    {
        if ($this->items->removeElement($item)) {
            // set the owning side to null (unless already changed)
            if ($item->getPurchaseOrder() === $this) {
                $item->setPurchaseOrder(null);
            }
        }

        return $this;
    }
}
