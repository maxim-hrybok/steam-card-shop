<?php

namespace App\Controller;

use App\Repository\ProductRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\Attribute\Route;

class CartController extends AbstractController
{
    private const SESSION_CART_KEY = 'shopping_cart';
    private const SESSION_OTP_KEY = 'checkout_otp';
    private const SESSION_OTP_SEND_KEY = 'checkout_otp_sends';
    private const OTP_TTL_SECONDS = 600;     
    private const OTP_RESEND_COOLDOWN = 60;  
    private const OTP_SEND_WINDOW = 900;     
    private const OTP_MAX_SENDS = 3;         
    private const OTP_MAX_ATTEMPTS = 5;      

    /**
     * show the shopping cart page and the email OTP verification block
     */
    #[Route('/cart', name: 'app_cart', methods: ['GET'])]
    public function index(Request $request, ProductRepository $productRepository): Response
    {
        $session = $request->getSession();
        $cart = $session->get(self::SESSION_CART_KEY, []);

        $items = [];
        $totalCents = 0;

        foreach ($cart as $productId => $quantity) {
            $product = $productRepository->find((int) $productId);
            if ($product === null) {
                continue;
            }

            $lineTotalCents = $product->getPriceCents() * $quantity;
            $totalCents += $lineTotalCents;

            $items[] = [
                'product' => $product,
                'quantity' => $quantity,
                'lineTotalCents' => $lineTotalCents,
            ];
        }

        $otpData = $session->get(self::SESSION_OTP_KEY);

        return $this->render('cart/index.html.twig', [
            'items' => $items,
            'totalCents' => $totalCents,
            'otpEmail' => $otpData['email'] ?? null,
            'otpVerified' => (bool) ($otpData['verified'] ?? false),
        ]);
    }

    /**
     * Total item count in cart
     */
    #[Route('/api/cart/summary', name: 'app_api_cart_summary', methods: ['GET'])]
    public function summary(Request $request): JsonResponse
    {
        $cart = $request->getSession()->get(self::SESSION_CART_KEY, []);

        return $this->json([
            'totalItems' => array_sum($cart),
        ]);
    }

    /**
     * Add product to cart + checking available stock
     */
    #[Route('/api/cart/add/{id}', name: 'app_api_cart_add', methods: ['POST'])]
    public function add(int $id, Request $request, ProductRepository $productRepository): JsonResponse
    {
        $product = $productRepository->find($id);
        if ($product === null) {
            return $this->json(['error' => 'Product not found.'], Response::HTTP_NOT_FOUND);
        }

        $session = $request->getSession();
        $cart = $session->get(self::SESSION_CART_KEY, []);
        $currentQty = (int) ($cart[$id] ?? 0);
        $newQty = $currentQty + 1;

        if ($newQty > $product->getAvailableStock()) {
            $available = $product->getAvailableStock();

            return $this->json([
                'error' => "Only {$available} keys available in stock.",
            ], Response::HTTP_CONFLICT);
        }

        $cart[$id] = $newQty;
        $session->set(self::SESSION_CART_KEY, $cart);

        return $this->json([
            'message' => 'Added to cart.',
            'totalItems' => array_sum($cart),
        ]);
    }

    /**
     * Update (quant.) or remove an item from cart
     */
    #[Route('/cart/update/{id}', name: 'app_cart_update', methods: ['POST'])]
    public function update(int $id, Request $request, ProductRepository $productRepository): Response
    {
        $session = $request->getSession();
        $cart = $session->get(self::SESSION_CART_KEY, []);
        $quantity = (int) $request->request->get('quantity', 0);

        if ($quantity <= 0) {
            unset($cart[$id]);
            $session->set(self::SESSION_CART_KEY, $cart);

            return $this->redirectToRoute('app_cart');
        }

        $product = $productRepository->find($id);
        if ($product === null) {
            unset($cart[$id]);
        } elseif ($quantity > $product->getAvailableStock()) {
            $title = $product->getTitle();
            $available = $product->getAvailableStock();
            $this->addFlash(
                'error',
                "Cannot set quantity to {$quantity} for \"{$title}\": only {$available} keys available."
            );
        } else {
            $cart[$id] = $quantity;
        }

        $session->set(self::SESSION_CART_KEY, $cart);

        return $this->redirectToRoute('app_cart');
    }

