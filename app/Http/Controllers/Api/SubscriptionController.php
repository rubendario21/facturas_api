<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\ApiException;
use App\Domain\Receipts\ReceiptReader;
use App\Domain\SubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Suscripciones.
 *
 * Negocio (/subscription): su estado, el valor a pagar con ofertas, la llave y
 * el QR, y el envío del pago con el comprobante (solo su administrador).
 *
 * Plataforma (/platform/..., solo el superadministrador): suscripciones de
 * todos los negocios, precios, llave y QR, ofertas por temporada, y revisión de
 * los pagos (procesar o rechazar).
 */
final class SubscriptionController extends ApiController
{
    // ------------------------------------------------------------------ negocio

    /** Ofertas para clientes nuevos; pública, se muestra en "Crear cuenta". */
    public function newClientOffers(): JsonResponse
    {
        return $this->json(['offers' => SubscriptionService::newClientOffers()]);
    }

    public function mine(Request $request): JsonResponse
    {
        $ctx = $this->user($request);
        $businessId = (int) $ctx['business_id'];
        // Cualquier usuario del negocio puede pagar (can_pay); is_admin queda
        // para las versiones anteriores de la app.
        $data = SubscriptionService::forBusiness($businessId);
        $data['subscription'] = SubscriptionService::forUser($ctx);
        return $this->json($data + ['is_admin' => $ctx['role'] === 'admin', 'can_pay' => true]);
    }

    public function qr(Request $request): BinaryFileResponse
    {
        $this->user($request);
        $file = SubscriptionService::qrFile() ?? throw new ApiException(404, 'Aún no hay un QR de pago configurado.');
        return $this->file($file[0], $file[1], 'qr-pago');
    }

    /** multipart: plan (monthly|annual) + proof (archivo del comprobante, obligatorio). */
    public function pay(Request $request, ReceiptReader $reader): JsonResponse
    {
        $ctx = $this->user($request);
        $proof = $this->upload($request, 'proof', 'Adjunta el comprobante del pago (obligatorio).');
        $payment = SubscriptionService::submitPayment($ctx, (string) $request->input('plan', ''),
            $proof->getRealPath(), (string) $proof->getMimeType(), $reader);
        return $this->json(['payment' => $payment, 'message' => SubscriptionService::paymentMessage($payment),
            'subscription' => SubscriptionService::forUser($ctx)], 201);
    }

    public function myProof(Request $request, string $id): BinaryFileResponse
    {
        $ctx = $this->user($request);
        $payment = SubscriptionService::findPayment((int) $id);
        if ((int) $payment['business_id'] !== (int) $ctx['business_id']) {
            throw new ApiException(404, 'Pago no encontrado.');
        }
        [$path, $mime] = SubscriptionService::proofFile($payment);
        return $this->file($path, $mime, 'comprobante-' . $payment['id']);
    }

    /** Quien configura el negocio (permiso "emisor") terminó de poner sus datos. */
    public function onboardingDone(Request $request): JsonResponse
    {
        $ctx = $this->permission($request, 'emisor');
        SubscriptionService::completeOnboarding((int) $ctx['business_id']);
        return $this->json(['subscription' => SubscriptionService::state((int) $ctx['business_id'])]);
    }

    // --------------------------------------------------------------- plataforma

    public function overview(Request $request): JsonResponse
    {
        $this->superadmin($request);
        return $this->json(SubscriptionService::overview());
    }

    public function adjust(Request $request, string $businessId): JsonResponse
    {
        $this->superadmin($request);
        return $this->json(['subscription' => SubscriptionService::adjust((int) $businessId, $this->body($request))]);
    }

    public function settings(Request $request): JsonResponse
    {
        $this->superadmin($request);
        return $this->json(['settings' => SubscriptionService::settings(), 'offers' => SubscriptionService::offers()]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $this->superadmin($request);
        return $this->json(['settings' => SubscriptionService::updateSettings($this->body($request))]);
    }

    public function uploadQr(Request $request): JsonResponse
    {
        $this->superadmin($request);
        $file = $this->upload($request, 'qr', 'Adjunta el PDF o la imagen con el QR.');
        return $this->json(['settings' => SubscriptionService::setQr($file->getRealPath(), (string) $file->getMimeType())]);
    }

    public function createOffer(Request $request): JsonResponse
    {
        $this->superadmin($request);
        return $this->json(['offer' => SubscriptionService::saveOffer(null, $this->body($request))], 201);
    }

    public function updateOffer(Request $request, string $id): JsonResponse
    {
        $this->superadmin($request);
        return $this->json(['offer' => SubscriptionService::saveOffer((int) $id, $this->body($request))]);
    }

    public function deleteOffer(Request $request, string $id): JsonResponse
    {
        $this->superadmin($request);
        SubscriptionService::deleteOffer((int) $id);
        return $this->json(['removed' => true]);
    }

    /** Lo recibido por mes y lo que debería entrar este mes y el próximo. */
    public function income(Request $request): JsonResponse
    {
        $this->superadmin($request);
        return $this->json(SubscriptionService::income());
    }

    /** GET /platform/payments?status=pending|approved|rejected&business_id=&from=&to=&page= */
    public function payments(Request $request): JsonResponse
    {
        $this->superadmin($request);
        $status = $request->query('status');
        $business = $request->query('business_id');
        $text = fn(string $key) => is_string($request->query($key)) ? $request->query($key) : '';
        return $this->json(SubscriptionService::paymentHistory([
            'business_id' => is_numeric($business) ? (int) $business : null,
            'status' => in_array($status, ['pending', 'approved', 'rejected'], true) ? $status : null,
            'from' => $text('from'),
            'to' => $text('to'),
        ], (int) $text('page')));
    }

    public function proof(Request $request, string $id): BinaryFileResponse
    {
        $this->superadmin($request);
        $payment = SubscriptionService::findPayment((int) $id);
        [$path, $mime] = SubscriptionService::proofFile($payment);
        return $this->file($path, $mime, 'comprobante-' . $payment['id']);
    }

    /** {override?: bool, note?: string} */
    public function process(Request $request, string $id): JsonResponse
    {
        $admin = $this->superadmin($request);
        $body = $this->body($request);
        $payment = SubscriptionService::process((int) $id, $admin, (bool) ($body['override'] ?? false),
            (string) ($body['note'] ?? ''));
        return $this->json(['payment' => $payment,
            'subscription' => SubscriptionService::state($payment['business_id'])]);
    }

    /** {note} */
    public function reject(Request $request, string $id): JsonResponse
    {
        $admin = $this->superadmin($request);
        return $this->json(['payment' => SubscriptionService::reject((int) $id, $admin,
            (string) ($this->body($request)['note'] ?? ''))]);
    }

    // ---------------------------------------------------------------- ayudantes

    private function upload(Request $request, string $field, string $missing): UploadedFile
    {
        $file = $request->file($field);
        if (!$file instanceof UploadedFile) {
            throw new ApiException(422, $missing);
        }
        if (!$file->isValid()) {
            throw new ApiException(422, 'No se pudo subir el archivo (máximo 8 MB).');
        }
        return $file;
    }

    private function file(string $path, string $mime, string $name): BinaryFileResponse
    {
        $ext = SubscriptionService::PROOF_TYPES[$mime] ?? 'bin';
        return response()->file($path, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline; filename="' . $name . '.' . $ext . '"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
