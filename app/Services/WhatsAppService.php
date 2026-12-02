<?php

namespace App\Services;

use App\Models\Comprobante;
use Exception;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WhatsAppService
{
    protected string $token;
    protected string $phoneNumberId;
    protected string $version;
    protected string $baseUrl;

    public function __construct()
    {
        $this->token = (string) config('services.whatsapp.token');
        $this->phoneNumberId = (string) config('services.whatsapp.phone_number_id');
        $this->version = (string) config('services.whatsapp.version', 'v19.0');
        $this->baseUrl = rtrim((string) config('services.whatsapp.base_url', 'https://graph.facebook.com'), '/');
    }

    public function formatPhoneNumber(string $phone): string
    {
        $cleaned = preg_replace('/[^0-9]/', '', $phone);

        if (strlen($cleaned) === 9 && str_starts_with($cleaned, '9')) {
            return '51' . $cleaned;
        }

        return $cleaned;
    }

    public function uploadDocumentMedia(string $content, string $filename, string $mimeType): string
    {
        if (empty($this->token)) {
            throw new Exception('Token de Meta WhatsApp API (META_AUTH_TOKEN) no configurado en el servidor.');
        }

        $endpoint = "{$this->baseUrl}/{$this->version}/{$this->phoneNumberId}/media";
        $response = Http::withToken($this->token)
            ->attach('file', $content, $filename, ['Content-Type' => $mimeType])
            ->post($endpoint, ['messaging_product' => 'whatsapp']);

        if (!$response->successful()) {
            $error = $response->json('error.message') ?? $response->body();
            Log::error('Error al subir documento a WhatsApp Media API', [
                'filename' => $filename,
                'status' => $response->status(),
                'response' => $response->body(),
            ]);
            throw new Exception("Fallo al subir {$filename} a WhatsApp: {$error}");
        }

        $mediaId = $response->json('id');
        if (empty($mediaId)) {
            throw new Exception('Meta WhatsApp API no devolvió un ID de media válido.');
        }

        return $mediaId;
    }

    public function enviarComprobante(
        Comprobante $comprobante,
        string $pdfBinary,
        string $xmlDownloadUrl,
        string $celular
    ): array {
        try {
            $telefono = $this->formatPhoneNumber($celular);
            if ($telefono === '') {
                return ['success' => false, 'error' => 'El número de teléfono proporcionado no es válido.'];
            }

            $numero = $comprobante->serie . '-' . str_pad((string) $comprobante->correlativo, 8, '0', STR_PAD_LEFT);
            $emisorRuc = preg_replace('/\D+/', '', (string) ($comprobante->facturador?->ruc ?? '')) ?: 'SUNAT';
            $tipoSunat = $comprobante->tipo_documento === 'F' ? '01' : '03';
            $nombreBase = "{$emisorRuc}-{$tipoSunat}-{$numero}";
            $pdfFilename = $nombreBase . '.pdf';

            $cliente = $comprobante->cliente;
            $nombreCliente = trim((string) (
                $cliente?->razon_social
                ?? $cliente?->nombre_comercial
                ?? $comprobante->receptor_nombre
                ?? 'CLIENTE'
            ));
            $emisor = $comprobante->facturador;
            $nombreEmisor = mb_strtoupper((string) ($emisor?->nombre_comercial ?: $emisor?->razon_social ?: 'GARZASOFT'), 'UTF-8');

            $captionPdf = "¡Hola, *{$nombreCliente}*! 👋\n\n"
                . "Adjunto a este mensaje encontrarás tu comprobante electrónico *{$numero}*, emitido por *{$nombreEmisor}*.\n\n"
                . "Descarga el XML del comprobante aquí: {$xmlDownloadUrl}\n\n"
                . "Si tienes alguna pregunta o necesitas asistencia adicional, responde a este mensaje. 📱\n\n"
                . "¡Gracias por tu preferencia! ✨\n\nSaludos cordiales,\n{$nombreEmisor}";

            $pdfMediaId = $this->uploadDocumentMedia($pdfBinary, $pdfFilename, 'application/pdf');
            $endpoint = "{$this->baseUrl}/{$this->version}/{$this->phoneNumberId}/messages";

            $pdfResponse = $this->sendDocument($endpoint, $telefono, $pdfMediaId, $pdfFilename, $captionPdf);
            if (!$pdfResponse['success']) {
                return $pdfResponse;
            }

            return [
                'success' => true,
                'message' => 'Comprobante y enlace de descarga XML enviados exitosamente por WhatsApp.',
                'whatsapp_id' => $pdfResponse['whatsapp_id'],
            ];
        } catch (Exception $e) {
            Log::error('Excepción al enviar comprobantes por WhatsApp', ['error' => $e->getMessage()]);

            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    private function sendDocument(string $endpoint, string $telefono, string $mediaId, string $filename, string $caption): array
    {
        $response = Http::withToken($this->token)->post($endpoint, [
            'messaging_product' => 'whatsapp',
            'to' => $telefono,
            'type' => 'document',
            'document' => [
                'id' => $mediaId,
                'filename' => $filename,
                'caption' => $caption,
            ],
        ]);

        $messageId = $response->json('messages.0.id');
        if ($response->successful() && $messageId) {
            return ['success' => true, 'whatsapp_id' => $messageId];
        }

        $error = $response->json('error.message') ?? $response->body();
        Log::error('WhatsApp rechazó el envío de un documento', [
            'filename' => $filename,
            'status' => $response->status(),
            'response' => $response->body(),
        ]);

        return ['success' => false, 'error' => "WhatsApp rechazó {$filename}: {$error}"];
    }
}