    /**
     * Send a OTP to email 
     */
    #[Route('/cart/otp/send', name: 'app_cart_otp_send', methods: ['POST'])]
    public function sendOtp(Request $request, MailerInterface $mailer): Response
    {
        $emailAddress = strtolower(trim((string) $request->request->get('email', '')));
        if (!filter_var($emailAddress, FILTER_VALIDATE_EMAIL)) {
            $this->addFlash('error', 'Please enter a valid email address.');

            return $this->redirectToRoute('app_cart');
        }

        $session = $request->getSession();
        $now = time();

        //keep timestamps within the active 15-minute window
       $rawHistory = $session->get(self::SESSION_OTP_SEND_KEY, []);
        $sendHistory = [];

        if (is_array($rawHistory)) {
            foreach ($rawHistory as $timestamp) {
                if (is_int($timestamp) && ($now - $timestamp) < self::OTP_SEND_WINDOW) {
                    $sendHistory[] = $timestamp;
                }
            }
        }

        if ($sendHistory !== []) {
            $waitSeconds = self::OTP_RESEND_COOLDOWN - ($now - max($sendHistory));
            if ($waitSeconds > 0) {
                $this->addFlash('error', "Please wait {$waitSeconds} seconds before requesting another code.");

                return $this->redirectToRoute('app_cart');
            }
        }

        if (count($sendHistory) >= self::OTP_MAX_SENDS) {
            $this->addFlash('error', 'Too many verification codes requested. Please try again in 15 minutes.');

            return $this->redirectToRoute('app_cart');
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        $sendHistory[] = $now;
        $session->set(self::SESSION_OTP_SEND_KEY, $sendHistory);
        $session->set(self::SESSION_OTP_KEY, [
            'email' => $emailAddress,
            'code_hash' => hash('sha256', $code),
            'expires_at' => $now + self::OTP_TTL_SECONDS,
            'attempts' => 0,
            'verified' => false,
        ]);

        $email = (new Email())
            ->from('no-reply@steamcardshop.local')
            ->to($emailAddress)
            ->subject('Your Steam Card Shop verification code')
            ->text("Your 6-digit email verification code is: {$code}\n\nThis code expires in 10 minutes.");

        $mailer->send($email);

        $this->addFlash('success', "Verification code sent to {$emailAddress}. Check Mailpit (localhost:8025).");

        return $this->redirectToRoute('app_cart');
    }

    /**
     * Verify OTP, max 5 attempts
     */
    #[Route('/cart/otp/verify', name: 'app_cart_otp_verify', methods: ['POST'])]
    public function verifyOtp(Request $request): Response
    {
        $session = $request->getSession();
        $otpData = $session->get(self::SESSION_OTP_KEY);

        if (!is_array($otpData)) {
            $this->addFlash('error', 'Please request a verification code first.');

            return $this->redirectToRoute('app_cart');
        }

        if (time() > (int) $otpData['expires_at']) {
            $session->remove(self::SESSION_OTP_KEY);
            $this->addFlash('error', 'Verification code expired. Please request a new one.');

            return $this->redirectToRoute('app_cart');
        }

        if ((int) $otpData['attempts'] >= 5) {
            $session->remove(self::SESSION_OTP_KEY);
            $this->addFlash('error', 'Too many wrong attempts. Please request a new code.');

            return $this->redirectToRoute('app_cart');
        }

        $submittedCode = trim((string) $request->request->get('code', ''));
        $submittedHash = hash('sha256', $submittedCode);

        // Use hash_equals() for constant-time comparison
        if (!hash_equals($otpData['code_hash'], $submittedHash)) {
            $otpData['attempts'] = (int) $otpData['attempts'] + 1;
            $remaining = self::OTP_MAX_ATTEMPTS - $otpData['attempts'];

            if ($remaining <= 0) {
                $session->remove(self::SESSION_OTP_KEY);
                $this->addFlash('error', 'Too many wrong attempts. Code invalidated, please request a new one.');
            } else {
                $session->set(self::SESSION_OTP_KEY, $otpData);
                $this->addFlash('error', "Invalid verification code. {$remaining} attempt(s) left.");
            }

            return $this->redirectToRoute('app_cart');
        }

        $otpData['verified'] = true;
        $session->set(self::SESSION_OTP_KEY, $otpData);
        $this->addFlash('success', "Email {$otpData['email']} verified! You can now proceed to reservation and payment.");

        return $this->redirectToRoute('app_cart');
    }
}