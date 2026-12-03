<?php

namespace App\Service;

use App\Entity\Order;
use App\Entity\OrderItem;
use Doctrine\ORM\EntityManagerInterface;
use Dompdf\Dompdf;
use Dompdf\Options;
use Twig\Environment;

class ReceiptPdfService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private Environment $twig,
    ) {
    }

    /**
     * Render a PDF receipt as a binary string for email attachment or browser download.
     */
    public function generatePdfBytes(Order $order): string
    {
        $orderItems = $this->entityManager->getRepository(OrderItem::class)->findBy([
            'purchaseOrder' => $order,
        ]);

        $lines = [];
        foreach ($orderItems as $item) {
            $product = $item->getProduct();
            $lines[] = [
                'title' => $product->getTitle(),
                'platform' => $product->getPlatform(),
                'quantity' => $item->getQuantity(),
                'unitPriceCents' => $item->getUnitPriceCents(),
                'subtotalCents' => $item->getUnitPriceCents() * $item->getQuantity(),
            ];
        }

        $html = $this->twig->render('pdf/receipt.html.twig', [
            'order' => $order,
            'lines' => $lines,
        ]);

        $options = new Options();
        $options->set('defaultFont', 'DejaVu Sans');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        return (string) $dompdf->output();
    }
}